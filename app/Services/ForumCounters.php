<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Cache\NexusCache;

/**
 * ADR 0037: the single point that knows every forum counter cache key.
 *
 * The keys are written in several places (post creation, topic listing,
 * forum index) and were invalidated piecemeal — deletePost() dropped none
 * of the daily counters, deleteTopic() only some, and every new write
 * path had to remember the full set by hand. Invalidation is always safe
 * (the keys are TTL-bounded recomputed counters), so this class drops the
 * whole family in one call; a little extra recomputation is the price of
 * never forgetting a key again.
 */
final class ForumCounters
{
    public function __construct(
        private readonly NexusCache $cache,
    ) {}

    /**
     * Drop every counter a post/topic creation, edit, move or deletion can
     * affect. Pass the topic/user ids when known — the per-entity counters
     * exist only for those.
     */
    public function invalidate(int $forumId, int $topicId = 0, int $userId = 0): void
    {
        $todayDate = date('Y-m-d');
        $keys = [
            'forum_'.$forumId.'_post_'.$todayDate.'_count',
            'forum_'.$forumId.'_last_replied_topic_content',
            'today_'.$todayDate.'_posts_count',
            'total_posts_count',
            'total_topics_count',
        ];
        if ($topicId > 0) {
            $keys[] = 'topic_'.$topicId.'_post_count';
        }
        if ($userId > 0) {
            $keys[] = 'user_'.$userId.'_post_count';
        }
        foreach ($keys as $key) {
            $this->cache->forget($key);
        }
    }
}
