<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Requests;

use App\Http\Requests\ContactstaffSubmitRequest;
use App\Http\Requests\LocationPostRequest;
use App\Http\Requests\MakePollRequest;
use App\Http\Requests\PollStoreRequest;
use App\Http\Requests\PollUpdateRequest;
use App\Http\Requests\SendContactStaffRequest;
use App\Http\Requests\SendStaffMessageRequest;
use App\Http\Requests\StoreMessageRequest;
use App\Http\Requests\UpdateForumSettingsRequest;
use App\Http\Requests\UpdatePersonalSettingsRequest;
use Illuminate\Support\Facades\Validator;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Audit L-series regression: form/API validation limits must not exceed the
 * backing column capacity — messages.subject varchar(128), users.signature
 * varchar(800), users.avatar varchar(255), polls.optionN varchar(40),
 * locations varchar(50/200) + int speeds. An input that passes validation
 * but overflows the column dies in MySQL with a 1406/1366 error.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ValidationLengthLimitsTest extends TestCase
{
    /** @param  array<string, mixed>  $rules */
    private function passes(array $rules, string $field, mixed $value): bool
    {
        return Validator::make([$field => $value], [$field => $rules[$field]])->passes();
    }

    public function test_message_subject_caps_at_128(): void
    {
        $rules = (new StoreMessageRequest)->rules();

        $this->assertTrue($this->passes($rules, 'subject', str_repeat('a', 128)));
        $this->assertFalse($this->passes($rules, 'subject', str_repeat('a', 129)));
    }

    public function test_signature_caps_at_800(): void
    {
        $rules = (new UpdateForumSettingsRequest)->rules();

        $this->assertTrue($this->passes($rules, 'signature', str_repeat('a', 800)));
        $this->assertFalse($this->passes($rules, 'signature', str_repeat('a', 801)));
    }

    public function test_avatar_caps_at_255(): void
    {
        $rules = (new UpdatePersonalSettingsRequest)->rules();

        foreach (['avatar', 'savatar'] as $field) {
            $this->assertTrue($this->passes($rules, $field, str_repeat('a', 255)), $field);
            $this->assertFalse($this->passes($rules, $field, str_repeat('a', 256)), $field);
        }
    }

    public function test_poll_options_cap_at_40_across_all_three_requests(): void
    {
        foreach ([new PollStoreRequest, new PollUpdateRequest, new MakePollRequest] as $request) {
            $rules = $request->rules();
            $this->assertTrue($this->passes($rules, 'option0', str_repeat('a', 40)), $request::class);
            $this->assertFalse($this->passes($rules, 'option0', str_repeat('a', 41)), $request::class);
            // The question column is varchar(255) — it must NOT share the
            // option cap.
            $this->assertTrue($this->passes($rules, 'question', str_repeat('a', 255)), $request::class);
        }
    }

    public function test_staff_message_subjects_cap_at_128(): void
    {
        foreach ([new SendStaffMessageRequest, new ContactstaffSubmitRequest, new SendContactStaffRequest] as $request) {
            $rules = $request->rules();
            $this->assertTrue($this->passes($rules, 'subject', str_repeat('a', 128)), $request::class);
            $this->assertFalse($this->passes($rules, 'subject', str_repeat('a', 129)), $request::class);
        }
    }

    public function test_location_fields_cap_at_column_sizes(): void
    {
        $rules = (new LocationPostRequest)->rules();

        foreach (['name' => 50, 'flagpic' => 50, 'location_main' => 200, 'location_sub' => 200] as $field => $cap) {
            $this->assertTrue($this->passes($rules, $field, str_repeat('a', $cap)), $field);
            $this->assertFalse($this->passes($rules, $field, str_repeat('a', $cap + 1)), $field);
        }
    }

    public function test_location_speeds_require_integers(): void
    {
        $rules = (new LocationPostRequest)->rules();

        foreach (['theory_upspeed', 'practical_upspeed', 'theory_downspeed', 'practical_downspeed'] as $field) {
            $this->assertTrue($this->passes($rules, $field, 100), $field);
            $this->assertTrue($this->passes($rules, $field, null), $field.' empty');
            $this->assertFalse($this->passes($rules, $field, 'fast'), $field.' non-numeric');
            $this->assertFalse($this->passes($rules, $field, -1), $field.' negative');
        }
    }
}
