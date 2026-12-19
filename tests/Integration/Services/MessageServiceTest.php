<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Models\Message;
use App\Models\User;
use App\Policies\MessagePolicy;
use App\Repositories\MailboxRepository;
use App\Repositories\MessageLookupRepository;
use App\Repositories\MessageRepository;
use App\Repositories\UserAccountRepository;
use App\Services\MessageMailboxService;
use App\Services\MessageService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Mockery\MockInterface;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Unit tests for MessageService.
 *
 * Covers takeMessage (POST validation, send success, forward validation,
 * PM rejection rules), deletemessage (inbox/outbox delete, invalid id,
 * unknown type), and handleMessagesActionPublic (action routing,
 * viewmessage redirect, non-POST guard).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class MessageServiceTest extends TestCase
{
    use DatabaseTransactions;

    private MessageService $service;

    private int $initialObLevel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initialObLevel = ob_get_level();
        Redis::connection()->flushdb();
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('messages')->delete();
        DB::table('pmboxes')->delete();
        DB::table('blocks')->delete();
        DB::table('friends')->delete();
        DB::table('users')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');

        $this->service = new MessageService(
            app(MessagePolicy::class),
            app(MessageMailboxService::class),
            new MessageLookupRepository,
            new UserAccountRepository,
            new MessageRepository,
        );
    }

    protected function tearDown(): void
    {
        while (ob_get_level() > $this->initialObLevel) {
            ob_end_clean();
        }
        Mockery::close();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $overrides */
    private function createUser(array $overrides = []): User
    {
        $id = (int) DB::table('users')->insertGetId(array_merge([
            'username' => 'user_'.uniqid(),
            'email' => 'user_'.uniqid().'@test.com',
            'passhash' => 'hash',
            'secret' => 'secret',
            'passkey' => str_pad((string) mt_rand(1, 999999), 32, '0'),
            'class' => 1,
            'added' => now()->toDateTimeString(),
            'last_access' => now()->toDateTimeString(),
            'status' => 1,
            'enabled' => 1,
            'parked' => 0,
            'downloadpos' => 1,
            'seedbonus' => 100.0,
            'acceptpms' => 0,
            'notifs' => '',
            'last_pm' => null,
        ], $overrides));

        return User::query()->findOrFail($id);
    }

    /** @param  array<string, mixed>  $overrides */
    private function createMessage(int $senderId, int $receiverId, array $overrides = []): int
    {
        return (int) DB::table('messages')->insertGetId(array_merge([
            'sender' => $senderId,
            'receiver' => $receiverId,
            'added' => now()->toDateTimeString(),
            'subject' => 'Test subject',
            'msg' => 'Test message body',
            'location' => 1,
            'unread' => 1,
            'saved' => 0,
        ], $overrides));
    }

    private function login(User $user): void
    {
        auth()->login($user);
    }

    /** @return MessageRepository&MockInterface */
    private function mockMessageRepo(): mixed
    {
        /** @var MessageRepository&MockInterface $repo */
        $repo = Mockery::mock(MessageRepository::class);
        $repo->shouldIgnoreMissing();
        $this->app->instance(MessageRepository::class, $repo);
        $this->service = new MessageService(
            app(MessagePolicy::class),
            new MessageMailboxService(
                $repo,
                app(MailboxRepository::class),
            ),
            new MessageLookupRepository,
            new UserAccountRepository,
            new MessageRepository,
        );

        return $repo;
    }

    /**
     * Call the service while suppressing E_NOTICE/E_WARNING from the
     * legacy rendering system triggered by PageResponses::abort().
     */
    private function callService(callable $callback): mixed
    {
        set_error_handler(function (int $severity): bool {
            return true;
        }, E_NOTICE | E_WARNING | E_USER_NOTICE | E_USER_WARNING);

        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Assert that calling the service throws (PageResponses::abort or
     * any Throwable from the legacy rendering system).
     */
    private function assertServiceThrows(callable $callback): void
    {
        $threw = false;
        try {
            $this->callService($callback);
        } catch (\Throwable) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Expected exception was not thrown');
    }

    /**
     * Assert the service aborts with the rendered page — pins the abort
     * site: a removed guard falls into a downstream abort with different
     * text, or a non-HttpResponseException error.
     */
    private function assertServiceAborts(callable $callback, string ...$needles): void
    {
        try {
            $this->callService($callback);
            $this->fail('Expected HttpResponseException');
        } catch (HttpResponseException $e) {
            $html = (string) $e->getResponse()->getContent();
            foreach ($needles as $needle) {
                $this->assertStringContainsString(e($needle), $html);
            }
        } catch (\Throwable $e) {
            $this->fail('Expected HttpResponseException, got '.$e::class);
        }
    }

    // ─── Instantiation ────────────────────────────────────────────────

    public function test_can_instantiate_service(): void
    {
        $service = new MessageService(
            app(MessagePolicy::class),
            app(MessageMailboxService::class),
            new MessageLookupRepository,
            new UserAccountRepository,
            new MessageRepository,
        );

        $this->assertInstanceOf(MessageService::class, $service);
    }

    // ─── takeMessage: validation / abort paths ────────────────────────

    public function test_take_message_rejects_non_post_method(): void
    {
        $sender = $this->createUser();
        $this->login($sender);

        $request = Request::create('/messages.php', 'GET', [
            'receiver' => 1,
            'body' => 'Hello',
        ]);

        $this->assertServiceThrows(fn () => $this->service->takeMessage($request));
    }

    public function test_take_message_rejects_unauthenticated_user(): void
    {

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => 1,
            'body' => 'Hello',
        ]);

        // 'Permission Denied!' pins the unauthenticated abort — removing it
        // falls into the nonexistent-recipient abort instead.
        $this->assertServiceAborts(fn () => $this->service->takeMessage($request), 'Permission Denied!');
    }

    public function test_take_message_rejects_zero_receiver(): void
    {
        $sender = $this->createUser();
        $this->login($sender);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => 0,
            'body' => 'Hello',
            'subject' => 'Test',
        ]);

        $this->assertServiceThrows(fn () => $this->service->takeMessage($request));
    }

    public function test_take_message_rejects_empty_body(): void
    {
        $sender = $this->createUser();
        $recipient = $this->createUser();
        $this->login($sender);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => $recipient->id,
            'body' => '',
            'subject' => 'Test',
        ]);

        $this->assertServiceThrows(fn () => $this->service->takeMessage($request));
    }

    public function test_take_message_rejects_forward_with_zero_origmsg(): void
    {
        $sender = $this->createUser();
        $this->login($sender);

        $request = Request::create('/messages.php', 'POST', [
            'forward' => '1',
            'origmsg' => 0,
            'body' => 'Hello',
            'subject' => 'Test',
        ]);

        $this->assertServiceThrows(fn () => $this->service->takeMessage($request));
    }

    public function test_take_message_rejects_parked_recipient(): void
    {
        $sender = $this->createUser();
        $recipient = $this->createUser(['parked' => 1]);
        $this->login($sender);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => $recipient->id,
            'body' => 'Hello',
            'subject' => 'Test',
        ]);

        // 'This account is parked.' pins the parked-recipient abort —
        // removing it falls into the acceptpms refusal branches instead.
        $this->assertServiceAborts(fn () => $this->service->takeMessage($request), 'This account is parked.');
    }

    public function test_take_message_rejects_recipient_blocking_all_pms(): void
    {
        $sender = $this->createUser();
        $recipient = $this->createUser(['acceptpms' => 2]);
        $this->login($sender);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => $recipient->id,
            'body' => 'Hello',
            'subject' => 'Test',
        ]);

        $this->assertServiceThrows(fn () => $this->service->takeMessage($request));
    }

    public function test_take_message_rejects_recipient_friends_only(): void
    {
        $sender = $this->createUser();
        $recipient = $this->createUser(['acceptpms' => 1]);
        $this->login($sender);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => $recipient->id,
            'body' => 'Hello',
            'subject' => 'Test',
        ]);

        $this->assertServiceThrows(fn () => $this->service->takeMessage($request));
    }

    // ─── takeMessage: success path ────────────────────────────────────

    public function test_take_message_succeeds_and_creates_message(): void
    {
        $sender = $this->createUser(['last_pm' => null]);
        $recipient = $this->createUser(['acceptpms' => 0, 'notifs' => '']);
        $this->login($sender);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => $recipient->id,
            'body' => 'Hello world',
            'subject' => 'Test subject',
        ]);

        $result = $this->callService(fn () => $this->service->takeMessage($request));

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertSame(1, DB::table('messages')->count());
        $msg = DB::table('messages')->first();
        $this->assertNotNull($msg);
        $this->assertSame($sender->id, (int) $msg->sender);
        $this->assertSame($recipient->id, (int) $msg->receiver);
        $this->assertSame('Hello world', $msg->msg);
        $this->assertSame('Test subject', $msg->subject);
    }

    public function test_flood_window_blocks_pm_younger_than_countdown(): void
    {
        // Audit2-5 regression: a PM sent 30 s ago is inside the 60 s
        // window — the old 10 s window let it through while the countdown
        // still told the user to wait.
        $sender = $this->createUser(['last_pm' => now()->subSeconds(30)->toDateTimeString()]);
        $recipient = $this->createUser(['acceptpms' => 0, 'notifs' => '']);
        $this->login($sender);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => $recipient->id,
            'body' => 'Hello',
            'subject' => 'Test',
        ]);

        $thrown = null;
        try {
            $this->callService(fn () => $this->service->takeMessage($request));
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, '30 s since the last PM must still be blocked by the 60 s window');
        $this->assertSame(0, DB::table('messages')->where('sender', $sender->id)->count());
    }

    public function test_flood_window_passes_pm_older_than_countdown(): void
    {
        // Audit2-5: 61 s since the last PM is outside the window — the
        // countdown promised the wait is over, so the send must go through.
        $sender = $this->createUser(['last_pm' => now()->subSeconds(61)->toDateTimeString()]);
        $recipient = $this->createUser(['acceptpms' => 0, 'notifs' => '']);
        $this->login($sender);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => $recipient->id,
            'body' => 'Hello',
            'subject' => 'Test',
        ]);

        $thrown = null;
        try {
            $this->callService(fn () => $this->service->takeMessage($request));
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNull($thrown, '61 s since the last PM must pass the window');
        $this->assertSame(1, DB::table('messages')->where('sender', $sender->id)->count());
    }

    public function test_take_message_updates_sender_last_pm(): void
    {
        $sender = $this->createUser(['last_pm' => null]);
        $recipient = $this->createUser(['acceptpms' => 0, 'notifs' => '']);
        $this->login($sender);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => $recipient->id,
            'body' => 'Hello',
            'subject' => 'Test',
        ]);

        $this->callService(fn () => $this->service->takeMessage($request));

        $lastPm = DB::table('users')->where('id', $sender->id)->value('last_pm');
        $this->assertNotNull($lastPm);
        $this->assertNotSame('', (string) $lastPm);
    }

    public function test_take_message_redirects_to_messages_php(): void
    {
        $sender = $this->createUser(['last_pm' => null]);
        $recipient = $this->createUser(['acceptpms' => 0, 'notifs' => '']);
        $this->login($sender);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => $recipient->id,
            'body' => 'Hello',
            'subject' => 'Test',
        ]);

        $result = $this->callService(fn () => $this->service->takeMessage($request));

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/web/messages', $result->getTargetUrl());
    }

    // ─── deletemessage ────────────────────────────────────────────────

    public function test_delete_message_rejects_invalid_id(): void
    {
        $user = $this->createUser();
        $this->login($user);

        $request = Request::create('/messages.php', 'POST', [
            'id' => 0,
            'type' => 'in',
        ]);

        $this->assertServiceThrows(fn () => $this->service->deletemessage($request));
    }

    public function test_delete_message_rejects_unauthenticated_user(): void
    {

        $request = Request::create('/messages.php', 'POST', [
            'id' => 1,
            'type' => 'in',
        ]);

        // 'Bad message ID' pins the unauthenticated abort — removing it
        // falls into the not-suggested abort for the missing message.
        $this->assertServiceAborts(fn () => $this->service->deletemessage($request), 'Bad message ID');
    }

    public function test_delete_message_inbox_deletes_message(): void
    {
        $sender = $this->createUser();
        $receiver = $this->createUser();
        $this->login($receiver);

        $msgId = $this->createMessage($sender->id, $receiver->id, [
            'location' => 1,
            'saved' => 0,
        ]);

        $request = Request::create('/messages.php', 'POST', [
            'id' => $msgId,
            'type' => 'in',
        ]);

        $result = $this->callService(fn () => $this->service->deletemessage($request));

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertSame(0, DB::table('messages')->count());
    }

    public function test_delete_message_outbox_updates_saved_flag(): void
    {
        $sender = $this->createUser();
        $receiver = $this->createUser();
        $this->login($sender);

        $msgId = $this->createMessage($sender->id, $receiver->id, [
            'location' => 1,
            'saved' => 1,
        ]);

        $request = Request::create('/messages.php', 'POST', [
            'id' => $msgId,
            'type' => 'out',
        ]);

        $result = $this->callService(fn () => $this->service->deletemessage($request));

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('out=1', $result->getTargetUrl());
        // Message should still exist but saved flag updated
        $this->assertSame(1, DB::table('messages')->count());
        $saved = DB::table('messages')->where('id', $msgId)->value('saved');
        $this->assertSame(0, (int) $saved);
    }

    /**
     * B-01: the receiver deleting an inbox PM the sender saved must not
     * destroy the row — it leaves the inbox (location=0) but stays in
     * the sender's saved box. The old `$msg->saved === 'yes'` compare
     * was always false on the boolean-cast attribute and hard-deleted.
     */
    public function test_delete_message_inbox_saved_by_sender_sets_location_zero(): void
    {
        $sender = $this->createUser();
        $receiver = $this->createUser();
        $this->login($receiver);

        $msgId = $this->createMessage($sender->id, $receiver->id, [
            'location' => 1,
            'saved' => 1,
        ]);

        $request = Request::create('/messages.php', 'POST', [
            'id' => $msgId,
            'type' => 'in',
        ]);

        $result = $this->callService(fn () => $this->service->deletemessage($request));

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $row = DB::table('messages')->where('id', $msgId)->first();
        $this->assertNotNull($row);
        $this->assertSame(0, (int) $row->location);
        $this->assertSame(0, (int) $row->unread);
        $this->assertSame(1, (int) $row->saved);
    }

    /**
     * B-01: outbox delete of a message already gone from the inbox AND
     * not saved must abort "not in sentbox" — the old `=== 'no'`
     * compare fell through and deleted the row instead.
     */
    public function test_delete_message_outbox_not_in_sentbox_aborts(): void
    {
        $sender = $this->createUser();
        $receiver = $this->createUser();
        $this->login($sender);

        $msgId = $this->createMessage($sender->id, $receiver->id, [
            'location' => 0,
            'saved' => 0,
        ]);

        $request = Request::create('/messages.php', 'POST', [
            'id' => $msgId,
            'type' => 'out',
        ]);

        $this->assertServiceThrows(fn () => $this->service->deletemessage($request));
        $this->assertSame(1, (int) DB::table('messages')->where('id', $msgId)->count());
    }

    public function test_delete_message_outbox_location_zero_deletes_row(): void
    {
        $sender = $this->createUser();
        $receiver = $this->createUser();
        $this->login($sender);

        $msgId = $this->createMessage($sender->id, $receiver->id, [
            'location' => 0,
            'saved' => 1,
        ]);

        $request = Request::create('/messages.php', 'POST', [
            'id' => $msgId,
            'type' => 'out',
        ]);

        $result = $this->callService(fn () => $this->service->deletemessage($request));

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertSame(0, (int) DB::table('messages')->where('id', $msgId)->count());
    }

    /**
     * B-01: reply-with-delete on an UNSAVED original message must delete
     * the row — the old `=== 'no'` compare sent everything to the
     * location=0 branch and leaked the row.
     */
    public function test_take_message_reply_delete_unsaved_origmsg_removes_row(): void
    {
        $other = $this->createUser();
        $sender = $this->createUser();
        $this->login($sender);

        $origId = $this->createMessage($other->id, $sender->id, [
            'location' => 1,
            'saved' => 0,
        ]);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => $other->id,
            'body' => 'Reply body',
            'subject' => 'Re: test',
            'origmsg' => $origId,
            'delete' => 'yes',
        ]);

        $this->callService(fn () => $this->service->takeMessage($request));

        $this->assertSame(0, (int) DB::table('messages')->where('id', $origId)->count());
    }

    public function test_take_message_reply_delete_saved_origmsg_sets_location_zero(): void
    {
        $other = $this->createUser();
        $sender = $this->createUser();
        $this->login($sender);

        $origId = $this->createMessage($other->id, $sender->id, [
            'location' => 1,
            'saved' => 1,
        ]);

        $request = Request::create('/messages.php', 'POST', [
            'receiver' => $other->id,
            'body' => 'Reply body',
            'subject' => 'Re: test',
            'origmsg' => $origId,
            'delete' => 'yes',
        ]);

        $this->callService(fn () => $this->service->takeMessage($request));

        $row = DB::table('messages')->where('id', $origId)->first();
        $this->assertNotNull($row);
        $this->assertSame(0, (int) $row->location);
    }

    public function test_delete_message_rejects_unknown_type(): void
    {
        $sender = $this->createUser();
        $receiver = $this->createUser();
        $this->login($receiver);

        $msgId = $this->createMessage($sender->id, $receiver->id);

        $request = Request::create('/messages.php', 'POST', [
            'id' => $msgId,
            'type' => 'invalid',
        ]);

        $this->assertServiceThrows(fn () => $this->service->deletemessage($request));
    }

    public function test_delete_message_inbox_rejects_non_owner(): void
    {
        $sender = $this->createUser();
        $receiver = $this->createUser();
        $otherUser = $this->createUser();
        $this->login($otherUser);

        $msgId = $this->createMessage($sender->id, $receiver->id);

        $request = Request::create('/messages.php', 'POST', [
            'id' => $msgId,
            'type' => 'in',
        ]);

        $this->assertServiceThrows(fn () => $this->service->deletemessage($request));
    }

    // ─── handleMessagesActionPublic ───────────────────────────────────

    public function test_handle_messages_action_returns_null_for_empty_action(): void
    {
        $this->mockMessageRepo();

        $request = Request::create('/messages.php', 'GET');

        $result = $this->service->handleMessagesActionPublic($request);

        $this->assertNull($result);
    }

    public function test_handle_messages_action_viewmessage_redirects_for_invalid_id(): void
    {
        $repo = $this->mockMessageRepo();
        $user = $this->createUser();
        $this->login($user);

        $repo->shouldReceive('getMessageForUser')->with(0, $user->id)->andReturn(null);

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'viewmessage',
            'id' => 0,
        ]);

        $result = $this->service->handleMessagesActionPublic($request);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/web/messages', $result->getTargetUrl());
    }

    public function test_handle_messages_action_moveordel_redirects_for_non_post(): void
    {
        $this->mockMessageRepo();

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'moveordel',
        ]);

        $result = $this->service->handleMessagesActionPublic($request);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/web/messages', $result->getTargetUrl());
    }

    public function test_handle_messages_action_editmailboxes2_redirects_for_non_post(): void
    {
        $this->mockMessageRepo();

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'editmailboxes2',
        ]);

        $result = $this->service->handleMessagesActionPublic($request);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/web/messages', $result->getTargetUrl());
    }

    public function test_handle_messages_action_deletemessage_redirects_for_non_post(): void
    {
        $this->mockMessageRepo();

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'deletemessage',
        ]);

        $result = $this->service->handleMessagesActionPublic($request);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/web/messages', $result->getTargetUrl());
    }

    public function test_handle_messages_action_viewmessage_returns_null_for_valid_message(): void
    {
        $repo = $this->mockMessageRepo();
        $sender = $this->createUser();
        $receiver = $this->createUser();
        $this->login($receiver);

        $msgId = $this->createMessage($sender->id, $receiver->id);

        $repo->shouldReceive('getMessageForUser')
            ->with($msgId, $receiver->id)
            ->andReturn(Message::query()->find($msgId));

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'viewmessage',
            'id' => $msgId,
        ]);

        $result = $this->service->handleMessagesActionPublic($request);

        $this->assertNull($result);
    }

    public function test_handle_messages_action_unknown_action_returns_null(): void
    {
        $this->mockMessageRepo();

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'unknown_action',
        ]);

        $result = $this->service->handleMessagesActionPublic($request);

        $this->assertNull($result);
    }
}
