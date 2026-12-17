<?php

declare(strict_types=1);

namespace Tests\Integration\Models;

use App\Models\Peer;
use App\Models\Poll;
use App\Models\User;
use App\Models\UserActivity;
use App\Repositories\PostRepository;
use App\Repositories\UserRepository;
use App\Support\UserPartitionSync;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Regression coverage for the model/type findings of the logic audit:
 * U3 (last_catchup int), D1 (getByIds contract), D2 (fillable round-trip),
 * R4 (partition upsert keeps disjoint fields), P3 (sparse poll indexes).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ModelAuditRegressionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_last_catchup_casts_to_integer_not_datetime(): void
    {
        // Audit U3: the column is an unsigned int post id — the datetime:U
        // cast used to hand callers a Carbon instance for id 123.
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->getKey())->update(['last_catchup' => 123]);

        $fresh = User::query()->whereKey($user->getKey())->first();
        $this->assertSame(123, $fresh?->last_catchup);

        $activity = UserActivity::query()->whereKey($user->getKey())->first();
        if ($activity !== null) {
            DB::table('user_activity')->where('user_id', $user->getKey())->update(['last_catchup' => 123]);
            $freshActivity = UserActivity::query()->whereKey($user->getKey())->first();
            $this->assertSame(123, $freshActivity?->last_catchup);
        }
    }

    public function test_get_by_ids_empty_projection_behaves_like_default(): void
    {
        // Audit D1: an explicit [] must not produce a broken SQL projection.
        $user = User::factory()->create();
        $repo = app(UserRepository::class);

        $byDefault = $repo->getByIds([(int) $user->getKey()]);
        $byEmpty = $repo->getByIds([(int) $user->getKey()], []);

        $this->assertTrue($byDefault->has((int) $user->getKey()));
        $this->assertTrue($byEmpty->has((int) $user->getKey()));
    }

    public function test_get_by_ids_partial_projection_still_keys_by_id(): void
    {
        $user = User::factory()->create();
        $repo = app(UserRepository::class);

        $result = $repo->getByIds([(int) $user->getKey()], ['username']);

        $this->assertTrue($result->has((int) $user->getKey()));
    }

    public function test_peer_fill_round_trips_upload_offset(): void
    {
        // Audit D2: the fillable typo `uploadedoffset` dropped the value.
        $peer = new Peer;
        $peer->fill(['uploadoffset' => 7]);

        $this->assertSame(7, $peer->getAttribute('uploadoffset'));
    }

    public function test_partition_sync_keeps_disjoint_first_writes(): void
    {
        // Audit R4: two first writes of disjoint field sets must both
        // survive — the native upsert replaces the racy updateOrInsert.
        $user = User::factory()->create();
        DB::table('user_activity')->where('user_id', $user->getKey())->delete();

        UserPartitionSync::sync((int) $user->getKey(), ['last_post' => '2026-12-17 10:00:00']);
        UserPartitionSync::sync((int) $user->getKey(), ['last_catchup' => 55]);

        $row = DB::table('user_activity')->where('user_id', $user->getKey())->first();
        $this->assertNotNull($row);
        $this->assertSame(55, (int) $row->last_catchup);
        $this->assertSame('2026-12-17 10:00:00', (string) $row->last_post);
    }

    public function test_poll_options_indexed_preserves_sparse_column_indexes(): void
    {
        // Audit P3: option0/1/3 filled — the compressed list position of
        // option3 is 2, but a vote must reference column index 3.
        $poll = new Poll;
        $poll->setRawAttributes([
            'option0' => 'A',
            'option1' => 'B',
            'option3' => 'C',
        ]);

        $indexed = $poll->options_with_index;
        $this->assertCount(3, $indexed);
        $this->assertSame(['index' => 0, 'text' => 'A'], $indexed[0]);
        $this->assertSame(['index' => 3, 'text' => 'C'], $indexed[2]);
    }

    public function test_poll_option_zero_text_is_present(): void
    {
        // Audit P2: the option text "0" is non-empty by the strict criterion.
        $poll = new Poll;
        $poll->setRawAttributes(['option0' => '0']);

        $this->assertSame(['0'], $poll->options);
    }

    public function test_update_last_catchup_mirrors_into_user_activity(): void
    {
        // Audit U1 regression: builder writes fire no model events — the
        // repository must mirror explicitly.
        $user = User::factory()->create();
        DB::table('user_activity')->where('user_id', $user->getKey())->delete();

        app(PostRepository::class)->updateLastCatchup((int) $user->getKey(), 456);

        $this->assertSame(456, (int) DB::table('users')->where('id', $user->getKey())->value('last_catchup'));
        $this->assertSame(456, (int) DB::table('user_activity')->where('user_id', $user->getKey())->value('last_catchup'));
    }
}
