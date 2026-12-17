<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\BonusLedgerServiceInterface;
use App\Enums\BusinessType;
use App\Models\Thank;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\TorrentDetailRepository;
use App\Repositories\UserAccountRepository;
use App\Support\Cache\NexusCache;
use App\Support\Config\SiteConfig;
use Illuminate\Support\Facades\DB;

/**
 * Handles the "thank" action on a torrent: recording the thank and
 * granting bonus points to both the thanker and the torrent owner.
 */
final class ThankService
{
    public function __construct(
        private readonly UserAccountRepository $userAccountRepository,
        private readonly BonusLedgerServiceInterface $bonusLedger,
    ) {}

    /**
     * Record a thank and grant bonus points inside a transaction.
     *
     * @throws \LogicException If the user already thanked or thanks themselves.
     * @throws \RuntimeException If the bonus increment fails (concurrent update).
     */
    public function thankTorrent(User $user, Torrent $torrent): Thank
    {
        $torrentOwner = $this->userAccountRepository->findOrFailById((int) $torrent->owner);
        if ($user->id == $torrentOwner->id) {
            throw new \LogicException("you can't thank to yourself");
        }
        $torrentOwner->checkIsNormal();
        // Pre-check for existing thank to provide a clean error message.
        // The unique constraint on (torrentid, userid) provides the
        // definitive race-condition protection at the database level.
        if ($user->thank_torrent_logs()->where('torrentid', $torrent->id)->exists()) {
            throw new \LogicException('you already thank this torrent');
        }

        return DB::transaction(function () use ($user, $torrentOwner, $torrent) {
            $thank = $user->thank_torrent_logs()->create(['torrentid' => $torrent->id]);
            NexusCache::instance()?->forget(TorrentDetailRepository::THANKS_CACHE_KEY_PREFIX.(int) $torrent->id);

            // Audit R2: award(), not credit() — same tolerant accrual
            // rule as the web thanks path (tweak gate honored, disabled
            // bonuses no-op instead of throwing).
            $this->bonusLedger->award(
                (int) $user->id,
                (float) SiteConfig::current()->bonus->sayThanks(),
                BusinessType::SAY_THANKS,
                "torrent #{$torrent->id}"
            );
            $this->bonusLedger->award(
                (int) $torrentOwner->id,
                (float) SiteConfig::current()->bonus->receiveThanks(),
                BusinessType::RECEIVE_THANKS,
                "torrent #{$torrent->id}"
            );

            return $thank;
        });
    }
}
