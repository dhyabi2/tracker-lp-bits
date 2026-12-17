<?php

declare(strict_types=1);

namespace Tests\Integration\Repositories;

use App\Exceptions\NexusException;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\BookmarkRepository;
use App\Support\Cache\NexusCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Unit tests for BookmarkRepository.
 *
 * Covers add() and remove() public methods: torrent-not-found rejection,
 * already-bookmarked rejection, successful add, not-bookmarked rejection
 * on remove, and successful remove.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class BookmarkRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    private BookmarkRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('bookmarks')->delete();
        DB::table('torrents')->delete();
        DB::table('users')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');

        $this->repository = new BookmarkRepository;
    }

    private function createTorrent(int $ownerId): Torrent
    {
        $id = (int) DB::table('torrents')->insertGetId([
            'name' => 'Test Torrent',
            'filename' => 'test.torrent',
            'save_as' => 'test',
            'category' => 1,
            'size' => 1024,
            'type' => 0,
            'numfiles' => 1,
            'owner' => $ownerId,
            'info_hash' => random_bytes(20),
            'visible' => 1,
            'banned' => 0,
            'added' => now()->toDateTimeString(),
        ]);

        return Torrent::query()->findOrFail($id);
    }

    public function test_add_invalidates_cached_bookmark_array(): void
    {
        // Audit K4 regression: with the bookmark id list warmed, an API add
        // must drop the key — otherwise isBookmarked stays false for the
        // key's 132 800 s TTL.
        /** @var User $user */
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create(['owner' => $user->getKey()]);
        $key = 'user_'.$user->getKey().'_bookmark_array';
        NexusCache::instance()?->put($key, [], 60);

        $this->repository->add($user, $torrent->getKey());

        $this->assertNull($this->nexusCacheGet($key));
    }

    public function test_remove_invalidates_cached_bookmark_array(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create(['owner' => $user->getKey()]);
        $this->repository->add($user, $torrent->getKey());
        $key = 'user_'.$user->getKey().'_bookmark_array';
        NexusCache::instance()?->put($key, [$torrent->getKey()], 60);

        $this->repository->remove($user, $torrent->getKey());

        $this->assertNull($this->nexusCacheGet($key));
    }

    private function nexusCacheGet(string $key): mixed
    {
        $cache = NexusCache::instance();
        if ($cache === null) {
            $this->markTestSkipped('NexusCache unavailable');
        }
        $value = $cache->get($key);

        return $value === false ? null : $value;
    }

    public function test_add_throws_when_torrent_does_not_exist(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $this->expectException(NexusException::class);

        $this->repository->add($user, 99999);
    }

    public function test_add_throws_when_already_bookmarked(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $torrent = $this->createTorrent($user->id);

        $this->repository->add($user, $torrent->id);

        $this->expectException(NexusException::class);

        $this->repository->add($user, $torrent->id);
    }

    public function test_add_succeeds_and_creates_bookmark(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $torrent = $this->createTorrent($user->id);

        $result = $this->repository->add($user, $torrent->id);

        $this->assertSame($torrent->id, (int) $result->torrentid);
        $this->assertSame($user->id, (int) $result->userid);
        $this->assertSame(1, DB::table('bookmarks')->where('userid', $user->id)->count());
    }

    public function test_add_casts_string_torrent_id_to_int(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $torrent = $this->createTorrent($user->id);

        $result = $this->repository->add($user, (string) $torrent->id);

        $this->assertSame($torrent->id, (int) $result->torrentid);
    }

    public function test_remove_throws_when_not_bookmarked(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $torrent = $this->createTorrent($user->id);

        $this->expectException(NexusException::class);

        $this->repository->remove($user, $torrent->id);
    }

    public function test_remove_succeeds_and_deletes_bookmark(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $torrent = $this->createTorrent($user->id);

        $this->repository->add($user, $torrent->id);
        $this->assertSame(1, DB::table('bookmarks')->where('userid', $user->id)->count());

        $result = $this->repository->remove($user, $torrent->id);

        $this->assertTrue($result);
        $this->assertSame(0, DB::table('bookmarks')->where('userid', $user->id)->count());
    }

    public function test_insert_for_user_rejects_concurrent_duplicate(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $torrent = $this->createTorrent($user->id);

        $this->assertTrue($this->repository->insertForUser($user->id, $torrent->id));
        $this->assertFalse($this->repository->insertForUser($user->id, $torrent->id));

        $this->assertSame(1, DB::table('bookmarks')->where('userid', $user->id)->where('torrentid', $torrent->id)->count());
    }
}
