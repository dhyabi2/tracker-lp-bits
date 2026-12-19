<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Redis;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Audit2-8 regression: texts queued through MsgAlert are runtime plain
 * strings — they must reach the chrome alerts as escaped plain text, not
 * trusted HTML.
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class MsgAlertRenderingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_msgalert_text_is_escaped_in_chrome_alerts(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $key = 'nexus_alerts:'.$user->getKey();
        $payload = (string) json_encode([
            'name' => 'audit2_test_alert',
            'deadline' => time() + 3600,
            'text' => '<script>alert(1)</script>plain',
            'url' => '',
            'color' => 'red',
        ]);

        try {
            Redis::connection()->client()->rPush($key, $payload);

            $response = $this->withNexusCookie($user)->get('/web/faq');
            $response->assertOk();
            $html = (string) $response->getContent();

            $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
            $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;plain', $html);
        } finally {
            Redis::connection()->client()->del($key);
        }
    }
}
