<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\BusinessType;
use App\Models\BonusLogs;
use App\Models\User;
use App\Support\Cache;
use App\Support\Decimal;
use App\Support\Json;
use App\Support\Logger;
use App\Support\QueryLog;
use Illuminate\Support\Facades\DB;

/**
 * Core bonus consumption mutation: lock-for-update balance decrement,
 * bonus log write and user cache invalidation.
 *
 * Extracted from BonusRepository to keep both classes under the
 * 400-line ratchet.
 */
class BonusConsumptionRepository extends BaseRepository
{
    /**
     * @param  User|int  $user
     * @param  array<string, mixed>  $userUpdates
     * @return void
     */
    public function consumeUserBonus($user, float $requireBonus, int $logBusinessType, string $logComment = '', array $userUpdates = [])
    {
        $logBusinessTypeEnum = BusinessType::fromIntSafe($logBusinessType);
        if ($logBusinessTypeEnum === null) {
            throw new \InvalidArgumentException("Invalid logBusinessType: $logBusinessType");
        }
        if (isset($userUpdates['seedbonus']) || isset($userUpdates['bonuscomment']) || isset($userUpdates['modcomment'])) {
            throw new \InvalidArgumentException('Not support update seedbonus or bonuscomment or modcomment');
        }
        // Audit2-review: the seedbonus ledger column is decimal(20,1) —
        // a price with sub-tenth precision can never be charged exactly:
        // the UPDATE rounds back, the optimistic-concurrency check fails
        // and the purchase dies in a cryptic rollback. Reject such amounts
        // explicitly instead; prices must be configured in tenths.
        if ($requireBonus > 0 && abs(round($requireBonus, 1) - $requireBonus) > 1e-9) {
            throw new \InvalidArgumentException("Bonus amount $requireBonus exceeds the ledger precision of one decimal place — configure prices in tenths.");
        }
        if ($requireBonus <= 0) {
            if ($userUpdates === []) {
                return;
            }
            $freeUser = $this->getUser($user);
            if ($freeUser === null) {
                throw new \InvalidArgumentException('User not found');
            }
            DB::table('users')->where('id', (int) $freeUser->id)->update($userUpdates);
            Cache::clearUser((int) $freeUser->id, (string) $freeUser->passkey);

            return;
        }
        $user = $this->getUser($user);
        if ($user === null) {
            throw new \InvalidArgumentException('User not found');
        }
        $userId = (int) $user->id;
        $passkey = (string) $user->passkey;
        DB::transaction(function () use ($userId, $passkey, $requireBonus, $logBusinessType, $logBusinessTypeEnum, $logComment, $userUpdates) {
            // Lock the user row for update to prevent concurrent bonus consumption
            $lockedUser = DB::table('users')
                ->where('id', $userId)
                ->lockForUpdate()
                ->first();

            if ($lockedUser === null) {
                throw new \InvalidArgumentException('User not found');
            }

            $oldUserBonus = (float) ($lockedUser->seedbonus ?? 0);
            if ($oldUserBonus < $requireBonus) {
                Logger::writeWithContext((string) "user: {$userId}, bonus: {$oldUserBonus} < requireBonus: {$requireBonus}", (string) 'error', (bool) false);
                throw new \LogicException('User bonus not enough.');
            }

            // Audit2-2/ADR 0036: the single decimal entry point — scale-aware
            // by construction; a bare bcsub truncated to integer with the
            // default bcmath.scale=0, so fractional purchases undercharged.
            $newUserBonus = Decimal::sub(Decimal::of($oldUserBonus), Decimal::of($requireBonus));
            $log = "user: {$userId}, requireBonus: $requireBonus, oldUserBonus: $oldUserBonus, newUserBonus: $newUserBonus, logBusinessType: $logBusinessType, logComment: $logComment";
            Logger::writeWithContext((string) $log, (string) 'info', (bool) false);
            $userUpdates['seedbonus'] = $newUserBonus;
            $affectedRows = DB::table('users')
                ->where('id', $userId)
                ->where('seedbonus', $oldUserBonus)
                ->update($userUpdates);
            if ($affectedRows != 1) {
                Logger::writeWithContext((string) ('update user seedbonus affected rows: '.$affectedRows.' != 1, query: '.QueryLog::last()), (string) 'error', (bool) false);
                throw new \RuntimeException('Update user seedbonus fail.');
            }
            $nowStr = now()->toDateTimeString();
            $bonusLog = [
                'business_type' => $logBusinessType,
                'uid' => $userId,
                'old_total_value' => $oldUserBonus,
                'value' => $requireBonus,
                'new_total_value' => $newUserBonus,
                'comment' => sprintf('[%s] %s', $logBusinessTypeEnum->label(), $logComment),
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];
            BonusLogs::query()->insert($bonusLog);
            Logger::writeWithContext((string) ('bonusLog: '.Json::encode($bonusLog)), (string) 'info', (bool) false);
            Cache::clearUser($userId, $passkey);
        });
    }

    /**
     * Consume bonus and atomically increment the user's charity field.
     *
     * @param  User|int  $user
     */
    public function consumeUserBonusAndIncrementCharity($user, float $requireBonus, int $logBusinessType, string $logComment, float $charityIncrement): void
    {
        $this->consumeUserBonus($user, $requireBonus, $logBusinessType, $logComment, [
            'charity' => DB::raw(DB::getQueryGrammar()->wrap('charity').' + '.(float) $charityIncrement), // @phpstan-ignore argument.type
        ]);
    }

    /**
     * Bulk seedbonus top-up for all enabled users whose ratio is below
     * the charity threshold — the receiver side of the low-ratio gift.
     * No per-user bonus_logs rows (matches the legacy bulk UPDATE);
     * per-user caches expire on their own TTL.
     *
     * @return int number of affected rows
     */
    public function incrementSeedbonusForLowRatioReceivers(float $ratioCharity, float $amount): int
    {
        return User::query()
            ->where('enabled', true)
            ->where('downloaded', '>', 10737418240)
            ->whereRaw('? > uploaded/downloaded', [$ratioCharity])
            ->increment('seedbonus', $amount);
    }

    /**
     * Increment seedbonus for a fixed set of receiver ids. Audit B2: the
     * charity debit and the distribution must agree on the receiver set —
     * re-evaluating the ratio predicate inside the distribution UPDATE lets
     * the set drift between the count and the write.
     *
     * @param  list<int>  $ids
     * @return int number of affected rows
     */
    public function incrementSeedbonusForUsers(array $ids, float $amount): int
    {
        if ($ids === [] || $amount == 0.0) {
            return 0;
        }

        return User::query()
            ->whereIn('id', $ids)
            ->increment('seedbonus', $amount);
    }
}
