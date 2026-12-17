<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\DTOs\Auth\ActorContext;
use App\Enums\BusinessType;
use App\Models\User;
use App\Services\Bonus\GiftExchangeService;
use App\Services\Bonus\TrafficExchangeService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * The bonus exchange services (traffic/gift/charity) had zero coverage —
 * infection generated no mutants at all. These flows move real economy:
 * points for bytes, gifts with tax, charity distribution.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class BonusExchangeServicesTest extends TestCase
{
    use DatabaseTransactions;

    private function actor(User $user): ActorContext
    {
        return ActorContext::fromAuth($user->fresh());
    }

    private function bonusOf(int $userId): float
    {
        return (float) DB::table('users')->where('id', $userId)->value('seedbonus');
    }

    public function test_exchange_upload_debits_points_and_credits_bytes(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['seedbonus' => 1000.0, 'uploaded' => 500, 'downloaded' => 500]);
        $service = app(TrafficExchangeService::class);

        $service->exchangeUpload($this->actor($user), ['menge' => 1024], 200.0, '/', 0.0, 0);

        $this->assertSame(800.0, $this->bonusOf($user->id));
        $this->assertSame(500 + 1024, (int) DB::table('users')->where('id', $user->id)->value('uploaded'));
        $log = DB::table('bonus_logs')->where('uid', $user->id)->where('business_type', BusinessType::EXCHANGE_UPLOAD->value)->first();
        $this->assertNotNull($log);
        $this->assertSame(200.0, (float) $log->value);
    }

    public function test_exchange_download_debits_points_and_credits_bytes(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['seedbonus' => 1000.0, 'uploaded' => 500, 'downloaded' => 500]);
        $service = app(TrafficExchangeService::class);

        $service->exchangeDownload($this->actor($user), ['menge' => 2048], 300.0, '/');

        $this->assertSame(700.0, $this->bonusOf($user->id));
        $this->assertSame(500 + 2048, (int) DB::table('users')->where('id', $user->id)->value('downloaded'));
    }

    public function test_exchange_upload_aborts_cheat_ratio(): void
    {
        // uploaded above the volume floor and ratio above the limit:
        // buying even more upload is ratio cheating — must abort, not debit.
        /** @var User $user */
        $user = User::factory()->create([
            'seedbonus' => 1000.0,
            'uploaded' => 20 * 1073741824,
            'downloaded' => 1073741824,
        ]);
        $service = app(TrafficExchangeService::class);

        try {
            $service->exchangeUpload($this->actor($user), ['menge' => 1024], 200.0, '/', 5.0, 10);
            $this->fail('Expected abort for cheat ratio');
        } catch (HttpResponseException) {
            $this->assertSame(1000.0, $this->bonusOf($user->id));
            $this->assertSame(20 * 1073741824, (int) DB::table('users')->where('id', $user->id)->value('uploaded'));
        }
    }

    public function test_exchange_upload_zero_downloaded_is_always_cheat(): void
    {
        // downloaded = 0 with upload over the floor → PHP_INT_MAX ratio:
        // losing the ternary would let zero-download cheaters through.
        /** @var User $user */
        $user = User::factory()->create([
            'seedbonus' => 1000.0,
            'uploaded' => 20 * 1073741824,
            'downloaded' => 0,
        ]);
        $service = app(TrafficExchangeService::class);

        try {
            $service->exchangeUpload($this->actor($user), ['menge' => 1024], 200.0, '/', 5.0, 10);
            $this->fail('Expected abort for zero-download cheat');
        } catch (HttpResponseException) {
            $this->assertSame(1000.0, $this->bonusOf($user->id));
        }
    }

    public function test_gift_tax_math_exact(): void
    {
        // points=1000, tax 10% + 5 flat → sender -1000, receiver +895.
        // Mutations in the percentage/flat subtraction steal or mint money.
        /** @var User $sender */
        $sender = User::factory()->create(['seedbonus' => 5000.0]);
        /** @var User $receiver */
        $receiver = User::factory()->create(['seedbonus' => 0.0]);
        $service = app(GiftExchangeService::class);
        $request = Request::create('/', 'POST', [
            'bonusgift' => '1000',
            'username' => $receiver->username,
            'message' => '',
        ]);

        $service->sendGift($request, $this->actor($sender), ['points' => 100], 1000.0, '/', 10.0, 5.0);

        $this->assertSame(4000.0, $this->bonusOf($sender->id));
        $this->assertSame(895.0, $this->bonusOf($receiver->id));
        $this->assertSame(1, DB::table('messages')->where('receiver', $receiver->id)->count());
    }

    public function test_gift_to_self_aborts_before_money_moves(): void
    {
        /** @var User $sender */
        $sender = User::factory()->create(['seedbonus' => 5000.0]);
        $service = app(GiftExchangeService::class);
        $request = Request::create('/', 'POST', [
            'bonusgift' => '1000',
            'username' => $sender->username,
            'message' => '',
        ]);

        try {
            $service->sendGift($request, $this->actor($sender), ['points' => 100], 1000.0, '/', 10.0, 5.0);
            $this->fail('Expected abort for self-gift');
        } catch (HttpResponseException) {
            $this->assertSame(5000.0, $this->bonusOf($sender->id));
        }
    }

    public function test_gift_tax_eating_everything_aborts(): void
    {
        // aftertaxpoint <= 0 must abort — a sign flip in the tax math
        // would let zero-value gifts debit the sender for nothing.
        /** @var User $sender */
        $sender = User::factory()->create(['seedbonus' => 5000.0]);
        /** @var User $receiver */
        $receiver = User::factory()->create(['seedbonus' => 0.0]);
        $service = app(GiftExchangeService::class);
        $request = Request::create('/', 'POST', [
            'bonusgift' => '100',
            'username' => $receiver->username,
            'message' => '',
        ]);

        try {
            $service->sendGift($request, $this->actor($sender), ['points' => 100], 100.0, '/', 100.0, 0.0);
            $this->fail('Expected abort when tax eats the gift');
        } catch (HttpResponseException) {
            $this->assertSame(5000.0, $this->bonusOf($sender->id));
            $this->assertSame(0.0, $this->bonusOf($receiver->id));
        }
    }

    public function test_charity_boundary_amounts_abort(): void
    {
        /** @var User $sender */
        $sender = User::factory()->create(['seedbonus' => 100000.0]);
        $service = app(GiftExchangeService::class);

        // 999 is below the 1000 floor — boundary mutants on the range
        // check decide who can dust-spam the charity pool.
        $request = Request::create('/', 'POST', ['bonuscharity' => '999', 'ratiocharity' => '0.5']);
        try {
            $service->sendCharity($request, $this->actor($sender), 999.0, '/');
            $this->fail('Expected abort for 999');
        } catch (HttpResponseException) {
            $this->assertSame(100000.0, $this->bonusOf($sender->id));
        }
    }

    public function test_charity_distributes_exact_shares(): void
    {
        /** @var User $sender */
        $sender = User::factory()->create(['seedbonus' => 100000.0, 'downloaded' => 0]);
        // Receivers: enabled, downloaded over 10 GiB, ratio below 0.5.
        $receiverIds = [];
        foreach ([1, 2] as $i) {
            /** @var User $receiver */
            $receiver = User::factory()->create([
                'seedbonus' => 0.0,
                'uploaded' => 2000000000,
                'downloaded' => 11811160064,
                'enabled' => 1,
            ]);
            $receiverIds[] = (int) $receiver->id;
        }
        // A high-ratio user with the same volume must NOT receive.
        /** @var User $richRatio */
        $richRatio = User::factory()->create([
            'seedbonus' => 0.0,
            'uploaded' => 11811160064,
            'downloaded' => 11811160064,
            'enabled' => 1,
        ]);
        $service = app(GiftExchangeService::class);
        $request = Request::create('/', 'POST', ['bonuscharity' => '1000', 'ratiocharity' => '0.5']);

        $service->sendCharity($request, $this->actor($sender), 1000.0, '/');

        // 1000 split across exactly the 2 eligible receivers: 500 each —
        // the division in points/count is the mutation target.
        $this->assertSame(99000.0, $this->bonusOf($sender->id));
        $this->assertSame(1000.0, (float) DB::table('users')->where('id', $sender->id)->value('charity'));
        foreach ($receiverIds as $rid) {
            $this->assertSame(500.0, $this->bonusOf($rid));
        }
        $this->assertSame(0.0, $this->bonusOf($richRatio->id));
    }

    public function test_charity_credit_sum_equals_debit_for_indivisible_shares(): void
    {
        // Audit B1 regression: 1000 points over 3 receivers — shares of
        // 333.3/333.3/333.4 in whole tenths, sum exactly the debit; the
        // lowest id deterministically collects the remainder tenth.
        /** @var User $sender */
        $sender = User::factory()->create(['seedbonus' => 100000.0, 'downloaded' => 0]);
        $receiverIds = [];
        foreach ([1, 2, 3] as $i) {
            /** @var User $receiver */
            $receiver = User::factory()->create([
                'seedbonus' => 0.0,
                'uploaded' => 2000000000,
                'downloaded' => 11811160064,
                'enabled' => 1,
            ]);
            $receiverIds[] = (int) $receiver->getKey();
        }
        sort($receiverIds);
        $service = app(GiftExchangeService::class);
        $request = Request::create('/', 'POST', ['bonuscharity' => '1000', 'ratiocharity' => '0.5']);

        $service->sendCharity($request, $this->actor($sender), 1000.0, '/');

        $this->assertSame(333.4, $this->bonusOf($receiverIds[0]));
        $this->assertSame(333.3, $this->bonusOf($receiverIds[1]));
        $this->assertSame(333.3, $this->bonusOf($receiverIds[2]));
        $sum = array_sum(array_map(fn (int $rid) => $this->bonusOf($rid), $receiverIds));
        $this->assertEqualsWithDelta(1000.0, $sum, 0.0001);
    }
}
