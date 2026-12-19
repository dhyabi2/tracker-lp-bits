<?php

declare(strict_types=1);

namespace App\Services\Announce;

use App\DTOs\Announce\AnnounceUser;
use App\Repositories\AnnounceTorrentRepository;
use App\Repositories\AnnounceUserRepository;
use App\Repositories\PeerRepository;
use App\Repositories\SnatchRepository;
use App\Support\Decimal;
use App\Support\TorrentOps;

final class TrafficAccountant
{
    public function __construct(
        private readonly AnnounceUserRepository $users,
        private readonly AnnounceTorrentRepository $torrents,
        private readonly SnatchRepository $snatches,
        private readonly PeerRepository $peers,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $torrent
     * @param  array<string, mixed>|null  $self
     * @param  array<string, mixed>|false  $snatchInfo
     */
    public function calculate(
        ?array $self,
        array $params,
        array $torrent,
        AnnounceUser $user,
        array|false $snatchInfo,
        string $ip,
        int $seeder,
    ): TrafficResult {
        if ($self === null) {
            return new TrafficResult(0, 0, null, 0, 0, 0, 0);
        }

        $snatchTimeColumn = ((int) ($self['seeder'] ?? 0)) === 1 ? 'seedtime' : 'leechtime';
        $snatchTimeIncrement = max(0, (int) ($self['announcetime'] ?? 0));

        $rawUploaded = $params['uploaded'] ?? 0;
        $rawSelfUploaded = $self['uploaded'] ?? 0;
        $rawDownloaded = $params['downloaded'] ?? 0;
        $rawSelfDownloaded = $self['downloaded'] ?? 0;

        if (! is_numeric($rawUploaded) || ! is_numeric($rawSelfUploaded) || ! is_numeric($rawDownloaded) || ! is_numeric($rawSelfDownloaded)) {
            return new TrafficResult(0, 0, $snatchTimeColumn, $snatchTimeIncrement, 0, 0, 0);
        }

        /** @var numeric-string $uploaded */
        $uploaded = (string) $rawUploaded;
        /** @var numeric-string $selfUploaded */
        $selfUploaded = (string) $rawSelfUploaded;
        /** @var numeric-string $downloaded */
        $downloaded = (string) $rawDownloaded;
        /** @var numeric-string $selfDownloaded */
        $selfDownloaded = (string) $rawSelfDownloaded;

        $upthis = max(0, (int) Decimal::sub($uploaded, $selfUploaded));
        $downthis = max(0, (int) Decimal::sub($downloaded, $selfDownloaded));

        $leechTimeNoSeederIncrement = 0;
        if ((int) $torrent['seeders'] <= 0 && $seeder === 0 && $snatchTimeIncrement > 0) {
            $leechTimeNoSeederIncrement = $snatchTimeIncrement;
        }

        $uploadedIncrementForUser = 0;
        $downloadedIncrementForUser = 0;
        if ($upthis > 0 || $downthis > 0) {
            $queries = $params;
            $queries['ip'] = $ip;
            $promotionInfo = $torrent;
            $dataTraffic = TorrentOps::dataTraffic($torrent, $queries, $user, $self, $snatchInfo ?: [], $promotionInfo);
            $uploadedIncrementForUser = (int) $dataTraffic['uploaded_increment_for_user'];
            $downloadedIncrementForUser = (int) $dataTraffic['downloaded_increment_for_user'];
        }

        return new TrafficResult(
            $upthis,
            $downthis,
            $snatchTimeColumn,
            $snatchTimeIncrement,
            $leechTimeNoSeederIncrement,
            $uploadedIncrementForUser,
            $downloadedIncrementForUser,
        );
    }

    /**
     * Flag a client-check failure on the user row (announce client gate).
     */
    public function markClientError(int $userId): void
    {
        $this->users->updateById($userId, ['showclienterror' => true]);
    }

    /**
     * Persist the announce torrent update (visible + last_action applied by
     * the caller).
     *
     * @param  array<string, mixed>  $fields
     */
    public function applyTorrentUpdate(int $torrentId, array $fields): void
    {
        $this->torrents->updateById($torrentId, $fields);
    }

    /**
     * Persist the announce user update (uploaded/downloaded increments,
     * may contain DB::raw() expressions).
     *
     * @param  array<string, mixed>  $fields
     */
    public function applyUserUpdate(int $userId, array $fields): void
    {
        $this->users->updateById($userId, $fields);
    }

    /**
     * Lock peer, snatch, and user rows to prevent concurrent announce
     * races — must run inside the caller's transaction.
     *
     * Returns the freshly locked peer row (hydrated columns only) so the
     * caller can recompute uploaded/downloaded deltas against the
     * serialized value; null when there is no peer row to lock.
     *
     * @param  array<string, mixed>|null  $self
     * @param  array<string, mixed>|null  $snatchInfo
     * @return array<string, mixed>|null
     */
    public function lockRowsForUpdate(?array $self, ?array $snatchInfo, int $userId): ?array
    {
        $lockedPeer = null;

        // Lock the existing peer row if present
        if ($self !== null && ! empty($self['id'])) {
            $lockedPeer = $this->peers->lockById((int) $self['id']);
        }

        // Lock the snatch row if present
        if (! empty($snatchInfo) && ! empty($snatchInfo['id'])) {
            $this->snatches->lockById((int) $snatchInfo['id']);
        }

        // Lock the user row to serialize uploaded/downloaded increments
        $this->users->lockById($userId);

        return $lockedPeer !== null ? (array) $lockedPeer : null;
    }
}
