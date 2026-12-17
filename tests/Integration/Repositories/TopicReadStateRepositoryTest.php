<?php

declare(strict_types=1);

namespace Tests\Integration\Repositories;

use App\Models\Topic;
use App\Models\User;
use App\Repositories\TopicReadStateRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Unit tests for TopicReadStateRepository.
 *
 * Covers getLastReadPosts(), markPostRead(), clearReadPosts().
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class TopicReadStateRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    private TopicReadStateRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = app(TopicReadStateRepository::class);
    }

    public function test_mark_post_read_inserts_when_no_existing_row(): void
    {
        $user = User::factory()->create();
        $topic = Topic::factory()->create();

        $result = $this->repository->markPostRead($user->getKey(), $topic->getKey(), 500, 0);

        $this->assertTrue($result);
        $this->assertDatabaseHas('readposts', [
            'userid' => $user->getKey(),
            'topicid' => $topic->getKey(),
            'lastpostread' => 500,
        ]);
    }

    public function test_mark_post_read_updates_when_post_id_exceeds_catchup(): void
    {
        $user = User::factory()->create();
        $topic = Topic::factory()->create();
        DB::table('readposts')->insert(['userid' => $user->getKey(), 'topicid' => $topic->getKey(), 'lastpostread' => 400]);

        $result = $this->repository->markPostRead($user->getKey(), $topic->getKey(), 500, 450);

        $this->assertTrue($result);
        $this->assertSame(500, (int) DB::table('readposts')->where('userid', $user->getKey())->where('topicid', $topic->getKey())->value('lastpostread'));
    }

    public function test_mark_post_read_does_not_update_when_post_id_below_catchup(): void
    {
        $user = User::factory()->create();
        $topic = Topic::factory()->create();
        DB::table('readposts')->insert(['userid' => $user->getKey(), 'topicid' => $topic->getKey(), 'lastpostread' => 500]);

        $result = $this->repository->markPostRead($user->getKey(), $topic->getKey(), 400, 500);

        $this->assertTrue($result);
        $this->assertSame(500, (int) DB::table('readposts')->where('userid', $user->getKey())->where('topicid', $topic->getKey())->value('lastpostread'));
    }

    public function test_concurrent_newer_write_is_not_regressed_by_older_write(): void
    {
        // Audit F3 regression: an update carrying a smaller post id must
        // not overwrite a newer cursor even when both pass the catchup
        // guard — the update itself is forward-only.
        $user = User::factory()->create();
        $topic = Topic::factory()->create();
        DB::table('readposts')->insert(['userid' => $user->getKey(), 'topicid' => $topic->getKey(), 'lastpostread' => 110]);

        $this->repository->markPostRead($user->getKey(), $topic->getKey(), 100, 90);

        $this->assertSame(110, (int) DB::table('readposts')->where('userid', $user->getKey())->where('topicid', $topic->getKey())->value('lastpostread'));
    }

    public function test_get_last_read_posts_returns_map_when_rows_exist(): void
    {
        $user = User::factory()->create();
        $topic1 = Topic::factory()->create();
        $topic2 = Topic::factory()->create();
        DB::table('readposts')->insert(['userid' => $user->getKey(), 'topicid' => $topic1->getKey(), 'lastpostread' => 500]);
        DB::table('readposts')->insert(['userid' => $user->getKey(), 'topicid' => $topic2->getKey(), 'lastpostread' => 600]);

        $result = $this->repository->getLastReadPosts($user->getKey());

        $this->assertNotNull($result);
        $this->assertSame(500, $result[$topic1->getKey()]);
        $this->assertSame(600, $result[$topic2->getKey()]);
    }

    public function test_get_last_read_posts_returns_null_when_no_rows(): void
    {
        $result = $this->repository->getLastReadPosts(999);

        $this->assertNull($result);
    }

    public function test_clear_read_posts_removes_all_rows_for_user(): void
    {
        $user = User::factory()->create();
        $topic1 = Topic::factory()->create();
        $topic2 = Topic::factory()->create();
        DB::table('readposts')->insert(['userid' => $user->getKey(), 'topicid' => $topic1->getKey(), 'lastpostread' => 500]);
        DB::table('readposts')->insert(['userid' => $user->getKey(), 'topicid' => $topic2->getKey(), 'lastpostread' => 600]);

        $this->repository->clearReadPosts($user->getKey());

        $this->assertDatabaseMissing('readposts', ['userid' => $user->getKey()]);
    }
}
