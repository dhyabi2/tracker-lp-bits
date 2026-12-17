<?php

declare(strict_types=1);

namespace App\Support\Cache;

use App\Support\RedisGuard;
use Illuminate\Support\Facades\Redis;

class NexusCache
{
    public bool $isEnabled = false;

    public int $bypass = 0;

    public int $readCount = 0;

    public int $writeCount = 0;

    /** @var array<string, array<string, int>> */
    public array $keyHits = [];

    /** @var array<int, string> */
    public array $langFolders = [];

    public ?\Redis $redis = null;

    public static function instance(): ?self
    {
        return app(static::class);
    }

    public function __construct()
    {
        // Skip the connection attempt entirely while the shared breaker is
        // open — a dead Redis costs ~5-10s of DNS/connect stalls otherwise.
        if (! RedisGuard::available()) {
            return;
        }

        $client = RedisGuard::attempt(static fn () => Redis::connection('default')->client());
        if (! $client instanceof \Redis) {
            return;
        }

        $this->isEnabled = (bool) RedisGuard::attempt(static fn () => $client->ping(), false);
        if ($this->isEnabled) {
            $this->redis = $client;
        }
    }

    public function enabled(): bool
    {
        return $this->isEnabled;
    }

    public function setBypass(int $isEnabled): void
    {
        $this->bypass = $isEnabled;
    }

    /** @return array<int, string> */
    public function langFolders(): array
    {
        return $this->langFolders;
    }

    /** @param array<int, string> $langFolders */
    public function setLangFolders(array $langFolders): void
    {
        $this->langFolders = $langFolders;
    }

    public function bypasses(): int
    {
        return $this->bypass;
    }

    // Wrapper for Memcache::set, with the zlib option removed and default duration of 1 hour
    public function put(string $Key, mixed $Value, int $Duration = 3600): void
    {
        if (! $this->enabled() || $this->redis === null) {
            return;
        }
        $Value = $this->serialize($Value);
        $redis = $this->redis;
        RedisGuard::attempt(fn () => $redis->set($Key, $Value, ['EX' => $Duration]));
        $this->writeCount++;
        $this->keyHits['write'][$Key] = ! isset($this->keyHits['write'][$Key]) ? 1 : $this->keyHits['write'][$Key] + 1;
    }

    // Wrapper for Memcache::get. Why? Because wrappers are cool.
    public function get(string $Key): mixed
    {
        if (! $this->enabled()) {
            return false;
        }
        if ($this->bypasses()) {
            $this->forget($Key);

            return false;
        }
        // Xia Zuojie: we disable the following lock feature 'cause we don't need it and it doubles the time to fetch a value from a key

        if ($this->redis === null) {
            return false;
        }
        $redis = $this->redis;
        $Return = RedisGuard::attempt(fn () => $redis->get($Key), false);
        $Return = $Return !== null ? $this->unserialize($Return) : null;
        $this->readCount++;
        $this->keyHits['read'][$Key] = ! isset($this->keyHits['read'][$Key]) ? 1 : $this->keyHits['read'][$Key] + 1;

        return $Return;
    }

    /**
     * Batch wrapper for mget — one Redis round-trip instead of one per key.
     *
     * @param  array<int, string>  $Keys
     * @return array<string, mixed> key => unserialized value (false on miss)
     */
    public function getMany(array $Keys): array
    {
        $result = array_fill_keys($Keys, false);
        if ($Keys === [] || ! $this->enabled()) {
            return $result;
        }
        if ($this->bypasses()) {
            foreach ($Keys as $Key) {
                $this->forget($Key);
            }

            return $result;
        }
        if ($this->redis === null) {
            return $result;
        }
        $redis = $this->redis;
        $keys = array_values($Keys);
        $rows = RedisGuard::attempt(fn () => $redis->mget($keys), false);
        if (! is_array($rows)) {
            $rows = array_fill(0, count($keys), false);
        }
        foreach ($keys as $i => $Key) {
            $result[$Key] = $this->unserialize($rows[$i] ?? false);
            $this->keyHits['read'][$Key] = ! isset($this->keyHits['read'][$Key]) ? 1 : $this->keyHits['read'][$Key] + 1;
        }
        $this->readCount += count($keys);

        return $result;
    }

    // Wrapper for Memcache::delete. For a reason, see above.
    public function forget(string $Key, bool $AllLang = false): int
    {
        if (! $this->enabled() || $this->redis === null) {
            return 0;
        }
        $redis = $this->redis;
        // Audit K3: the return value counts every removed key — with
        // AllLang it used to report only the base key while the localized
        // variants were dropped silently, making deletion success
        // indistinguishable from a no-op.
        $deleted = (int) RedisGuard::attempt(fn () => $redis->del($Key), 0);
        if ($AllLang) {
            $langfolder_array = $this->langFolders();
            foreach ($langfolder_array as $lf) {
                $deleted += (int) RedisGuard::attempt(fn () => $redis->del($lf.'_'.$Key), 0);
            }
        }

        return $deleted;
    }

    /**
     * Called by {@see ResetNexus} between requests/jobs. Clears the
     * per-request bypass flag and debug counters; keeps the connection,
     * enabled flag and lang folders (worker-level state).
     */
    public function reset(): void
    {
        $this->bypass = 0;
        $this->readCount = 0;
        $this->writeCount = 0;
        $this->keyHits = [];
    }

    public function readCount(): int
    {
        return $this->readCount;
    }

    public function writeCount(): int
    {
        return $this->writeCount;
    }

    /** @return array<string, int> */
    public function keyHits(string $type = 'read'): array
    {
        return $this->keyHits[$type] ?? [];
    }

    /**
     * Serialize the value.
     *
     * @param  mixed  $value
     * @return mixed
     */
    protected function serialize($value)
    {
        // Audit K2: is_numeric() also matched numeric STRINGS — "007" came
        // back as int 7. Only genuine int/float values ride the raw path;
        // strings always round-trip through serialize() with their type
        // intact. Existing raw numeric keys stay readable because they
        // were genuine numbers when written.
        if ((is_int($value) || is_float($value)) && ! in_array($value, [INF, -INF]) && ! is_nan((float) $value)) {
            return $value;
        }

        return serialize($value);
    }

    /**
     * Unserialize the value.
     *
     * Redis is an internal trusted store (not user input), so unserialize
     * is safe here. The RCE risk from unserialize() requires an attacker
     * to already have write access to Redis, which means the system is
     * already compromised.
     *
     * `allowed_classes: false` is set as defence-in-depth: all cached
     * values are arrays, integers, strings, or HTML — never PHP objects —
     * so blocking object deserialization eliminates the attack surface
     * entirely without breaking any legitimate use case.
     *
     * @param  mixed  $value
     * @return mixed
     */
    protected function unserialize($value)
    {
        if ($value === false || $value === null) {
            return false;
        }

        if (is_numeric($value)) {
            // Preserve the original PHP type: integers stay int, floats stay
            // float.  Redis stores everything as strings, so a cached int(0)
            // comes back as "0" (string) — which breaks int|float type
            // declarations in callers (e.g. Strings::isOrAre).
            return (float) $value == (int) $value && strpos((string) $value, '.') === false
                ? (int) $value
                : (float) $value;
        }

        return unserialize($value, ['allowed_classes' => false]);
    }
}
