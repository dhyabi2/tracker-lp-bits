<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserClass;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Audit3 mediums regression: label/for pairing (№4), empty states (№5),
 * single-pass avatar escaping (№7).
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class UiAudit3MediumTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Settings::resetCache();
    }

    protected function tearDown(): void
    {
        Settings::resetCache();
        parent::tearDown();
    }

    public function test_location_labels_pair_with_existing_ids(): void
    {
        /** @var User $staff */
        $staff = User::factory()->create(['class' => UserClass::SYSOP->value]);

        $response = $this->withNexusCookie($staff)->get('/web/location');
        $response->assertOk();
        $html = (string) $response->getContent();

        preg_match_all('#<label[^>]*\sfor="([^"]+)"#', $html, $m);
        self::assertNotEmpty($m[1], 'expected labels on the location page');
        foreach ($m[1] as $for) {
            self::assertMatchesRegularExpression(
                '#\sid=["\']'.preg_quote($for, '#').'["\']#',
                $html,
                "label for=\"$for\" has no matching input id"
            );
        }
    }

    public function test_bonus_log_shows_empty_state_without_rows(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->withNexusCookie($user)->get('/web/bonus-log');
        $response->assertOk();
        self::assertStringContainsString('None', (string) $response->getContent());
    }

    public function test_reports_without_reports_shows_no_report_page(): void
    {
        /** @var User $staff */
        $staff = User::factory()->create(['class' => UserClass::SYSOP->value]);

        // The controller short-circuits to a 404 "no reports" page, so the
        // empty-table branch is unreachable — the audit's concern does not
        // apply here; this pins the actual contract.
        $response = $this->withNexusCookie($staff)->get('/web/reports');
        $response->assertStatus(404);
    }

    public function test_friend_avatar_url_is_escaped_exactly_once(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['avatar' => 'https://img.test/a&b.png']);
        /** @var User $viewer */
        $viewer = User::factory()->create();
        DB::table('friends')->insert([
            'userid' => $viewer->id,
            'friendid' => $user->id,
        ]);

        $response = $this->withNexusCookie($viewer)->get('/web/friends');
        $response->assertOk();
        $html = (string) $response->getContent();
        // Single output-layer pass: & becomes &amp; — no double encoding.
        self::assertStringContainsString('a&amp;b.png', $html);
        self::assertStringNotContainsString('&amp;amp;', $html);
    }
}
