<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\ForumLookupServiceInterface;
use App\Contracts\Repositories\ForumRepositoryInterface;
use App\Contracts\Repositories\PostRepositoryInterface;
use App\Models\Post;
use App\Models\User;
use App\Policies\PostPolicy;
use App\Policies\TopicPolicy;
use App\Repositories\PostLookupRepository;
use App\Repositories\TopicModerationRepository;
use App\Repositories\TopicRepository;
use App\Services\ForumCollaborators;
use App\Services\ForumCounters;
use App\Services\ForumModerationService;
use App\Support\Cache\NexusCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Mockery;
use Mockery\MockInterface;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\Support\FakeBonusLedgerService;
use Tests\TestCase;

/**
 * Audit2-3 regression: post/topic deletion must drop the same daily
 * counter caches that post creation clears — the forum index showed
 * inflated numbers for up to 30 minutes otherwise.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ForumModerationCacheInvalidationTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCurrentUser;

    /** @var list<string> */
    private array $forgotten = [];

    private int $initialObLevel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initialObLevel = ob_get_level();
    }

    protected function tearDown(): void
    {
        while (ob_get_level() > $this->initialObLevel) {
            ob_end_clean();
        }
        Mockery::close();
        parent::tearDown();
    }

    private function deleteAllowingPostPolicy(): PostPolicy
    {
        /** @var PostPolicy&MockInterface $policy */
        $policy = Mockery::mock(PostPolicy::class);
        $policy->shouldReceive('delete')->andReturn(true);

        return $policy;
    }

    public function test_delete_post_clears_daily_counter_caches(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => 5]);
        auth()->login($user);

        $post = new Post;
        $post->id = 42;
        $post->topicid = 10;
        $post->setAttribute('userid', (int) $user->getKey());

        /** @var PostLookupRepository&MockInterface $postLookup */
        $postLookup = Mockery::mock(PostLookupRepository::class);
        $postLookup->shouldReceive('getPost')->andReturn($post);
        $postLookup->shouldReceive('getPreviousPostId')->andReturn(7);
        $postLookup->shouldIgnoreMissing();

        /** @var PostRepositoryInterface&MockInterface $posts */
        $posts = Mockery::mock(PostRepositoryInterface::class);
        $posts->shouldReceive('deletePost')->andReturn(true);
        $posts->shouldIgnoreMissing();

        /** @var TopicRepository&MockInterface $topics */
        $topics = Mockery::mock(TopicRepository::class);
        $topics->shouldReceive('getTopicForumId')->andReturn(5);
        $topics->shouldIgnoreMissing();

        /** @var NexusCache&MockInterface $cache */
        $cache = Mockery::mock(NexusCache::class);
        $cache->shouldReceive('get')->andReturn(false);
        $cache->shouldReceive('forget')->withAnyArgs()->andReturnUsing(function (string $key): int {
            $this->forgotten[] = $key;

            return 1;
        });
        $cache->shouldIgnoreMissing();

        /** @var ForumRepositoryInterface&MockInterface $forums */
        $forums = Mockery::mock(ForumRepositoryInterface::class)->shouldIgnoreMissing();
        /** @var ForumLookupServiceInterface&MockInterface $lookup */
        $lookup = Mockery::mock(ForumLookupServiceInterface::class)->shouldIgnoreMissing();
        /** @var TopicPolicy&MockInterface $topicPolicy */
        $topicPolicy = Mockery::mock(TopicPolicy::class)->shouldIgnoreMissing();
        /** @var TopicModerationRepository&MockInterface $topicModeration */
        $topicModeration = Mockery::mock(TopicModerationRepository::class)->shouldIgnoreMissing();

        $service = new ForumModerationService(
            new ForumCollaborators(
                $forums,
                $topics,
                $posts,
                $postLookup,
                new FakeBonusLedgerService,
                $lookup,
            ),
            $cache,
            $topicPolicy,
            $this->deleteAllowingPostPolicy(),
            $topicModeration,
            new ForumCounters($cache),
        );

        $todayDate = date('Y-m-d');
        $request = Request::create('/forums.php', 'POST', [
            'postid' => 42,
            'sure' => 1,
        ]);

        $service->deletePost($request);

        $this->assertContains('forum_5_post_'.$todayDate.'_count', $this->forgotten);
        $this->assertContains('today_'.$todayDate.'_posts_count', $this->forgotten);
        $this->assertContains('total_posts_count', $this->forgotten);
    }
}
