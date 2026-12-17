<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Poll;
use App\Models\PollAnswer;
use App\Support\Cache\NexusCache;
use App\Support\Html\SafeHtml;
use App\Support\UserDisplay;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PollRepository
{
    /**
     * @return array<string, mixed>|null
     */
    public function findForEdit(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = DB::table('polls')->where('id', $id)->first();

        return $row ? (array) $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastPoll(): ?array
    {
        $row = DB::table('polls')->orderByDesc('added')->first(['question', 'added']);

        return $row ? (array) $row : null;
    }

    /**
     * Audit P1: one owner for poll cache invalidation. The read side spans
     * two independent levels — NexusCache (`current_poll_content`, per-poll
     * `current_poll_result_{id}`) and the Laravel store (`index_repo:*`) —
     * and every mutation channel (web createOrUpdate, API create/delete,
     * votes) must drop both, or the previous poll re-serves for up to 7226 s.
     */
    public static function clearPollContentCaches(): void
    {
        $cache = NexusCache::instance();
        $cache?->forget('current_poll_content');
        Cache::forget('index_repo:current_poll:');
    }

    public static function clearPollResultCaches(int $pollId): void
    {
        $cache = NexusCache::instance();
        $cache?->forget('current_poll_result', true);
        $cache?->forget('current_poll_result_'.$pollId);
        Cache::forget('index_repo:poll_results:'.(string) $pollId);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createOrUpdate(array $data, ?int $id = null): int
    {
        if ($id) {
            DB::table('polls')->where('id', $id)->update($data);
            self::clearPollContentCaches();
            self::clearPollResultCaches($id);

            return $id;
        }

        $data['added'] = now()->toDateTimeString();
        $newId = (int) DB::table('polls')->insertGetId($data);

        self::clearPollContentCaches();

        return $newId;
    }

    /**
     * @return LengthAwarePaginator<int, Poll>
     */
    public function paginateWithAnswers(int $perPage): LengthAwarePaginator
    {
        return Poll::query()->withCount('answers')->latest('id')->paginate($perPage);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createPoll(array $data): Poll
    {
        $poll = Poll::query()->create($data);
        self::clearPollContentCaches();

        return $poll;
    }

    public function deletePoll(int $id): void
    {
        Poll::query()->where('id', $id)->delete();
        self::clearPollContentCaches();
        self::clearPollResultCaches($id);
    }

    public function findWithAnswers(int $id): ?Poll
    {
        return Poll::query()->withCount('answers')->find($id);
    }

    public function findPoll(int $id): ?Poll
    {
        return Poll::query()->find($id);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listAll(): array
    {
        return DB::table('polls')
            ->orderByDesc('id')
            ->get(['id', 'added', 'question'])
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findWithOptions(int $id): ?array
    {
        $row = DB::table('polls')->where('id', $id)->first();

        return $row ? (array) $row : null;
    }

    public function countAnswers(int $pollId): int
    {
        return (int) DB::table('pollanswers')
            ->where('pollid', $pollId)
            ->where('selection', '<', 20)
            ->count();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function answers(int $pollId, int $offset, int $perPage): array
    {
        return DB::table('pollanswers')
            ->leftJoin('users', 'pollanswers.userid', '=', 'users.id')
            ->where('pollanswers.pollid', $pollId)
            ->where('pollanswers.selection', '<', 20)
            ->orderBy('users.username')
            ->offset($offset)
            ->limit($perPage)
            ->get(['pollanswers.*', 'users.username'])
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $answers
     * @return array<int, SafeHtml>
     */
    public function userDisplayMap(array $answers): array
    {
        $ids = array_filter(array_unique(array_column($answers, 'userid')));
        UserDisplay::preload(array_map('intval', $ids));
        $map = [];
        foreach ($ids as $id) {
            $uid = (int) $id;
            if ($uid > 0) {
                $map[$uid] = UserDisplay::username($uid);
            }
        }

        return $map;
    }

    public function countAll(): int
    {
        return Poll::query()->count();
    }

    /**
     * Distinct polls the user has voted in (un-voted count = total minus
     * this).
     */
    public function countPollIdsVotedBy(int $userId): int
    {
        /** @var object{counts: int|string}|null */
        $row = PollAnswer::query()
            ->where('userid', $userId)
            ->selectRaw('count(distinct(pollid)) as counts')
            ->first();

        return (int) ($row->counts ?? 0);
    }
}
