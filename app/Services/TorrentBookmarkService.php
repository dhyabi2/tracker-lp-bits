<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\BonusLedgerServiceInterface;
use App\Contracts\Repositories\TorrentRepositoryInterface;
use App\Enums\BusinessType;
use App\Repositories\BookmarkRepository;
use App\Repositories\TorrentDetailRepository;
use App\Support\Cache\NexusCache;
use App\Support\Config\SiteConfig;
use Illuminate\Support\Facades\DB;

/**
 * Handles torrent bookmark toggle and the legacy "thanks" page action.
 *
 * Bookmark toggle is a simple add/remove with cache invalidation.
 * The legacy thanks page adds a thanks record and grants bonus points
 * to both the thanker and the torrent owner.
 */
final class TorrentBookmarkService
{
    public function __construct(
        private readonly BookmarkRepository $bookmarkRepository,
        private readonly TorrentRepositoryInterface $torrentRepository,
        private readonly TorrentDetailRepository $torrentDetailRepository,
        private readonly BonusLedgerServiceInterface $ledger,
        private readonly ?NexusCache $cache = null,
    ) {}

    /**
     * Toggle a bookmark for a user on a torrent.
     *
     * @return string 'added', 'deleted', or 'failed' if torrent doesn't exist.
     */
    public function toggleBookmark(int $userId, int $torrentId): string
    {
        // Verify the torrent exists before adding a bookmark — prevents
        // orphaned bookmark records for non-existent torrents.
        if (! $this->torrentRepository->existsById($torrentId)) {
            return 'failed';
        }

        // Audit R5: the read-then-write toggle is serialized on the user
        // row — two concurrent toggles of the same pair used to both see
        // "absent" and merge into one insert instead of cancelling out.
        $status = DB::transaction(function () use ($userId, $torrentId) {
            DB::table('users')->where('id', $userId)->lockForUpdate()->value('id');
            $bookmark = $this->bookmarkRepository->findByUserAndTorrent($userId, $torrentId);

            if ($bookmark) {
                $this->bookmarkRepository->deleteById((int) $bookmark->id, $userId);

                return 'deleted';
            }
            $this->bookmarkRepository->insertForUser($userId, $torrentId);

            return 'added';
        });

        if ($this->cache !== null) {
            $this->cache->forget('user_'.$userId.'_bookmark_array');
        }

        return $status;
    }

    /**
     * Record a thanks on a torrent and grant bonus points.
     *
     * @param  array<string, mixed>|null  $currentUser
     * @return array{torrentid: int, owner: int}
     *
     * @throws \RuntimeException If the torrent does not exist or the user already thanked.
     */
    public function thankTorrent(?array $currentUser, int $torrentId): array
    {
        $userId = (int) ($currentUser['id'] ?? 0);

        $torrentOwner = (int) $this->torrentRepository->getOwnerId($torrentId);
        if ($torrentOwner === 0) {
            throw new \RuntimeException('Invalid torrent id!');
        }

        if ($this->torrentDetailRepository->hasThanksRecord($torrentId, $userId)) {
            throw new \RuntimeException('You already said thanks!');
        }

        // Audit R2: record + both awards commit together — a failure
        // between the two awards used to strand the second one because
        // the retry hit the duplicate-thanks guard. Same rule as the
        // API path (ThankService): award() everywhere, one transaction.
        DB::transaction(function () use ($torrentId, $userId, $torrentOwner) {
            if (! $this->torrentDetailRepository->insertThanks($torrentId, $userId)) {
                throw new \RuntimeException('You already said thanks!');
            }

            $bonusConfig = SiteConfig::current()->bonus;
            $this->ledger->award($userId, (float) $bonusConfig->sayThanks(), BusinessType::SAY_THANKS, 'Say thanks');
            $this->ledger->award($torrentOwner, (float) $bonusConfig->receiveThanks(), BusinessType::RECEIVE_THANKS, 'Receive thanks');
        });

        return ['torrentid' => $torrentId, 'owner' => $torrentOwner];
    }
}
