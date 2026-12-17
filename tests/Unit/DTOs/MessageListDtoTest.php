<?php

declare(strict_types=1);

namespace Tests\Unit\DTOs;

use App\DTOs\Message\MessageListDto;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * M4 regression: the mailbox query contract — default is the inbox (1),
 * -1 selects the outbox and must survive fromRequest(); a bare 0 is legacy
 * "unset" and clamps to the inbox instead of listing receiver-deleted rows.
 */
#[TestCategory(TestCategory::PURE_UNIT)]
final class MessageListDtoTest extends TestCase
{
    public function test_default_mailbox_is_inbox(): void
    {
        $dto = MessageListDto::fromRequest(Request::create('/api/messages', 'GET'), 10);

        $this->assertSame(1, $dto->mailbox);
    }

    public function test_sentbox_minus_one_is_preserved(): void
    {
        $dto = MessageListDto::fromRequest(Request::create('/api/messages?mailbox=-1', 'GET'), 10);

        $this->assertSame(-1, $dto->mailbox);
    }

    public function test_bare_zero_clamps_to_inbox(): void
    {
        $dto = MessageListDto::fromRequest(Request::create('/api/messages?mailbox=0', 'GET'), 10);

        $this->assertSame(1, $dto->mailbox);
    }

    public function test_custom_box_number_is_preserved(): void
    {
        $dto = MessageListDto::fromRequest(Request::create('/api/messages?mailbox=4', 'GET'), 10);

        $this->assertSame(4, $dto->mailbox);
    }
}
