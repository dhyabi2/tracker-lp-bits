<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Post;
use App\Models\Topic;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Topic repository: reads and create/edit for forum topics.
 *
 * Moderation mutations (move, delete, lock/sticky/highlight) live in:
 *
 * @see TopicModerationRepository
 */
class TopicRepository extends BaseRepository
{
    public function getTopicIdByPost(int $postId): ?int
    {
        $topicId = Post::query()->where('id', $postId)->value('topicid');

        return $topicId === null ? null : (int) $topicId;
    }

    public function isModeratorOfTopic(int $topicId, int $userId): bool
    {
        return (int) DB::table('forummods')
            ->selectRaw('COUNT(forummods.userid) AS count')
            ->leftJoin('topics', 'forummods.forumid', '=', 'topics.forumid')
            ->where('topics.id', $topicId)
            ->where('forummods.userid', $userId)
            ->value('count') > 0;
    }

    public function getTotalTopicsCount(): int
    {
        return (int) Topic::query()->count();
    }

    public function topicExists(int $id): ?int
    {
        $topic = Topic::query()->where('id', $id)->first(['forumid']);

        return $topic ? (int) $topic->forumid : null;
    }

    public function updateTopicLastPost(int $topicId): bool
    {
        $postId = Post::query()->where('topicid', $topicId)->orderByDesc('id')->value('id');

        if (! $postId) {
            return false;
        }

        return (bool) Topic::query()->where('id', $topicId)->update(['lastpost' => $postId]);
    }

    public function getTopicSubject(int $id): ?string
    {
        return Topic::query()->where('id', $id)->value('subject');
    }

    public function getTopicForumId(int $topicid): ?int
    {
        return Topic::query()->where('id', $topicid)->value('forumid');
    }

    public function getTopic(int $id): ?Topic
    {
        return Topic::query()->where('id', $id)->first();
    }

    public function getTopicWithUser(int $id): ?Topic
    {
        return Topic::query()->with('user')->where('id', $id)->first();
    }

    public function updateTopicSubject(int $topicid, string $subject): bool
    {
        return (bool) Topic::query()->where('id', $topicid)->update(['subject' => $subject]);
    }

    public function createTopic(int $userId, int $forumId, string $subject): int
    {
        $topic = Topic::create([
            'userid' => $userId,
            'forumid' => $forumId,
            'subject' => $subject,
            'locked' => false,
            'sticky' => false,
            'hlcolor' => 0,
            'views' => 0,
            'firstpost' => 0,
            'lastpost' => 0,
        ]);

        return (int) $topic->id;
    }

    public function updateTopicFirstLastPost(int $topicid, int $postid): bool
    {
        return (bool) Topic::query()->where('id', $topicid)->update(['firstpost' => $postid, 'lastpost' => $postid]);
    }

    public function setTopicLastPost(int $topicid, int $postid): bool
    {
        // Audit F4: the add path may only move the pointer forward — a
        // late-arriving writer with an older post id must not regress it.
        // The delete path recomputes via updateTopicLastPost() instead.
        return (bool) Topic::query()->where('id', $topicid)->where('lastpost', '<', $postid)->update(['lastpost' => $postid]);
    }

    public function incrementTopicViews(int $topicid): bool
    {
        return (bool) Topic::query()->where('id', $topicid)->increment('views');
    }

    /**
     * @return array{count: int, rows: Collection<int, Topic>}
     */
    public function getTopicsByForum(int $forumid, string $search, string $sortColumn, string $direction, int $offset, int $perPage, ?int $knownCount = null): array
    {
        $allowed = ['firstpost' => 'firstpost', 'lastpost' => 'lastpost'];
        $column = $allowed[$sortColumn] ?? 'lastpost';
        $direction = strtolower($direction) === 'asc' ? 'asc' : 'desc';

        $query = Topic::query()->where('forumid', $forumid);
        if ($search !== '') {
            $query->where('subject', 'like', '%'.addcslashes($search, '%_\\').'%');
        }

        $count = $knownCount ?? (int) $query->count();

        if ($perPage <= 0) {
            return ['count' => $count, 'rows' => new Collection];
        }

        $rows = $query->orderBy('sticky', 'desc')->orderBy($column, $direction)->offset($offset)->limit($perPage)
            ->with(['user', 'forum', 'firstPost.user', 'lastPost.user'])
            ->get();

        return ['count' => $count, 'rows' => $rows];
    }

    /**
     * @return Collection<int, Topic>
     */
    /**
     * Audit F6: read-state filtering happens in SQL now — previously the
     * query fetched the newest 100 rows regardless of read state and
     * already-read rows were dropped in PHP, making anything beyond the
     * first 100 candidates unreachable. The in-loop re-check in the
     * listing service stays as a second line.
     *
     * @return Collection<int, Topic>
     */
    public function getUnreadTopics(int $userId, int $lastCatchup, ?int $beforePostId, int $limit): Collection
    {
        $query = Topic::query()
            ->where('lastpost', '>', $lastCatchup)
            ->leftJoin('readposts', function ($join) use ($userId) {
                $join->on('readposts.topicid', '=', 'topics.id')
                    ->where('readposts.userid', '=', $userId);
            })
            ->where(function ($query) {
                $query->whereNull('readposts.lastpostread')
                    ->orWhereColumn('readposts.lastpostread', '<', 'topics.lastpost');
            })
            ->select('topics.*');
        if ($beforePostId) {
            $query->where('lastpost', '<', $beforePostId);
        }

        return $query->orderByDesc('lastpost')->with(['user', 'forum', 'lastPost.user'])->limit($limit)->get();
    }

    public function getTopicById(int $id): Topic
    {
        return Topic::query()->findOrFail($id);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Topic>
     */
    public function listForIndex(?int $forumId = null): \Illuminate\Database\Eloquent\Collection
    {
        $query = Topic::query()
            ->orderBy('sticky', 'desc')
            ->with('user', 'firstPost', 'lastPost');
        if ($forumId !== null) {
            $query->where('forumid', $forumId);
        }

        return $query->get();
    }

    /**
     * Last-replied topic per forum in a single query — grouped
     * MAX(lastpost) join for the index listing.
     *
     * @param  array<int>  $forumids
     * @return array<int, Topic> map of forum id to its last-replied topic
     */
    public function getLastTopicsByForums(array $forumids): array
    {
        if ($forumids === []) {
            return [];
        }

        $maxLastpost = Topic::query()
            ->selectRaw('forumid, MAX(lastpost) AS max_lastpost')
            ->whereIn('forumid', $forumids)
            ->groupBy('forumid');

        return Topic::query()
            ->joinSub($maxLastpost, 'm', static function ($join): void {
                $join->on('topics.forumid', '=', 'm.forumid')
                    ->on('topics.lastpost', '=', 'm.max_lastpost');
            })
            ->select('topics.*')
            ->get()
            ->keyBy('forumid')
            ->all();
    }
}
