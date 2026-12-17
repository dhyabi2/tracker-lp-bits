<?php

declare(strict_types=1);

namespace Tests\Integration\Repositories;

use App\Models\Forum;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Repositories\TopicModerationRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Unit tests for TopicModerationRepository.
 *
 * Covers deleteTopic(), moveTopic(), updateTopicLocked(),
 * updateTopicSticky(), updateTopicHighlight().
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class TopicModerationRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    private TopicModerationRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = app(TopicModerationRepository::class);
    }

    public function test_delete_topic_removes_topic_posts_and_readposts(): void
    {
        $forum = Forum::factory()->create(['topiccount' => 5, 'postcount' => 10]);
        $user = User::factory()->create();
        $topic = Topic::factory()->create(['forumid' => $forum->getKey()]);
        Post::factory()->create(['topicid' => $topic->getKey()]);
        DB::table('readposts')->insert([
            'userid' => $user->getKey(),
            'topicid' => $topic->getKey(),
            'lastpostread' => 1,
        ]);

        $this->repository->deleteTopic($topic->getKey());

        $this->assertDatabaseMissing('topics', ['id' => $topic->getKey()]);
        $this->assertDatabaseMissing('posts', ['topicid' => $topic->getKey()]);
        $this->assertDatabaseMissing('readposts', ['topicid' => $topic->getKey()]);
    }

    public function test_move_topic_changes_forum_and_adjusts_counts(): void
    {
        $oldForum = Forum::factory()->create(['topiccount' => 5, 'postcount' => 10]);
        $newForum = Forum::factory()->create(['topiccount' => 3, 'postcount' => 6]);
        $topic = Topic::factory()->create(['forumid' => $oldForum->getKey()]);
        Post::factory()->create(['topicid' => $topic->getKey()]);
        Post::factory()->create(['topicid' => $topic->getKey()]);

        $this->repository->moveTopic($topic->getKey(), $newForum->getKey());

        $this->assertSame($newForum->getKey(), Topic::query()->where('id', $topic->getKey())->value('forumid'));
        $this->assertSame(4, (int) Forum::query()->where('id', $oldForum->getKey())->value('topiccount'));
        $this->assertSame(8, (int) Forum::query()->where('id', $oldForum->getKey())->value('postcount'));
        $this->assertSame(4, (int) Forum::query()->where('id', $newForum->getKey())->value('topiccount'));
        $this->assertSame(8, (int) Forum::query()->where('id', $newForum->getKey())->value('postcount'));
    }

    public function test_delete_topic_clamps_counters_at_zero(): void
    {
        $forum = Forum::factory()->create(['topiccount' => 0, 'postcount' => 0]);
        $topic = Topic::factory()->create(['forumid' => $forum->getKey()]);

        $this->repository->deleteTopic($topic->getKey());

        $this->assertSame(0, (int) Forum::query()->where('id', $forum->getKey())->value('topiccount'));
        $this->assertSame(0, (int) Forum::query()->where('id', $forum->getKey())->value('postcount'));
    }

    public function test_move_topic_clamps_counters_at_zero(): void
    {
        $oldForum = Forum::factory()->create(['topiccount' => 0, 'postcount' => 0]);
        $newForum = Forum::factory()->create(['topiccount' => 0, 'postcount' => 0]);
        $topic = Topic::factory()->create(['forumid' => $oldForum->getKey()]);
        Post::factory()->create(['topicid' => $topic->getKey()]);
        Post::factory()->create(['topicid' => $topic->getKey()]);

        $this->repository->moveTopic($topic->getKey(), $newForum->getKey());

        $this->assertSame(0, (int) Forum::query()->where('id', $oldForum->getKey())->value('topiccount'));
        $this->assertSame(0, (int) Forum::query()->where('id', $oldForum->getKey())->value('postcount'));
        $this->assertSame(1, (int) Forum::query()->where('id', $newForum->getKey())->value('topiccount'));
        $this->assertSame(2, (int) Forum::query()->where('id', $newForum->getKey())->value('postcount'));
    }

    public function test_repeated_delete_topic_does_not_double_decrement_counters(): void
    {
        // Audit F2 regression: the second delete finds no topic and must
        // leave counters alone — previously they dropped twice.
        $forum = Forum::factory()->create(['topiccount' => 4, 'postcount' => 10]);
        $topic = Topic::factory()->create(['forumid' => $forum->getKey()]);
        Post::factory()->create(['topicid' => $topic->getKey()]);

        $first = $this->repository->deleteTopic($topic->getKey());
        $second = $this->repository->deleteTopic($topic->getKey());

        $this->assertTrue($first);
        $this->assertFalse($second);
        $this->assertSame(3, (int) Forum::query()->where('id', $forum->getKey())->value('topiccount'));
        $this->assertSame(9, (int) Forum::query()->where('id', $forum->getKey())->value('postcount'));
    }

    public function test_repeated_move_topic_does_not_double_increment_destination(): void
    {
        // Audit F2 regression: a repeated move is a no-op transition.
        $oldForum = Forum::factory()->create(['topiccount' => 2, 'postcount' => 5]);
        $newForum = Forum::factory()->create(['topiccount' => 1, 'postcount' => 1]);
        $topic = Topic::factory()->create(['forumid' => $oldForum->getKey()]);
        Post::factory()->create(['topicid' => $topic->getKey()]);

        $this->repository->moveTopic($topic->getKey(), $newForum->getKey());
        $this->repository->moveTopic($topic->getKey(), $newForum->getKey());

        $this->assertSame(2, (int) Forum::query()->where('id', $newForum->getKey())->value('topiccount'));
        $this->assertSame(2, (int) Forum::query()->where('id', $newForum->getKey())->value('postcount'));
        $this->assertSame(1, (int) Forum::query()->where('id', $oldForum->getKey())->value('topiccount'));
    }

    public function test_move_topic_returns_true_when_same_forum(): void
    {
        $forum = Forum::factory()->create();
        $topic = Topic::factory()->create(['forumid' => $forum->getKey()]);

        $result = $this->repository->moveTopic($topic->getKey(), $forum->getKey());

        $this->assertTrue($result);
    }

    public function test_update_topic_locked_updates_locked_flag(): void
    {
        $topic = Topic::factory()->create(['locked' => false]);

        $this->repository->updateTopicLocked($topic->getKey(), true);

        $this->assertTrue((bool) Topic::query()->where('id', $topic->getKey())->value('locked'));
    }

    public function test_update_topic_sticky_updates_sticky_value(): void
    {
        $topic = Topic::factory()->create(['sticky' => false]);

        $this->repository->updateTopicSticky($topic->getKey(), true);

        $this->assertTrue((bool) Topic::query()->where('id', $topic->getKey())->value('sticky'));
    }

    public function test_update_topic_highlight_updates_hlcolor(): void
    {
        $topic = Topic::factory()->create(['hlcolor' => 0]);

        $this->repository->updateTopicHighlight($topic->getKey(), 5);

        $this->assertSame(5, (int) Topic::query()->where('id', $topic->getKey())->value('hlcolor'));
    }
}
