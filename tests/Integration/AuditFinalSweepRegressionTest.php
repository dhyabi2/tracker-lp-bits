<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Enums\HitAndRunStatus;
use App\Http\Controllers\CommentController;
use App\Http\Requests\PrepareCommentRequest;
use App\Models\Attendance;
use App\Models\HitAndRun;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\AttendanceRepository;
use App\Repositories\HitAndRunRepository;
use App\Repositories\PageLayoutRepository;
use App\Support\Cache\NexusCache;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Regression coverage for the final audit sweep: C1 comment "0",
 * H1 filtered pagination count, A1 calendar-day retroactive boundary,
 * U2 monotone last_access, K2 numeric-string cache round-trip.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class AuditFinalSweepRegressionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_hit_and_run_count_applies_search_id_filter(): void
    {
        // Audit H1: count and row queries must share the id filter —
        // otherwise the paginator offers pages of nothing.
        $user = User::factory()->create();
        $repository = app(HitAndRunRepository::class);
        $status = HitAndRunStatus::INSPECTING->value;
        HitAndRun::factory()->count(2)->create(['uid' => $user->getKey(), 'status' => $status]);

        $this->assertSame(2, $repository->countForUser((int) $user->getKey(), $status));
        $this->assertSame(0, $repository->countForUser((int) $user->getKey(), $status, 999999));
    }

    public function test_retroactive_attendance_accepts_last_calendar_day_of_window(): void
    {
        // Audit A1 regression: the 30th calendar day back is inside the
        // window at any hour — the fractional time diff used to reject it
        // from noon onward.
        Carbon::setTestNow(Carbon::parse('2026-12-17 12:00:00'));
        try {
            $user = User::factory()->create();
            DB::table('attendance')->insert([
                'uid' => $user->getKey(),
                'added' => '2026-12-17 08:00:00',
                'points' => 0,
                'days' => 1,
                'total_days' => 1,
            ]);
            $repository = app(AttendanceRepository::class);

            // 17 Nov is exactly 30 calendar days before 17 Dec — inside
            // the MAX_RETROACTIVE_DAYS window, so no exception about the
            // target date; it may only fail later for other reasons.
            try {
                $repository->retroactive($user, '2026-11-17');
            } catch (\LogicException $e) {
                $this->fail('30 calendar days back must be inside the window: '.$e->getMessage());
            } catch (\RuntimeException) {
                // already-attendance duplicate guard — acceptable outcome,
                // the date itself was accepted.
            }

            // 15 Nov is 32 days back — outside the window at any hour.
            $this->expectException(\LogicException::class);
            $repository->retroactive($user, '2026-11-15');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_last_access_never_moves_backward(): void
    {
        // Audit U2 regression: a stale timestamp batch must not overwrite
        // a newer one on either table.
        $user = User::factory()->create();
        $repository = app(PageLayoutRepository::class);

        $repository->updateUser((int) $user->getKey(), ['last_access' => '2026-12-17 11:02:00']);
        $repository->updateUser((int) $user->getKey(), ['last_access' => '2026-12-17 11:01:00']);

        $this->assertSame('2026-12-17 11:02:00', (string) DB::table('users')->where('id', $user->getKey())->value('last_access'));
        $mirror = DB::table('user_activity')->where('user_id', $user->getKey())->value('last_access');
        $this->assertSame('2026-12-17 11:02:00', (string) $mirror);
    }

    public function test_nexus_cache_numeric_string_keeps_type(): void
    {
        // Audit K2 regression: "007" must round-trip as a string, not int 7.
        $cache = NexusCache::instance();
        if ($cache === null) {
            $this->markTestSkipped('NexusCache unavailable');
        }
        $cache->put('test_k2_numeric_string', '007', 60);
        $cache->put('test_k2_plain_int', 7, 60);

        $this->assertSame('007', $cache->get('test_k2_numeric_string'));
        $this->assertSame(7, $cache->get('test_k2_plain_int'));

        $cache->forget('test_k2_numeric_string');
        $cache->forget('test_k2_plain_int');
    }

    public function test_comment_text_zero_is_stored(): void
    {
        // Audit C1 regression: the comment text "0" survives prepareData —
        // bare array_filter used to strip it before insert.
        /** @var User $user */
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create(['owner' => $user->getKey()]);
        $controller = app(CommentController::class);
        $this->actingAs($user);
        $request = PrepareCommentRequest::create('/api/comments', 'POST', [
            'type' => 'torrent',
            'torrent_id' => $torrent->getKey(),
            'text' => '0',
        ]);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();

        $controller->store($request);

        $this->assertSame('0', (string) DB::table('comments')->where('torrent', $torrent->getKey())->orderByDesc('id')->value('text'));
    }
}
