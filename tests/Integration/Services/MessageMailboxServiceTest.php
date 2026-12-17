<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\DTOs\Auth\ActorContext;
use App\Models\Message;
use App\Models\User;
use App\Services\MessageMailboxService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\TestCase;

/**
 * Pins MessageMailboxService mailbox operations against real message rows
 * and the per-request actor (not the ambient guard).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class MessageMailboxServiceTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCurrentUser;

    private MessageMailboxService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(MessageMailboxService::class);
    }

    /** @param  array<string, mixed>  $data */
    private function actingAsActor(array $data): void
    {
        $this->app->instance(ActorContext::class, $this->actor($data));
    }

    public function test_markread_marks_message_as_read(): void
    {
        /** @var User $owner */
        $owner = User::factory()->create();
        /** @var User $sender */
        $sender = User::factory()->create();
        $message = Message::factory()->between($sender, $owner)->create(['unread' => true]);

        $this->actingAsActor(['id' => $owner->id]);

        $request = Request::create('/web/messages', 'POST', [
            'markread' => '1',
            'id' => $message->id,
            'box' => 0,
        ]);

        $response = $this->service->handleMoveOrDel($request);

        $this->assertStringContainsString('/web/messages', $response->getTargetUrl());
        $this->assertSame(0, (int) $message->fresh()->unread);
    }

    public function test_move_moves_messages_to_box(): void
    {
        /** @var User $owner */
        $owner = User::factory()->create();
        /** @var User $sender */
        $sender = User::factory()->create();
        $message = Message::factory()->between($sender, $owner)->create(['location' => 1]);

        $this->actingAsActor(['id' => $owner->id]);

        $request = Request::create('/web/messages', 'POST', [
            'move' => '1',
            'id' => $message->id,
            'box' => 2,
        ]);

        $response = $this->service->handleMoveOrDel($request);

        $this->assertStringContainsString('box=2', $response->getTargetUrl());
        $this->assertSame(2, (int) $message->fresh()->location);
    }

    public function test_delete_removes_own_inbox_message(): void
    {
        /** @var User $owner */
        $owner = User::factory()->create();
        /** @var User $sender */
        $sender = User::factory()->create();
        $message = Message::factory()->between($sender, $owner)->create(['location' => 1]);

        $this->actingAsActor(['id' => $owner->id]);

        $request = Request::create('/web/messages', 'POST', [
            'delete' => '1',
            'id' => $message->id,
        ]);

        $response = $this->service->handleMoveOrDel($request);

        $this->assertStringContainsString('/web/messages', $response->getTargetUrl());
        $this->assertNull(Message::query()->find($message->id));
    }

    public function test_delete_other_users_message_aborts(): void
    {
        /** @var User $owner */
        $owner = User::factory()->create();
        /** @var User $other */
        $other = User::factory()->create();
        /** @var User $sender */
        $sender = User::factory()->create();
        $message = Message::factory()->between($sender, $owner)->create(['location' => 1]);

        $this->actingAsActor(['id' => $other->id]);

        $request = Request::create('/web/messages', 'POST', [
            'delete' => '1',
            'id' => $message->id,
        ]);

        try {
            $this->service->handleMoveOrDel($request);
            $this->fail('expected HttpResponseException');
        } catch (HttpResponseException) {
            $this->assertNotNull(Message::query()->find($message->id));
        }
    }

    public function test_stale_edit_form_does_not_delete_newer_mailboxes(): void
    {
        // M5 regression: the edit form is keyed by the boxes present when it
        // was rendered. A folder created afterwards (another tab) is absent
        // from the submission and must survive — with its messages.
        /** @var User $owner */
        $owner = User::factory()->create();
        $oldBox = (int) DB::table('pmboxes')->insertGetId([
            'userid' => $owner->id, 'boxnumber' => 2, 'name' => 'Old',
        ]);
        // Created in "another tab" after the form was rendered.
        $newBox = (int) DB::table('pmboxes')->insertGetId([
            'userid' => $owner->id, 'boxnumber' => 3, 'name' => 'New',
        ]);
        /** @var User $sender */
        $sender = User::factory()->create();
        $message = Message::factory()->between($sender, $owner)->create(['location' => 3, 'saved' => 0]);

        $this->actingAsActor(['id' => $owner->id]);

        // Stale form: only the old box's field — renamed, not emptied.
        $request = Request::create('/web/messages', 'POST', [
            'action2' => 'edit',
            'edit'.$oldBox => 'Old Renamed',
        ]);

        $response = $this->service->handleEditMailboxes($request);

        $this->assertStringContainsString('editmailboxes', $response->getTargetUrl());
        $this->assertSame('Old Renamed', DB::table('pmboxes')->where('id', $oldBox)->value('name'));
        $this->assertSame('New', DB::table('pmboxes')->where('id', $newBox)->value('name'));
        $this->assertNotNull(Message::query()->find($message->getKey()));
    }

    public function test_emptied_edit_field_deletes_mailbox(): void
    {
        /** @var User $owner */
        $owner = User::factory()->create();
        $box = (int) DB::table('pmboxes')->insertGetId([
            'userid' => $owner->id, 'boxnumber' => 2, 'name' => 'Doomed',
        ]);

        $this->actingAsActor(['id' => $owner->id]);

        $request = Request::create('/web/messages', 'POST', [
            'action2' => 'edit',
            'edit'.$box => '',
        ]);

        $this->service->handleEditMailboxes($request);

        $this->assertSame(0, DB::table('pmboxes')->where('id', $box)->count());
    }
}
