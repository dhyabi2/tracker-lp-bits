<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\HitAndRunMode;
use App\Events\UserUpdated;
use App\Models\HitAndRun;
use App\Repositories\HitAndRunLookupRepository;
use App\Repositories\MessageRepository;
use App\Repositories\UserCleanupRepository;
use App\Support\Decimal;
use App\Support\Json;
use App\Support\Locale;
use App\Support\Logger;
use App\Support\QueryLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class HitAndRunCronjobService
{
    public function __construct(
        private HitAndRunStatusService $statusService,
        private HitAndRunLookupRepository $hitAndRunRepository,
        private UserCleanupRepository $userCleanupRepository,
        private MessageRepository $messageRepository,
    ) {}

    /**
     * @param  mixed  $uid
     * @param  mixed  $torrentId
     * @param  mixed  $ignoreTime
     * @return mixed
     */
    public function cronjobUpdateStatus($uid = null, $torrentId = null, $ignoreTime = false)
    {
        $setting = HitAndRun::getConfig('*');
        if (HitAndRunMode::fromStringSafe($setting['mode'] ?? null)->isEnabled()) {
            $this->doCronjobUpdateStatus($setting, $uid, $torrentId, $ignoreTime);
            $this->checkAndDisableUser($setting);
        }
    }

    /**
     * @param  array<int|string, mixed>  $setting
     * @param  mixed  $uid
     * @param  mixed  $torrentId
     * @param  mixed  $ignoreTime
     * @return mixed
     */
    private function doCronjobUpdateStatus(array $setting, $uid = null, $torrentId = null, $ignoreTime = false)
    {
        Logger::writeWithContext((string) ('setting: '.json_encode($setting).", uid: {$uid}, torrentId: {$torrentId}, ignoreTime: ".var_export($ignoreTime, true)), (string) 'info', (bool) false);
        $size = 1000;
        $page = 1;
        $mode = HitAndRunMode::fromStringSafe($setting['mode'] ?? null);
        if ($mode === HitAndRunMode::DISABLED) {
            Logger::writeWithContext((string) 'H&R mode is disabled.', (string) 'info', (bool) false);

            return false;
        }
        if (empty($setting['inspect_time'])) {
            Logger::writeWithContext((string) 'H&R inspect_time is not set.', (string) 'info', (bool) false);

            return false;
        }
        $query = $this->hitAndRunRepository->inspectingQuery();
        if ($uid !== null) {
            $query->where('uid', $uid);
        }
        if ($torrentId !== null) {
            $query->where('torrent_id', $torrentId);
        }
        if (! $ignoreTime) {
            $query->where('created_at', '<', Carbon::now()->subHours($setting['inspect_time']));
        }
        $successCounts = 0;
        $disabledUsers = [];
        $messages = [];
        DB::beginTransaction();
        $lastId = 0;
        while (true) {
            $logPrefix = "page: $page, size: $size";
            // Keyset pagination by id: rows get deleted mid-scan, so plain
            // OFFSET paging would skip the rows that shift into earlier pages.
            $rows = (clone $query)->where('hit_and_runs.id', '>', $lastId)->orderBy('hit_and_runs.id')->limit($size)->get();
            Logger::writeWithContext((string) ("{$logPrefix}, counts: ".$rows->count()), (string) 'info', (bool) false);
            if ($rows->isEmpty()) {
                Logger::writeWithContext((string) ("{$logPrefix}, no more data...".QueryLog::last()), (string) 'info', (bool) false);
                break;
            }
            foreach ($rows as $row) {
                $lastId = max($lastId, (int) $row->id);
                $currentLog = "$logPrefix, [HANDLING] ".$row->toJson();
                Logger::writeWithContext((string) $logPrefix, (string) 'info', (bool) false);
                if (! $row->user) {
                    Logger::writeWithContext((string) "{$currentLog}, user not exists, remove it!", (string) 'error', (bool) false);
                    $row->delete();

                    continue;
                }
                if (! $row->snatch) {
                    Logger::writeWithContext((string) "{$currentLog}, snatch not exists, skip!", (string) 'error', (bool) false);

                    continue;
                }
                if (! $row->torrent) {
                    Logger::writeWithContext((string) "{$currentLog}, torrent not exists, remove it!", (string) 'error', (bool) false);
                    $row->delete();

                    continue;
                }

                // If is VIP or above OR donated, pass
                if ($row->user->class >= HitAndRun::MINIMUM_IGNORE_USER_CLASS || $row->user->isDonating()) {
                    $result = $this->statusService->reachedBySpecialUserClass($row, $messages);
                    if ($result) {
                        $successCounts++;
                    }

                    continue;
                }

                // check seed time
                $targetSeedTime = $row->snatch->seedtime;
                $requireSeedTime = Decimal::mul(Decimal::of((float) $setting['seed_time_minimum']), '3600');
                Logger::writeWithContext((string) "{$currentLog}, targetSeedTime: {$targetSeedTime}, requireSeedTime: {$requireSeedTime}", (string) 'info', (bool) false);
                if ($targetSeedTime >= $requireSeedTime) {
                    $result = $this->statusService->reachedBySeedTime($row, $setting, $messages);
                    if ($result) {
                        $successCounts++;
                    }

                    continue;
                }

                // check leech time
                if (isset($setting['leech_time_minimum']) && $setting['leech_time_minimum'] > 0) {
                    // use diff, other index should do also, update later @todo
                    $targetLeechTime = $row->snatch->leech_time_no_seeder - $row->leech_time_no_seeder_begin;
                    $requireLeechTime = Decimal::mul(Decimal::of((float) $setting['leech_time_minimum']), '3600');
                    Logger::writeWithContext((string) "{$currentLog}, targetLeechTime: {$targetLeechTime}, requireLeechTime: {$requireLeechTime}", (string) 'info', (bool) false);
                    if ($targetLeechTime >= $requireLeechTime) {
                        $result = $this->statusService->reachedByLeechTime($row, $setting, $messages);
                        if ($result) {
                            $successCounts++;
                        }

                        continue;
                    }
                }

                // check share ratio
                $targetShareRatio = bcdiv((string) $row->snatch->uploaded, (string) $row->torrent->size, 4);
                $requireShareRatio = $setting['ignore_when_ratio_reach'];
                Logger::writeWithContext((string) "{$currentLog}, targetShareRatio: {$targetShareRatio}, requireShareRatio: {$requireShareRatio}", (string) 'info', (bool) false);
                if ($targetShareRatio >= $requireShareRatio) {
                    $result = $this->statusService->reachedByShareRatio($row, $setting, $messages);
                    if ($result) {
                        $successCounts++;
                    }

                    continue;
                }

                // unreached
                if ($row->created_at->addHours((int) $setting['inspect_time'])->lte(Carbon::now())) {
                    $result = $this->statusService->unreached($row, $setting, ! isset($disabledUsers[$row->uid]), $messages);
                    if ($result) {
                        $successCounts++;
                        $disabledUsers[$row->uid] = true;
                    }
                }
            }
            $page++;
        }
        DB::commit();
        if (! empty($messages)) {
            $this->messageRepository->insertMessages($messages);
        }
        Logger::writeWithContext((string) '[CRONJOB_UPDATE_HR_DONE]', (string) 'info', (bool) false);

        return $successCounts;
    }

    /** @param  array<int|string, mixed>  $setting */
    private function checkAndDisableUser(array $setting): void
    {
        $logPrefix = 'setting: '.json_encode($setting);
        $disableCounts = HitAndRun::getConfig('ban_user_when_counts_reach');
        if ($disableCounts <= 0) {
            Logger::writeWithContext((string) "{$logPrefix}, disableCounts: {$disableCounts} <= 0, invalid, return", (string) 'error', (bool) false);

            return;
        }
        $result = $this->hitAndRunRepository->listUnreachedCountsAtLeast((int) $disableCounts);
        if ($result->isEmpty()) {
            Logger::writeWithContext((string) ("{$logPrefix}, No user to disable: ".QueryLog::last()), (string) 'info', (bool) false);

            return;
        }
        $users = $this->userCleanupRepository->listBanCandidates($result->pluck('uid')->all());
        Logger::writeWithContext((string) ("{$logPrefix}, Going to disable user: ".json_encode($users)), (string) 'info', (bool) false);
        foreach ($users as $user) {
            $locale = $user->locale;
            $comment = Locale::trans('hr.unreached_disable_comment', [], $locale);
            $user->updateWithModComment(['enabled' => false], sprintf('%s - %s', date('Y-m-d'), $comment));
            $message = [
                'receiver' => $user->id,
                'added' => Carbon::now()->toDateTimeString(),
                'subject' => $comment,
                'msg' => Locale::trans('hr.unreached_disable_message_content', ['ban_user_when_counts_reach' => $disableCounts], $locale),
            ];
            $this->messageRepository->insertMessages([$message]);
            $userBanLog = [
                'uid' => $user->id,
                'username' => $user->username,
                'reason' => $comment,
            ];
            $this->userCleanupRepository->insertBanLogs([$userBanLog]);
            event(new UserUpdated($user));
            Logger::writeWithContext((string) ('Disable user: '.Json::encode($userBanLog)), (string) 'info', (bool) false);
        }
    }
}
