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
 * Audit3 lows regression: bitbucket-log single-pass escaping (№9),
 * PayPal button semantics (№16), header search aria-describedby (№19).
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class UiAudit3LowTest extends TestCase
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

    public function test_bitbucket_log_escapes_filename_exactly_once(): void
    {
        /** @var User $staff */
        $staff = User::factory()->create(['class' => UserClass::SYSOP->value]);
        DB::table('bitbucket')->insert([
            'owner' => $staff->id,
            'name' => 'a&b.png',
            'added' => now(),
            'public' => '1',
        ]);

        $response = $this->withNexusCookie($staff)->get('/web/bitbucketlog');

        $response->assertOk();
        $html = (string) $response->getContent();
        self::assertStringContainsString('a&amp;b.png', $html);
        self::assertStringNotContainsString('&amp;amp;', $html);
    }

    public function test_donate_paypal_uses_button_not_input_image(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->withNexusCookie($user)->get('/web/donate');

        $response->assertOk();
        self::assertStringNotContainsString('type="image"', (string) $response->getContent());
    }

    public function test_header_search_input_has_aria_describedby_target(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->withNexusCookie($user)->get('/web/torrents');

        $response->assertOk();
        $html = (string) $response->getContent();
        self::assertStringContainsString('aria-describedby="nxm-search-hint"', $html);
        self::assertStringContainsString('id="nxm-search-hint"', $html);
    }
}
