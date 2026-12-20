<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Phase 5.1: verify that the legacy checkuser/takeconfirm endpoints redirect
 * to the Filament UserResource instead of rendering the old admin pages.
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class CheckuserRedirectTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'null', 'app.debug' => false]);
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    public function test_checkuser_with_id_redirects_to_filament_user_view(): void
    {
        $admin = User::factory()->admin()->create();
        $response = $this->withNexusCookie($admin)->get('/checkuser?id=42');

        $response->assertStatus(302);
        $response->assertRedirect('/nexusphp/user/users/42');
    }

    public function test_checkuser_without_id_redirects_to_filament_user_list(): void
    {
        $admin = User::factory()->admin()->create();
        $response = $this->withNexusCookie($admin)->get('/checkuser');

        $response->assertStatus(302);
        $response->assertRedirect('/nexusphp/user/users');
    }

    public function test_takeconfirm_post_with_id_redirects_back_to_the_invite_page(): void
    {
        // takeconfirm is a live user-facing feature again (audit3): the inviter
        // confirms their own pending invitees from /web/invite. Filament never
        // covered it — regular users have no staff-panel access, so the old
        // redirect stub dead-ended the feature for exactly the people it
        // belongs to. Staff confirmation of arbitrary users stays in Filament.
        $admin = User::factory()->admin()->create();
        $response = $this->withNexusCookie($admin)->post('/takeconfirm', ['id' => 99]);

        $response->assertStatus(302);
        $response->assertRedirect('/web/invite?id=99&menu=invitee');
    }

    public function test_takeconfirm_post_without_id_redirects_back_to_the_invite_page(): void
    {
        $admin = User::factory()->admin()->create();
        $response = $this->withNexusCookie($admin)->post('/takeconfirm', []);

        $response->assertStatus(302);
        $response->assertRedirect('/web/invite?id=0&menu=invitee');
    }

    public function test_checkuser_with_invalid_id_redirects_to_list(): void
    {
        $admin = User::factory()->admin()->create();
        $response = $this->withNexusCookie($admin)->get('/checkuser?id=0');

        $response->assertStatus(302);
        $response->assertRedirect('/nexusphp/user/users');
    }
}
