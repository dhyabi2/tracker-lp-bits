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
 * Audit3-2/№8 regression: <form> is not a valid child of <tbody> — the
 * browser parser hoists it out of the table and the row checkboxes lose
 * their form owner, so bulk actions submit nothing. The form must wrap
 * the table instead.
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class TableFormStructureTest extends TestCase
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

    /**
     * A form tag between <tbody> and </tbody> is invalid HTML — the browser
     * hoists it out, orphaning the controls it was meant to own.
     */
    private static function assertNoFormInsideTbody(string $html): void
    {
        preg_match_all('#<tbody[^>]*>(.*?)</tbody>#s', $html, $matches);
        self::assertNotEmpty($matches[1], 'expected at least one tbody in the page');
        foreach ($matches[1] as $tbodyHtml) {
            self::assertStringNotContainsString('<form', $tbodyHtml);
        }
    }

    public function test_reports_bulk_form_wraps_the_table(): void
    {
        /** @var User $staff */
        $staff = User::factory()->create(['class' => UserClass::SYSOP->value]);
        /** @var User $reporter */
        $reporter = User::factory()->create();
        DB::table('reports')->insert([
            'addedby' => $reporter->id,
            'added' => now(),
            'reportid' => $reporter->id,
            'type' => 0,

            'reason' => 'test report',
        ]);

        $response = $this->withNexusCookie($staff)->get('/web/reports');

        $response->assertOk();
        $html = $response->getContent();
        self::assertNoFormInsideTbody((string) $html);
        // The checkbox must be preceded by the opening form tag of the bulk
        // form, or it submits nothing.
        $formPos = strpos((string) $html, 'action="/web/system/update"');
        $checkboxPos = strpos((string) $html, 'name="delreport[]"');
        self::assertNotFalse($checkboxPos, 'report checkbox missing');
        self::assertNotFalse($formPos, 'bulk form missing');
        self::assertLessThan($checkboxPos, $formPos, 'form must open before the checkbox');
    }

    public function test_invite_confirm_form_wraps_the_table(): void
    {
        /** @var User $inviter */
        $inviter = User::factory()->create(['class' => UserClass::USER->value]);
        User::factory()->create([
            'invited_by' => $inviter->id,
            'status' => 0,
        ]);

        $response = $this->withNexusCookie($inviter)->get('/web/invite');

        $response->assertOk();
        $html = (string) $response->getContent();
        self::assertNoFormInsideTbody($html);
        // Audit3-review regression: tinyint status is normalised to text —
        // a pending invitee renders the confirm checkbox.
        self::assertStringContainsString('name="conusr[]"', $html);
    }

    public function test_takeconfirm_confirms_only_own_pending_invitees(): void
    {
        /** @var User $inviter */
        $inviter = User::factory()->create(['class' => UserClass::USER->value]);
        /** @var User $pending */
        $pending = User::factory()->create([
            'invited_by' => $inviter->id,
            'status' => 0,
        ]);
        /** @var User $stranger */
        $stranger = User::factory()->create(['status' => 0]);

        $response = $this->withNexusCookie($inviter)->post('/takeconfirm?id='.$inviter->id, [
            'conusr' => [$pending->id, $stranger->id],
        ]);

        $response->assertRedirect();
        self::assertSame(1, (int) DB::table('users')->where('id', $pending->id)->value('status'), 'own pending invitee confirmed');
        self::assertSame(0, (int) DB::table('users')->where('id', $stranger->id)->value('status'), 'foreign user untouched');
    }

    public function test_takeconfirm_rejects_non_owner(): void
    {
        /** @var User $inviter */
        $inviter = User::factory()->create(['class' => UserClass::USER->value]);
        /** @var User $pending */
        $pending = User::factory()->create([
            'invited_by' => $inviter->id,
            'status' => 0,
        ]);
        /** @var User $intruder */
        $intruder = User::factory()->create(['class' => UserClass::USER->value]);

        $this->withNexusCookie($intruder)->post('/takeconfirm?id='.$inviter->id, [
            'conusr' => [$pending->id],
        ]);

        self::assertSame(0, (int) DB::table('users')->where('id', $pending->id)->value('status'), 'non-owner cannot confirm');
    }

    public function test_invite_confirmed_filter_does_not_return_pending(): void
    {
        /** @var User $inviter */
        $inviter = User::factory()->create(['class' => UserClass::USER->value]);
        User::factory()->create([
            'invited_by' => $inviter->id,
            'status' => 0,
        ]);

        $response = $this->withNexusCookie($inviter)->get('/web/invite?menu=invitee&status=confirmed');

        $response->assertOk();
        // The only invitee is pending — the confirmed filter must not match it.
        self::assertStringNotContainsString('name="conusr[]"', (string) $response->getContent());
    }
}
