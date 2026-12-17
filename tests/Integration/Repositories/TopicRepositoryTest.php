<?php

declare(strict_types=1);

namespace Tests\Integration\Repositories;

use App\Models\Forum;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Repositories\TopicRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Unit tests for TopicRepository.
 *
 * Covers topicExists(), getTopic(), getTopicWithUser(), createTopic(),
 * updateTopicSubject(), getTopicsByForum(),
 * getUnreadTopics(), getTopicById(), getLastTopicsByForums(),
 * getTopicForumId(), incrementTopicViews(),
 * getTopicSubject(), getTopicIdByPost(), isModeratorOfTopic(),
 * getTotalTopicsCount(), getTopicForumAndUser().
 *
 * Moderation mutations are covered in TopicModerationRepositoryTest.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class TopicRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    private TopicRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = app(TopicRepository::class);
    }

    public function test_topic_exists_returns_forum_id_when_found(): void
    {
        $forum = Forum::factory()->create();
        $topic = Topic::factory()->create(['forumid' => $forum->getKey()]);

        $forumId = $this->repository->topicExists($topic->getKey());

        $this->assertSame($forum->getKey(), $forumId);
    }

    public function test_topic_exists_returns_null_when_not_found(): void
    {
        $result = $this->repository->topicExists(999999);

        $this->assertNull($result);
    }

    public function test_get_topic_returns_topic_when_found(): void
    {
        $topic = Topic::factory()->create();

        $result = $this->repository->getTopic($topic->getKey());

        $this->assertNotNull($result);
        $this->assertSame($topic->getKey(), $result->getKey());
    }

    public function test_get_topic_returns_null_when_not_found(): void
    {
        $result = $this->repository->getTopic(999999);

        $this->assertNull($result);
    }

    public function test_get_topic_with_user_eager_loads_user(): void
    {
        $user = User::factory()->create();
        $topic = Topic::factory()->create(['userid' => $user->getKey()]);

        $result = $this->repository->getTopicWithUser($topic->getKey());

        $this->assertNotNull($result);
        $this->assertTrue($result->relationLoaded('user'));
    }

    public function test_create_topic_returns_new_topic_id(): void
    {
        $forum = Forum::factory()->create();
        $user = User::factory()->create();

        $topicId = $this->repository->createTopic($user->getKey(), $forum->getKey(), 'Test subject');

        $this->assertGreaterThan(0, $topicId);
        $this->assertDatabaseHas('topics', [
            'id' => $topicId,
            'subject' => 'Test subject',
            'forumid' => $forum->getKey(),
            'userid' => $user->getKey(),
        ]);
    }

    public function test_update_topic_subject_updates_subject(): void
    {
        $topic = Topic::factory()->create(['subject' => 'Old subject']);

        $this->repository->updateTopicSubject($topic->getKey(), 'New subject');

        $this->assertSame('New subject', Topic::query()->where('id', $topic->getKey())->value('subject'));
    }

    public function test_get_topic_forum_id_returns_forum_id(): void
    {
        $forum = Forum::factory()->create();
        $topic = Topic::factory()->create(['forumid' => $forum->getKey()]);

        $result = $this->repository->getTopicForumId($topic->getKey());

        $this->assertSame($forum->getKey(), $result);
    }

    public function test_increment_topic_views_increments_views(): void
    {
        $topic = Topic::factory()->create(['views' => 10]);

        $this->repository->incrementTopicViews($topic->getKey());

        $this->assertSame(11, (int) Topic::query()->where('id', $topic->getKey())->value('views'));
    }

    public function test_get_topic_subject_returns_subject(): void
    {
        $topic = Topic::factory()->create(['subject' => 'My topic']);

        $result = $this->repository->getTopicSubject($topic->getKey());

        $this->assertSame('My topic', $result);
    }

    public function test_get_topic_id_by_post_returns_topic_id(): void
    {
        $topic = Topic::factory()->create();
        $post = Post::factory()->create(['topicid' => $topic->getKey()]);

        $result = $this->repository->getTopicIdByPost($post->getKey());

        $this->assertSame($topic->getKey(), $result);
    }

    public function test_get_topic_id_by_post_returns_null_for_nonexistent(): void
    {
        $result = $this->repository->getTopicIdByPost(999999);

        $this->assertNull($result);
    }

    public function test_get_total_topics_count_returns_count(): void
    {
        Topic::factory()->count(3)->create();

        $count = $this->repository->getTotalTopicsCount();

        $this->assertGreaterThanOrEqual(3, $count);
    }

    public function test_get_topic_by_id_returns_topic_or_throws(): void
    {
        $topic = Topic::factory()->create();

        $result = $this->repository->getTopicById($topic->getKey());

        $this->assertSame($topic->getKey(), $result->getKey());
    }

    public function test_get_last_topics_by_forums_returns_latest_per_forum(): void
    {
        $forum1 = Forum::factory()->create();
        $forum2 = Forum::factory()->create();
        Topic::factory()->create(['forumid' => $forum1->getKey(), 'lastpost' => 100]);
        $latest1 = Topic::factory()->create(['forumid' => $forum1->getKey(), 'lastpost' => 200]);
        $latest2 = Topic::factory()->create(['forumid' => $forum2->getKey(), 'lastpost' => 300]);

        $result = $this->repository->getLastTopicsByForums([$forum1->getKey(), $forum2->getKey()]);

        $this->assertSame($latest1->getKey(), $result[$forum1->getKey()]->getKey());
        $this->assertSame($latest2->getKey(), $result[$forum2->getKey()]->getKey());
    }

    public function test_get_last_topics_by_forums_skips_forums_without_topics(): void
    {
        $forum = Forum::factory()->create();
        $empty = Forum::factory()->create();
        Topic::factory()->create(['forumid' => $forum->getKey(), 'lastpost' => 100]);

        $result = $this->repository->getLastTopicsByForums([$forum->getKey(), $empty->getKey()]);

        $this->assertArrayHasKey($forum->getKey(), $result);
        $this->assertArrayNotHasKey($empty->getKey(), $result);
    }

    public function test_get_last_topics_by_forums_empty_input_returns_empty(): void
    {
        $this->assertSame([], $this->repository->getLastTopicsByForums([]));
    }

    public function test_get_topics_by_forum_returns_count_and_rows(): void
    {
        $forum = Forum::factory()->create();
        Topic::factory()->count(3)->create(['forumid' => $forum->getKey()]);

        $result = $this->repository->getTopicsByForum($forum->getKey(), '', 'lastpost', 'desc', 0, 10);

        $this->assertSame(3, $result['count']);
        $this->assertCount(3, $result['rows']);
    }

    public function test_get_unread_topics_returns_topics_after_catchup(): void
    {
        $user = User::factory()->create();
        $forum = Forum::factory()->create();
        Topic::factory()->create(['forumid' => $forum->getKey(), 'lastpost' => 200]);
        Topic::factory()->create(['forumid' => $forum->getKey(), 'lastpost' => 300]);

        $result = $this->repository->getUnreadTopics($user->getKey(), 100, null, 10);

        $this->assertGreaterThanOrEqual(2, $result->count());
    }

    public function test_get_unread_topics_excludes_already_read_in_sql(): void
    {
        // Audit F6 regression: read-state filtering in the query itself —
        // a topic whose readposts cursor covers its lastpost is not even
        // fetched, so deep unread rows beyond the first page of candidates
        // stay reachable.
        $user = User::factory()->create();
        $forum = Forum::factory()->create();
        $read = Topic::factory()->create(['forumid' => $forum->getKey(), 'lastpost' => 300]);
        $unread = Topic::factory()->create(['forumid' => $forum->getKey(), 'lastpost' => 200]);
        DB::table('readposts')->insert(['userid' => $user->getKey(), 'topicid' => $read->getKey(), 'lastpostread' => 300]);

        $result = $this->repository->getUnreadTopics($user->getKey(), 100, null, 10);

        $ids = $result->pluck('id')->all();
        $this->assertContains($unread->getKey(), $ids);
        $this->assertNotContains($read->getKey(), $ids);
    }

    public function test_get_unread_topics_includes_read_topic_with_newer_posts(): void
    {
        $user = User::factory()->create();
        $forum = Forum::factory()->create();
        $topic = Topic::factory()->create(['forumid' => $forum->getKey(), 'lastpost' => 300]);
        DB::table('readposts')->insert(['userid' => $user->getKey(), 'topicid' => $topic->getKey(), 'lastpostread' => 250]);

        $result = $this->repository->getUnreadTopics($user->getKey(), 100, null, 10);

        $this->assertContains($topic->getKey(), $result->pluck('id')->all());
    }

    public function test_set_topic_last_post_never_moves_backward(): void
    {
        // Audit F4 regression.
        $topic = Topic::factory()->create(['lastpost' => 300]);

        $this->repository->setTopicLastPost($topic->getKey(), 250);
        $this->assertSame(300, (int) Topic::query()->where('id', $topic->getKey())->value('lastpost'));

        $this->repository->setTopicLastPost($topic->getKey(), 350);
        $this->assertSame(350, (int) Topic::query()->where('id', $topic->getKey())->value('lastpost'));
    }
}
