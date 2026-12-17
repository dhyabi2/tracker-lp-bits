<?php

declare(strict_types=1);

namespace App\DTOs\Message;

use Illuminate\Http\Request;

/**
 * Immutable DTO for a paginated mailbox query.
 */
final readonly class MessageListDto
{
    public function __construct(
        public int $userId,
        public int $mailbox,
        public ?bool $unread,
        public string $keyword,
        public string $place,
        public int $perPage,
        public int $page,
    ) {}

    public static function fromRequest(Request $request, int $userId): self
    {
        // Mailbox contract: default is the inbox (1), matching the web UI;
        // -1 selects the outbox. A bare 0 meant "unset" in legacy callers —
        // clamp it to the inbox rather than listing receiver-deleted rows
        // (location 0), and never clamp -1 up into the receiver branch.
        $mailbox = (int) $request->input('mailbox', 1);
        if ($mailbox === 0) {
            $mailbox = 1;
        }
        $rawUnread = $request->input('unread');
        $unread = match (true) {
            $rawUnread === true || $rawUnread === 'yes' || $rawUnread === '1' => true,
            $rawUnread === false || $rawUnread === 'no' || $rawUnread === '0' => false,
            default => null,
        };

        $keyword = (string) $request->input('keyword', '');
        $place = (string) $request->input('place', '');
        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $page = max(1, (int) $request->input('page', 1));

        return new self($userId, $mailbox, $unread, $keyword, $place, $perPage, $page);
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }
}
