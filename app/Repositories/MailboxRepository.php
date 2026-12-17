<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Mailbox repository: management of user PM mailboxes (pmboxes).
 */
class MailboxRepository extends BaseRepository
{
    /**
     * @return Collection<int, \stdClass>
     */
    public function getUserMailboxes(int $userId): Collection
    {
        return DB::table('pmboxes')
            ->where('userid', $userId)
            ->orderBy('boxnumber')
            ->get(['id', 'boxnumber', 'name']);
    }

    public function getMailboxName(int $userId, int $mailbox): ?string
    {
        return DB::table('pmboxes')
            ->where('userid', $userId)
            ->where('boxnumber', $mailbox)
            ->value('name');
    }

    public function getNextMailboxNumber(int $userId): int
    {
        $max = (int) DB::table('pmboxes')->where('userid', $userId)->max('boxnumber');

        return max(1, $max);
    }

    /**
     * @param  array<int|string, mixed>  $names
     */
    public function addMailboxes(int $userId, array $names): void
    {
        DB::transaction(function () use ($userId, $names) {
            // Lock the user row so concurrent additions for the same user
            // serialize — the (userid, boxnumber) pair has no unique index,
            // and a bare max()+insert race hands two folders one number.
            DB::table('users')->where('id', $userId)->lockForUpdate()->value('id');
            $box = $this->getNextMailboxNumber($userId);
            foreach ($names as $name) {
                $name = trim((string) $name);
                if ($name === '') {
                    continue;
                }
                $box++;
                DB::table('pmboxes')->insert(['userid' => $userId, 'name' => $name, 'boxnumber' => $box]);
            }
        });
    }

    public function updateMailbox(int $userId, int $boxId, string $newName): void
    {
        DB::table('pmboxes')->where('id', $boxId)->where('userid', $userId)->update(['name' => $newName]);
    }

    public function deleteMailbox(int $userId, int $boxId, int $boxNumber): void
    {
        DB::transaction(function () use ($userId, $boxId, $boxNumber) {
            DB::table('pmboxes')->where('id', $boxId)->where('userid', $userId)->delete();
            // Receiver-side rows in the deleted box: where the sender kept a
            // copy the row must survive for their outbox — hide it from the
            // receiver (location 0); rows without any other copy are dropped.
            // The sender's own copies are never touched by a receiver-side
            // folder deletion.
            Message::query()->where('saved', true)->where('location', $boxNumber)->where('receiver', $userId)->update(['location' => 0]);
            Message::query()->where('saved', false)->where('location', $boxNumber)->where('receiver', $userId)->delete();
        });
    }
}
