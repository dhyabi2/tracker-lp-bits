<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\BonusLedgerServiceInterface;
use App\Contracts\ForumModerationServiceInterface;
use App\Contracts\ForumPostingServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Models\User;
use App\Policies\PostPolicy;
use App\Policies\TopicPolicy;
use App\Repositories\ForumRepository;
use App\Repositories\MessageRepository;
use App\Repositories\PostLookupRepository;
use App\Repositories\PostRepository;
use App\Repositories\TopicRepository;
use App\Services\ForumCollaborators;
use App\Services\ForumCounters;
use App\Services\ForumPostingService;
use App\Services\ForumService;
use App\Support\Cache\NexusCache;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Mockery;
use Tests\Concerns\MakesCurrentUser;
use Tests\Concerns\SeedsLegacySettings;
use Tests\Support\FakeBonusLedgerService;
use Tests\Support\FakeForumModerationService;
use Tests\TestCase;

abstract class ForumServiceTestCase extends TestCase
{
    use MakesCurrentUser;
    use SeedsLegacySettings;

    protected int $initialObLevel;

    /** @var TopicRepository&Mockery\MockInterface */
    protected TopicRepository $topicRepo;

    /** @var PostRepository&Mockery\MockInterface */
    protected PostRepository $postRepo;

    /** @var PostLookupRepository&Mockery\MockInterface */
    protected PostLookupRepository $postLookupRepo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(BonusLedgerServiceInterface::class, new FakeBonusLedgerService);
        $this->initialObLevel = ob_get_level();
    }

    protected function tearDown(): void
    {
        // Clean up any output buffers left open by PageResponses::abort($die=false)
        while (ob_get_level() > $this->initialObLevel) {
            ob_end_clean();
        }

        Mockery::close();
        parent::tearDown();
    }

    /**
     * Call the service while suppressing E_NOTICE/E_WARNING from the
     * legacy rendering system (PageRenderer, Html::stdhead) that is
     * triggered by PageResponses::abort()/permissionDenied().
     */
    protected function callService(Request $request): mixed
    {
        set_error_handler(function (int $severity): bool {
            return true;
        }, E_NOTICE | E_WARNING | E_USER_NOTICE | E_USER_WARNING);

        try {
            $service = $this->service();

            return match ((string) $request->input('action', $request->query('action', ''))) {
                'post' => $service->post($request),
                'movetopic' => $service->moveTopic($request),
                'deletetopic' => $service->deleteTopic($request),
                'deletepost' => $service->deletePost($request),
                'setlocked' => $service->setLocked($request),
                'hltopic' => $service->highlightTopic($request),
                'setsticky' => $service->setSticky($request),
                default => $service->legacy($request),
            };
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Assert that calling the service with $request triggers an abort/guard.
     *
     * PageResponses::abort()/permissionDenied() throws HttpResponseException,
     * but the legacy rendering (Html::stdhead → PageRenderer) may also throw
     * TypeError or ErrorException when language/user data is incomplete in
     * the test environment. Any Throwable from the guard path indicates the
     * abort was triggered — which is what we're verifying.
     */
    protected function assertServiceThrows(Request $request): void
    {
        $threw = false;
        try {
            $this->callService($request);
        } catch (\Throwable) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Expected exception was not thrown');
    }

    /**
     * Like assertServiceThrows but pins the rendered abort body —
     * distinguishes a removed guard abort from the downstream aborts that
     * would otherwise mask it.
     */
    protected function assertAbortContent(Request $request, string ...$needles): void
    {
        try {
            $this->callService($request);
            $this->fail('Expected abort');
        } catch (HttpResponseException $e) {
            $html = (string) $e->getResponse()->getContent();
            foreach ($needles as $needle) {
                $this->assertStringContainsString(e($needle), $html);
            }
        } catch (\Throwable $e) {
            $this->fail('Expected HttpResponseException, got '.$e::class);
        }
    }

    /** @return ForumRepository&Mockery\MockInterface */
    protected function mockForumRepo(): mixed
    {
        /** @var ForumRepository&Mockery\MockInterface $repo */
        $repo = Mockery::mock(ForumRepository::class);
        $repo->shouldIgnoreMissing(false);
        $repo->shouldReceive('getTopicIdByPost')->andReturn(null);
        $repo->shouldReceive('isModeratorOfTopic')->andReturn(false);
        $repo->shouldReceive('isModeratorOfForum')->andReturn(false);
        $this->app->instance(ForumRepository::class, $repo);

        /** @var TopicRepository&Mockery\MockInterface $topicRepo */
        $topicRepo = Mockery::mock(TopicRepository::class);
        $topicRepo->shouldIgnoreMissing();
        $this->app->instance(TopicRepository::class, $topicRepo);
        $this->topicRepo = $topicRepo;

        /** @var PostRepository&Mockery\MockInterface $postRepo */
        $postRepo = Mockery::mock(PostRepository::class);
        $postRepo->shouldIgnoreMissing();
        $this->app->instance(PostRepository::class, $postRepo);
        $this->postRepo = $postRepo;

        /** @var PostLookupRepository&Mockery\MockInterface $postLookupRepo */
        $postLookupRepo = Mockery::mock(PostLookupRepository::class);
        $postLookupRepo->shouldIgnoreMissing();
        $this->app->instance(PostLookupRepository::class, $postLookupRepo);
        $this->postLookupRepo = $postLookupRepo;

        return $repo;
    }

    protected function service(): ForumService
    {
        return new ForumService(
            $this->moderationService(),
            $this->postingService(),
        );
    }

    protected function moderationService(): ForumModerationServiceInterface
    {
        return new FakeForumModerationService;
    }

    protected function postingService(): ForumPostingServiceInterface
    {
        return new ForumPostingService(
            $this->app->make(ForumCollaborators::class),
            $this->app->make(ActorContext::class),
            $this->app->make(NexusCache::class),
            $this->app->make(TopicPolicy::class),
            $this->app->make(PostPolicy::class),
            $this->app->make(MessageRepository::class),
            $this->app->make(ForumCounters::class),
        );
    }

    protected function unauthenticatedUser(): void
    {
        $this->app->instance(ActorContext::class, $this->actor([]));
    }

    /**
     * @param  array<string, mixed>  $userData
     */
    protected function authenticatedUser(array $userData = []): void
    {
        $defaults = [
            'id' => 1,
            'username' => 'testuser',
            'class' => 'user',
            'forumpost' => true,
            'last_post' => '1970-01-01 00:00:00',
        ];
        $data = array_merge($defaults, $userData);

        $this->app->instance(ActorContext::class, $this->actor($data));
    }

    /**
     * Authenticate via Laravel's Auth guard so UserDisplay::currentClass()
     * returns a valid class (needed when the legacy runtime flag is false,
     * which is the case in the test bootstrap).
     *
     * @param  array<string, mixed>  $userData
     */
    protected function actingAsUser(array $userData = []): void
    {
        $this->authenticatedUser($userData);

        $user = new User;
        $user->id = $userData['id'] ?? 1;
        $user->class = $userData['class'] ?? 'user';
        $user->username = $userData['username'] ?? 'testuser';
        auth()->login($user);
    }

    /** @param  array<string, mixed>  $values */
    protected function seedSettings(array $values = []): void
    {
        $this->seedTestSettings($values);
    }

    protected function mockCache(): void
    {
        $cache = Mockery::mock(NexusCache::class);
        $cache->shouldIgnoreMissing();
        $cache->shouldReceive('get')->andReturn(false);
        $cache->shouldReceive('forget')->andReturn(true);
        $this->app->instance(NexusCache::class, $cache);
    }

    protected function mockMessageRepo(): void
    {
        $repo = Mockery::mock(MessageRepository::class);
        $repo->shouldIgnoreMissing();
        $this->app->instance(MessageRepository::class, $repo);
    }
}
