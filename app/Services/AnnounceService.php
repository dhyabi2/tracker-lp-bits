<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\Announce\AnnounceContext;
use App\DTOs\Announce\AnnounceUser;
use App\Exceptions\ClientNotAllowedException;
use App\Exceptions\TrackerException;
use App\Models\Peer;
use App\Models\Snatch;
use App\Models\User;
use App\Repositories\AgentAllowRepository;
use App\Repositories\CleanupRepository;
use App\Services\Announce\AnnounceRequestFactory;
use App\Services\Announce\PeerLifecycle;
use App\Services\Announce\PeerLifecycleResult;
use App\Services\Announce\PeerLimitGuardFactory;
use App\Services\Announce\ResponseBuilder;
use App\Services\Announce\TorrentGate;
use App\Services\Announce\TrafficResult;
use App\Support\Cache as AppCache;
use App\Support\Config\SiteConfig;
use App\Support\CurrentUser;
use App\Support\Json;
use App\Support\Logger;
use App\Support\RedisGuard;
use App\Support\Tracker;
use App\Support\Url;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class AnnounceService
{
    public function __construct(
        private readonly AgentAllowRepository $agentAllowRepository,
        private readonly TorrentGate $torrentGate,
        private readonly Announce\RateLimiter $rateLimiter,
        private readonly Announce\TrafficAccountant $trafficAccountant,
        private readonly Announce\CheaterDetector $cheaterDetector,
        private readonly Announce\HitAndRunHandler $hitAndRunHandler,
        private readonly AnnounceRequestFactory $requestFactory,
        private readonly PasskeyUserLookup $passkeyUserLookup,
        private readonly CurrentUser $currentUser,
        private readonly CleanupRepository $cleanupRepository,
        private readonly AnnounceRepositories $repos,
        private readonly PeerLimitGuardFactory $peerLimitGuardFactory,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function handle(Request $request, array $params): array
    {
        $dto = $this->requestFactory->create($request, $params);

        $ctx = new AnnounceContext(
            dto: $dto,
            params: $dto->toParams(),
            ip: $dto->ip,
            agent: $dto->userAgent,
            dt: date('Y-m-d H:i:s', TIMENOW),
            seeder: $dto->isSeeder() ? 1 : 0,
            isDonor: false,
            isReAnnounce: false,
            clientFamilyId: 0,
            announceWait: MIN_ANNOUNCE_WAIT_SECOND,
            autocleanIntervalOne: 900,
            responseBuilder: new ResponseBuilder($dto),
            user: AnnounceUser::guest(),
        );

        $this->blockBrowser($ctx);
        $this->checkPort($ctx);

        $rateLimitResult = $this->rateLimiter->check($dto);
        $ctx = $ctx->withIsReAnnounce($rateLimitResult->isReAnnounce);

        $ctx = $this->authenticateUser($ctx);
        $ctx = $this->checkClient($ctx);
        $ctx = $this->torrentGate->resolve($ctx);

        $torrent = $ctx->torrent;
        if ($torrent === null) {
            throw TrackerException::failure('torrent not registered with this tracker');
        }

        $ctx = $ctx->withResponseBuilder($ctx->responseBuilder->withTorrent($torrent));

        $initialResult = $ctx->responseBuilder->initial($ctx->torrentId());
        $ctx = $ctx->withAutocleanIntervalOne($initialResult->autocleanIntervalOne);
        $ctx = $ctx->withResponseBuilder($ctx->responseBuilder->withRealAnnounceInterval($initialResult->realAnnounceInterval));
        $repDict = $initialResult->response;

        if ($ctx->isReAnnounce) {
            Logger::writeWithContext((string) '[ANNOUNCE] re-announce, return early.', (string) 'info', (bool) false);

            return $repDict;
        }

        $peerLifecycle = new PeerLifecycle($dto, $torrent, $ctx->user, $ctx->dt, $this->repos->torrentStats, $this->peerLimitGuardFactory->create($dto, $torrent));
        $self = $peerLifecycle->findSelf();
        $ctx = $ctx->withSelf($self);

        $snatchInfo = $this->loadSnatchInfo($ctx);
        $ctx = $ctx->withSnatchInfo($snatchInfo);
        $peerLifecycle->setSnatchInfo($ctx->snatchInfo);

        $this->validateAnnounceTime($ctx);
        $this->torrentGate->checkPaid($ctx);

        $traffic = $this->trafficAccountant->calculate(
            $ctx->self,
            $ctx->params,
            $torrent,
            $ctx->user,
            $ctx->snatchInfo,
            $ctx->ip,
            $ctx->seeder,
        );
        $ctx = $ctx->withTraffic($traffic);

        $this->cheaterDetector->checkCheating($traffic->upthis, $traffic->downthis, $ctx->self, $ctx->user, $torrent, $ctx->torrentId(), $ctx->dt);

        $response = DB::transaction(function () use ($ctx, $peerLifecycle, $traffic): array {
            return $this->process($ctx, $peerLifecycle, $traffic);
        }, 3);

        $this->postProcess($ctx);

        return $response;
    }

    private function blockBrowser(AnnounceContext $ctx): void
    {
        if (preg_match('/^Mozilla/', $ctx->agent)
            || preg_match('/^Opera/', $ctx->agent)
            || preg_match('/^Links/', $ctx->agent)
            || preg_match('/^Lynx/', $ctx->agent)
        ) {
            throw TrackerException::failure('Browser access blocked!');
        }
    }

    private function checkPort(AnnounceContext $ctx): void
    {
        $port = (int) $ctx->params['port'];

        if ($port <= 0 || $port > 0xFFFF) {
            $ctx->responseBuilder->warn('invalid port');
        }

        if ($this->portBlacklisted($port)) {
            $ctx->responseBuilder->warn("Port $port is blacklisted.");
        }
    }

    private function portBlacklisted(int $port): bool
    {
        $list = SiteConfig::current()->security->portBlacklist();
        if ($list === '') {
            return false;
        }

        foreach (explode(',', $list) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '-')) {
                [$min, $max] = array_map('intval', explode('-', $entry, 2));
                if ($port >= $min && $port <= $max) {
                    return true;
                }
            } elseif ((int) $entry === $port) {
                return true;
            }
        }

        return false;
    }

    private function authenticateUser(AnnounceContext $ctx): AnnounceContext
    {
        $passkey = $ctx->params['passkey'];

        $user = $this->passkeyUserLookup->find($passkey);

        if (! $user) {
            RedisGuard::attempt(static fn () => Redis::connection()->client()->set(PasskeyUserLookup::invalidKey($passkey), TIMENOW, ['ex' => 24 * 3600]));
            throw TrackerException::failure('Invalid passkey! Re-download the .torrent from '.Url::schemeAndHost(true));
        }

        $this->currentUser->set($user);

        $announceUser = AnnounceUser::fromRow($user);

        if (! $announceUser->enabled) {
            throw TrackerException::failure('Your account is disabled!');
        }
        if ($announceUser->parked) {
            throw TrackerException::failure('Your account is parked! (Read the FAQ)');
        }
        if (! $announceUser->downloadpos) {
            throw TrackerException::failure('Your downloading privileges have been disabled! (Read the rules)');
        }

        $isDonor = $announceUser->isDonor;

        $ctx = $ctx->withUser($announceUser)->withIsDonor($isDonor);

        $this->checkTrackerUrl($ctx);

        return $ctx;
    }

    private function checkTrackerUrl(AnnounceContext $ctx): void
    {
        $trackerUrl = Tracker::schemaAndHost((int) $ctx->user->trackerUrlId, true);
        $trackerUrl = is_array($trackerUrl) ? implode('', $trackerUrl) : $trackerUrl;
        $currentUrl = Url::schemeAndHost();

        if (! str_starts_with($trackerUrl, $currentUrl)) {
            Logger::writeWithContext((string) "announce check tracker url, trackerUrl: {$trackerUrl} does not contains: {$currentUrl}", (string) 'info', (bool) false);
            $ctx->responseBuilder->warn("you should announce to: {$trackerUrl}");
        }
    }

    private function checkClient(AnnounceContext $ctx): AnnounceContext
    {
        $agentAllowRep = $this->agentAllowRepository;
        $clicheckRes = '';

        try {
            $checkClientResult = $agentAllowRep->checkClient($ctx->peerIdBinary(), $ctx->agent);
            $ctx = $ctx->withClientFamilyId((int) $checkClientResult->id);
        } catch (ClientNotAllowedException $exception) {
            $clicheckRes = $exception->getMessage();
        }

        if ($clicheckRes) {
            if (! $ctx->user->showclienterror) {
                $this->trafficAccountant->markClientError($ctx->userId());
                RedisGuard::attempt(static fn () => AppCache::forgetWithLocales(PasskeyUserLookup::userCacheKey($ctx->params['passkey'], 'content')));
            }
            throw TrackerException::failure($clicheckRes);
        }

        $userUpdate = $ctx->userUpdate;
        if ($ctx->user->showclienterror) {
            $userUpdate['showclienterror'] = false;
            RedisGuard::attempt(static fn () => AppCache::forgetWithLocales(PasskeyUserLookup::userCacheKey($ctx->params['passkey'], 'content')));
        }

        return $ctx->withUserUpdate($userUpdate);
    }

    /** @return array<string, mixed>|false */
    private function loadSnatchInfo(AnnounceContext $ctx): array|false
    {
        return $ctx->self !== null ? $this->repos->torrentStats->getSnatchInfo($ctx->torrentId(), $ctx->userId()) : false;
    }

    private function validateAnnounceTime(AnnounceContext $ctx): void
    {
        if ($ctx->self !== null && empty($ctx->dto->event) && (int) $ctx->self['prevts'] > (TIMENOW - $ctx->announceWait)) {
            $ctx->responseBuilder->warn('There is a minimum announce time of '.$ctx->announceWait.' seconds', $ctx->announceWait);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function process(AnnounceContext $ctx, PeerLifecycle $peerLifecycle, TrafficResult $traffic): array
    {
        $torrent = $ctx->torrent;
        if ($torrent === null) {
            throw TrackerException::failure('torrent not registered with this tracker');
        }

        // Lock the peer row, snatch row, and user row to prevent concurrent
        // announce updates from racing on the same peer. This ensures
        // consistent accounting under high concurrency.
        $lockedPeer = $this->lockRowsForUpdate($ctx);

        // Deltas were computed from the pre-lock self snapshot; recompute
        // them against the locked peer row so parallel announces on the
        // same peer serialize instead of double-crediting the same bytes.
        if ($ctx->self !== null) {
            if ($lockedPeer !== null) {
                $peerLifecycle->applyLockedSelf($lockedPeer);
                $ctx = $ctx->withSelf($lockedPeer);
                $traffic = $this->trafficAccountant->calculate(
                    $lockedPeer,
                    $ctx->params,
                    $torrent,
                    $ctx->user,
                    $ctx->snatchInfo,
                    $ctx->ip,
                    $ctx->seeder,
                );
                $ctx = $ctx->withTraffic($traffic);
            } else {
                // The peer row vanished between findSelf() and the lock —
                // treat this announce as a new peer (zero deltas).
                $peerLifecycle->applyLockedSelf(null);
                $ctx = $ctx->withSelf(null);
                $traffic = $this->trafficAccountant->calculate(
                    null,
                    $ctx->params,
                    $torrent,
                    $ctx->user,
                    $ctx->snatchInfo,
                    $ctx->ip,
                    $ctx->seeder,
                );
                $ctx = $ctx->withTraffic($traffic);
            }
        }

        $result = $peerLifecycle->process($traffic->upthis, $traffic->downthis, $traffic->snatchTimeColumn, $traffic->snatchTimeIncrement, $traffic->leechTimeNoSeederIncrement);

        $snatchInfo = $this->hitAndRunHandler->handle($ctx->dto->left, $ctx->dto->event, $ctx->user, $torrent, $ctx->torrentId(), $ctx->dt, $result->snatchInfo)
            ?? $result->snatchInfo;

        $this->applyUserUpdate($ctx, $result);

        $torrentUpdate = $result->torrentUpdate;
        if (! empty($torrentUpdate)) {
            $torrentUpdate['visible'] = 1;
            $torrentUpdate['last_action'] = $ctx->dt;
            $this->trafficAccountant->applyTorrentUpdate($ctx->torrentId(), $torrentUpdate);
            Logger::writeWithContext((string) ('[ANNOUNCE_UPDATE_TORRENT], '.Json::encode($torrentUpdate)), (string) 'info', (bool) false);
        }

        return $ctx->responseBuilder->peerList($ctx->torrentId(), $ctx->userId(), $ctx->seeder === 1);
    }

    /**
     * Lock peer, snatch, and user rows to prevent concurrent announce
     * races. Returns the freshly locked peer row for delta recomputation.
     *
     * @return array<string, mixed>|null
     */
    private function lockRowsForUpdate(AnnounceContext $ctx): ?array
    {
        return $this->trafficAccountant->lockRowsForUpdate($ctx->self, is_array($ctx->snatchInfo) ? $ctx->snatchInfo : null, $ctx->userId());
    }

    private function applyUserUpdate(AnnounceContext $ctx, PeerLifecycleResult $result): void
    {
        $userUpdate = $ctx->userUpdate;

        if ($ctx->clientFamilyId != 0 && $ctx->clientFamilyId != $ctx->user->clientselect) {
            $userUpdate['clientselect'] = $ctx->clientFamilyId;
        }

        $userUpdate['last_announce_at'] = $ctx->dt;

        if ($ctx->uploadedIncrementForUser > 0) {
            $userUpdate['uploaded'] = DB::raw(DB::getQueryGrammar()->wrap('uploaded').' + '.(int) $ctx->uploadedIncrementForUser); // @phpstan-ignore argument.type
        }
        if ($ctx->downloadedIncrementForUser > 0) {
            $userUpdate['downloaded'] = DB::raw(DB::getQueryGrammar()->wrap('downloaded').' + '.(int) $ctx->downloadedIncrementForUser); // @phpstan-ignore argument.type
        }

        if ($ctx->user->isVip()) {
            unset($userUpdate['downloaded']);
        }

        if ($ctx->userId() !== 0) {
            $this->trafficAccountant->applyUserUpdate($ctx->userId(), $userUpdate);
            Logger::writeWithContext((string) ('[ANNOUNCE_UPDATE_USER], '.Json::encode($userUpdate)), (string) 'info', (bool) false);
        }
    }

    private function postProcess(AnnounceContext $ctx): void
    {
        // Batched writes go through Redis — skipped when it is down; the announce itself must still complete.
        RedisGuard::attempt(function () use ($ctx) {
            $redis = Redis::connection()->client();

            $lockKey = sprintf('record_batch_lock:%s:%s', $ctx->userId(), $ctx->torrentId());
            if ($redis->set($lockKey, TIMENOW, ['nx', 'ex' => $ctx->autocleanIntervalOne])) {
                $this->cleanupRepository->recordBatch($redis, $ctx->userId(), $ctx->torrentId());
                $this->repos->ipLog->saveToCache($ctx->userId(), null, [$ctx->ip]);
            }

            if ($this->repos->requireSeedTorrent->shouldRecordUser($redis, $ctx->userId(), $ctx->torrentId())) {
                $snatchInfo = $this->repos->torrentStats->getSnatchInfo($ctx->torrentId(), $ctx->userId());
                if ($snatchInfo) {
                    $this->repos->requireSeedTorrent->recordUser($redis, $ctx->userId(), $ctx->torrentId(), $snatchInfo);
                }
            }
        });
    }
}
