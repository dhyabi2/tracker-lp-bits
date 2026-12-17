<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\BonusLedgerServiceInterface;
use App\Enums\BusinessType;
use App\Models\Attendance;
use App\Models\AttendanceLog;
use App\Models\User;
use App\Support\Config\SiteConfig;
use App\Support\Json;
use App\Support\Locale;
use App\Support\Logger;
use App\Support\QueryLog;
use App\Support\RequestValues;
use App\Support\Time;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AttendanceRepository extends BaseRepository
{
    public function __construct(
        private readonly BonusLedgerServiceInterface $bonusLedger,
        private readonly AttendanceMigrationRepository $migrationRepository = new AttendanceMigrationRepository,
    ) {}

    /**
     * @param  mixed  $uid
     * @return mixed
     */
    public function attend($uid)
    {
        $attendance = $this->getAttendance($uid);
        $now = Carbon::now();
        $today = Carbon::today();
        $config = SiteConfig::current()->bonus;
        $initialBonus = $config->attendanceInitial(Attendance::INITIAL_BONUS);
        $isUpdated = 1;
        $initialData = [
            'uid' => $uid,
            'added' => $now,
            'points' => $initialBonus,
            'days' => 1,
            'total_days' => 1,
        ];
        $update = $initialData;
        if ($attendance !== null) {
            $added = $attendance->added->copy()->startOfDay();
            Logger::writeWithContext((string) ('[ORIGINAL_DATA]: '.$attendance->toJson()), (string) 'info', (bool) false);
            if ($added->gte($today)) {
                // already attended today, do nothing
                $isUpdated = 0;
            } else {
                $diffDays = $today->diffInDays($added, true);
                if ($diffDays == 1) {
                    // yesterday do it, it's continuous
                    $continuousDays = $this->getContinuousDays($attendance, Carbon::yesterday());
                    $points = $this->getContinuousPoints($continuousDays + 1);
                    Logger::writeWithContext((string) "[CONTINUOUS] continuous days from yesterday: {$continuousDays}, points: {$points}", (string) 'info', (bool) false);
                    $update = [
                        'added' => $now,
                        'points' => $points,
                        'days' => $continuousDays + 1,
                        'total_days' => $attendance->total_days + 1,
                    ];
                } else {
                    // not continuous
                    Logger::writeWithContext((string) '[NOT_CONTINUOUS]', (string) 'info', (bool) false);
                    $update['total_days'] = $attendance->total_days + 1;
                }
                Logger::writeWithContext((string) ('[DO_UPDATE]: '.Json::encode($update)), (string) 'info', (bool) false);
            }
        }
        if ($isUpdated) {
            // The attendance_logs (uid, date) unique key picks the winner of
            // a concurrent check-in — the attendance row write and the
            // seedbonus increment run only for the request that inserted
            // the log row, inside the same transaction.
            $won = DB::transaction(function () use (&$attendance, $initialData, $update, $uid, $now) {
                if (AttendanceLog::query()->insertOrIgnore([
                    'uid' => $uid,
                    'points' => $update['points'],
                    'date' => $now->format('Y-m-d'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]) !== 1) {
                    return false;
                }
                if ($attendance === null) {
                    Logger::writeWithContext((string) ('[DO_INSERT]: '.Json::encode($initialData)), (string) 'info', (bool) false);
                    $attendance = Attendance::query()->create($initialData);
                } else {
                    $attendance->update($update);
                }
                if ($update['points'] > 0) {
                    $this->bonusLedger->credit(
                        (int) $uid,
                        (float) $update['points'],
                        BusinessType::ATTENDANCE,
                        "attendance {$now->format('Y-m-d')}"
                    );
                }

                return true;
            });
            if (! $won) {
                $isUpdated = 0;
                // The winning request committed the row — reload it so the
                // summary below reflects committed state.
                $attendance = $this->getAttendance($uid);
            }
        }
        if (! $attendance instanceof Attendance) {
            throw new \LogicException('attendance row missing after check-in');
        }
        $attendance->setAttribute('added_time', $now->toTimeString());
        $attendance->setAttribute('is_updated', $isUpdated);
        $baseQuery = AttendanceLog::query()->where('date', $today->format('Y-m-d'));
        $attendance->setAttribute('today_counts', (clone $baseQuery)->count());
        $myLog = (clone $baseQuery)->where('uid', $uid)->first(['id']);
        $myId = $myLog instanceof AttendanceLog ? $myLog->id : 0;
        $attendance->setAttribute('my_ranking', (clone $baseQuery)->where('id', '<=', $myId)->count());
        Logger::writeWithContext((string) ('[FINAL_ATTENDANCE]: '.$attendance->toJson()), (string) 'info', (bool) false);

        return $attendance;

    }

    /**
     * @param  mixed  $uid
     * @param  mixed  $date
     * @return mixed
     */
    public function getAttendance($uid, $date = '')
    {
        $query = Attendance::query()
            ->where('uid', $uid)
            ->orderBy('id', 'desc');
        if (! empty($date)) {
            $day = Time::tryParse($date);
            if ($day !== null) {
                $query->where('added', '>=', $day->copy()->startOfDay())
                    ->where('added', '<=', $day->endOfDay());
            }
        }

        return $query->first();
    }

    /**
     * @param  mixed  $days
     * @return mixed
     */
    public function getContinuousPoints($days)
    {
        $config = SiteConfig::current()->bonus;
        $initial = $config->attendanceInitial(Attendance::INITIAL_BONUS);
        $step = $config->attendanceStep(Attendance::STEP_BONUS);
        $max = $config->attendanceMax(Attendance::MAX_BONUS);
        $extraAwards = $config->attendanceContinuous(Attendance::CONTINUOUS_BONUS);
        $points = min($initial + ($days - 1) * $step, $max);
        krsort($extraAwards);
        foreach ($extraAwards as $key => $value) {
            if ($days == $key) {
                $points += $value;
                break;
            }
        }

        return $points;
    }

    /**
     * @param  mixed  $start
     */
    public function getContinuousDays(Attendance $attendance, $start): int
    {
        $start = Time::tryParse($start);
        if ($start === null) {
            return 0;
        }
        $logQuery = $attendance->logs()->where('date', '<=', $start->format('Y-m-d'))->orderBy('date', 'desc');
        $attendanceLogs = $logQuery->get(['date'])->keyBy(fn ($log) => $log->date->format('Y-m-d'));
        $counts = $attendanceLogs->count();
        Logger::writeWithContext((string) sprintf('user: %s, log counts: %s from query: %s', $attendance->uid, $counts, QueryLog::last()), (string) 'info', (bool) false);
        if ($counts == 0) {
            return 0;
        }
        $interval = \DateInterval::createFromDateString('-1 day');
        $period = new \DatePeriod($start->clone()->addDays(1), $interval, $counts, \DatePeriod::EXCLUDE_START_DATE);
        $days = 0;
        foreach ($period as $value) {
            $checkDate = $value->format('Y-m-d');
            if ($attendanceLogs->has($checkDate)) {
                $days++;
                Logger::writeWithContext((string) sprintf('user: %s, date: %s, [HAS_ATTENDANCE], now days: %s', $attendance->uid, $checkDate, $days), (string) 'info', (bool) false);
            } else {
                Logger::writeWithContext((string) sprintf('user: %s, date: %s, [NOT_ATTENDANCE], now days: %s', $attendance->uid, $checkDate, $days), (string) 'info', (bool) false);
                break;
            }
        }

        return $days;

    }

    /**
     * @param  mixed  $user
     * @param  mixed  $dateStr
     * @return mixed
     */
    public function retroactive($user, $dateStr)
    {
        if (! $user instanceof User) {
            $user = User::query()->findOrFail((int) $user);
        }
        $attendance = $this->getAttendance($user->id);
        if (! $attendance) {
            throw new \LogicException(Locale::trans('attendance.have_not_attendance_yet', [], null));
        }
        $date = Time::tryParse($dateStr);
        if ($date === null) {
            throw new \LogicException(Locale::trans('attendance.target_date_can_no_be_retroactive', ['date' => $dateStr], null));
        }
        $now = Carbon::now();
        // Audit A1: the window is measured in calendar days, not in
        // fractional time distance — the calendar offers the 30th day back
        // but the fractional diff (30.5 at noon) used to reject it.
        $daysBack = (int) $date->copy()->startOfDay()->diffInDays($now->copy()->startOfDay());
        if ($date->gte($now) || $daysBack > Attendance::MAX_RETROACTIVE_DAYS) {
            throw new \LogicException(Locale::trans('attendance.target_date_can_no_be_retroactive', ['date' => $date->format('Y-m-d')], null));
        }

        return DB::transaction(function () use ($user, $attendance, $date) {
            if (AttendanceLog::query()->where('uid', $user->id)->where('date', $date->format('Y-m-d'))->exists()) {
                throw new \RuntimeException(Locale::trans('attendance.already_attendance', [], null));
            }
            if ($user->attendance_card < 1) {
                throw new \RuntimeException(Locale::trans('attendance.card_not_enough', [], null));
            }
            $log = sprintf('user: %s, card: %s, retroactive date: %s', $user->id, $user->attendance_card, $date->format('Y-m-d'));
            $continuousDays = $this->getContinuousDays($attendance, $date->clone()->subDays(1));
            $log .= ", continuousDays from prev day: $continuousDays";
            $points = $this->getContinuousPoints($continuousDays + 1);
            $log .= ", points: $points";
            Logger::writeWithContext((string) $log, (string) 'info', (bool) false);
            $userUpdates = [
                'attendance_card' => DB::raw(DB::getQueryGrammar()->wrap('attendance_card').' - 1'), // @phpstan-ignore argument.type
                'seedbonus' => DB::raw(DB::getQueryGrammar()->wrap('seedbonus').' + '.(float) $points), // @phpstan-ignore argument.type
            ];
            $affectedRows = User::query()
                ->where('id', $user->id)
                ->where('attendance_card', $user->attendance_card)
                ->update($userUpdates);
            $msg = 'Decrement user attendance_card and increment bonus';
            if ($affectedRows != 1) {
                Logger::writeWithContext((string) ("{$msg} fail, query: ".QueryLog::last()), (string) 'info', (bool) false);
                throw new \RuntimeException("$msg fail");
            }
            Logger::writeWithContext((string) ("{$msg} success, query: ".QueryLog::last()), (string) 'info', (bool) false);
            $insert = [
                'uid' => $user->id,
                'points' => $points,
                'date' => $date,
                'is_retroactive' => 1,
            ];
            if (AttendanceLog::query()->insertOrIgnore($insert) !== 1) {
                // Lost a concurrent insert on the (uid, date) unique key —
                // roll back the card decrement and report already-attended.
                throw new \RuntimeException(Locale::trans('attendance.already_attendance', [], null));
            }
            /** @var AttendanceLog $attendanceLog */
            $attendanceLog = AttendanceLog::query()
                ->where('uid', $user->id)
                ->where('date', $date->format('Y-m-d'))
                ->firstOrFail();
            // Increment total days and update days.
            $attendance->update([
                'total_days' => DB::raw(DB::getQueryGrammar()->wrap('total_days').' + 1'), // @phpstan-ignore argument.type
                'days' => $this->getContinuousDays($attendance, $attendance->added),
            ]);

            return $attendanceLog;
        });
    }

    /**
     * Build all data required by the attendance page view.
     *
     * @return array<string, mixed>
     */
    public function buildViewData(?Attendance $attendance, int $uid): array
    {
        $today = Carbon::today();
        $tomorrow = $today->clone()->addDay();
        $end = $today->clone()->endOfMonth();
        $start = $today->clone()->subMonths(2);

        $hasAttendedToday = $attendance !== null && $attendance->added && $attendance->added->isSameDay($today);

        $todayCounts = 0;
        $myRanking = 0;
        $logs = collect();
        $events = [];
        $validRange = [
            'start' => $start->format('Y-m-d'),
            'end' => $end->clone()->addDay()->format('Y-m-d'),
        ];

        if ($hasAttendedToday) {
            $todayDate = $today->format('Y-m-d');
            $baseQuery = AttendanceLog::query()->where('date', $todayDate);
            $todayCounts = $baseQuery->count();
            $myLog = (clone $baseQuery)->where('uid', $uid)->first(['id']);
            if ($myLog) {
                $myRanking = (clone $baseQuery)->where('id', '<=', $myLog->id)->count();
            }

            $logs = AttendanceLog::query()
                ->where('uid', $uid)
                ->where('date', '>=', $start->format('Y-m-d'))
                ->get()
                ->keyBy(fn (AttendanceLog $log): string => $log->date->format('Y-m-d'));

            $interval = new \DateInterval('P1D');
            $period = new \DatePeriod($start, $interval, $end);
            foreach ($period as $value) {
                if ($value >= $tomorrow) {
                    continue;
                }
                $checkDate = $value->format('Y-m-d');
                $eventBase = ['start' => $checkDate, 'end' => $checkDate];
                if ($logs->has($checkDate)) {
                    $logValue = $logs->get($checkDate);
                    if (! $logValue instanceof AttendanceLog) {
                        continue;
                    }
                    $events[] = array_merge($eventBase, ['display' => 'background']);
                    if ($logValue->points > 0) {
                        $events[] = array_merge($eventBase, ['title' => $logValue->points]);
                    }
                    if ($logValue->is_retroactive) {
                        $events[] = array_merge($eventBase, ['title' => Locale::trans('attendance.retroactive_event_text', [], null), 'display' => 'list-item']);
                    }
                } elseif ($value <= $today && Carbon::instance($value)->diffInDays($today, true) <= Attendance::MAX_RETROACTIVE_DAYS) {
                    $events[] = array_merge($eventBase, ['groupId' => 'to_do', 'display' => 'list-item']);
                }
            }
        }

        $lang = Locale::folderFromCookie(RequestValues::cookieValue('c_lang_folder', ''), false);
        $localesMap = ['en' => null];
        $localeJs = $localesMap[$lang] ?? null;

        return [
            'today' => $today,
            'tomorrow' => $tomorrow,
            'end' => $end,
            'start' => $start,
            'attendance' => $attendance,
            'hasAttendedToday' => $hasAttendedToday,
            'todayCounts' => $todayCounts,
            'myRanking' => $myRanking,
            'logs' => $logs,
            'events' => $events,
            'validRange' => $validRange,
            'localeJs' => $localeJs,
        ];
    }

    /**
     * 将旧的 1 人 1 天 1 条迁移到新版 1 人一条
     */
    public function migrateAttendance(): int
    {
        return $this->migrationRepository->migrateAttendance();
    }

    /**
     * 清理签到记录，每人只保留一条
     */
    public function cleanup(): int
    {
        return $this->migrationRepository->cleanup();
    }

    /**
     * 为 1.7 新的补签功能回写当前连续签到记录
     *
     * @param  mixed  $uid
     */
    public function migrateAttendanceLogs($uid = 0): int
    {
        return $this->migrationRepository->migrateAttendanceLogs($uid);
    }
}
