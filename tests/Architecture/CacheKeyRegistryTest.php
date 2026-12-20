<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;
use Tests\Support\CacheKeyScanner;

/**
 * ADR 0038: cache-keys.json is the registry of every cache write/invalidation
 * call site in app/. Two guarantees:
 *
 * 1. Sync — the scanner output must match the registry exactly, so no cache
 *    access can be added or moved without regenerating the file:
 *    `php scripts/generate_cache_keys_registry.php` (inside the php container).
 *
 * 2. Coverage — every write family is either invalidated somewhere or carries
 *    an annotation in ttl_only_families explaining why TTL-only is correct.
 *    Family shapes are approximations (dynamic segments normalised to {…}), so
 *    the invalidation match is fuzzy: exact family equality or a shared literal
 *    substring of at least 10 characters.
 */
#[TestCategory(TestCategory::ARCHITECTURE)]
final class CacheKeyRegistryTest extends TestCase
{
    private const MIN_SHARED_SUBSTRING = 10;

    /** @var array{entries: list<array{file: string, line: int, op: string, family: string|null}>, ttl_only_families: array<string, string>} */
    private static array $registry;

    // phpstan: json_decode yields array<mixed>; the shape is enforced by the sync test comparing entries exactly

    public static function setUpBeforeClass(): void
    {
        $path = dirname(__DIR__, 2).'/cache-keys.json';
        self::assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded, 'cache-keys.json must be valid JSON');
        /** @var array{entries: list<array{file: string, line: int, op: string, family: string|null}>, ttl_only_families: array<string, string>} $decoded */
        self::$registry = $decoded;
    }

    public function test_registry_is_in_sync_with_scanner(): void
    {
        $scanner = new CacheKeyScanner;
        $calls = $scanner->scan(dirname(__DIR__, 2).'/app');
        usort($calls, static function (array $a, array $b): int {
            return [$a['file'], $a['line'], $a['op']] <=> [$b['file'], $b['line'], $b['op']];
        });
        $expected = array_map(static fn (array $call): array => [
            'file' => $call['file'],
            'line' => $call['line'],
            'op' => $call['op'],
            'family' => $call['family'],
        ], $calls);

        self::assertSame(
            $expected,
            self::$registry['entries'],
            'cache-keys.json is out of sync — regenerate with: php scripts/generate_cache_keys_registry.php'
        );
    }

    public function test_every_write_family_is_invalidated_or_annotated(): void
    {
        $writeFamilies = [];
        $invalidationFamilies = [];
        foreach (self::$registry['entries'] as $entry) {
            if ($entry['family'] === null) {
                continue;
            }
            if ($entry['op'] === 'write') {
                $writeFamilies[$entry['family']] = true;
            } else {
                $invalidationFamilies[$entry['family']] = true;
            }
        }

        $uncovered = [];
        foreach (array_keys($writeFamilies) as $family) {
            if (isset($invalidationFamilies[$family])) {
                continue;
            }
            if ($this->hasFuzzyInvalidation($family, array_keys($invalidationFamilies))) {
                continue;
            }
            $uncovered[] = $family;
        }

        $annotations = self::$registry['ttl_only_families'] ?? [];
        $missing = [];
        foreach ($uncovered as $family) {
            if (! isset($annotations[$family])) {
                $missing[] = $family;
            }
        }

        self::assertSame(
            [],
            $missing,
            "Write families with no invalidation and no ttl_only_families annotation:\n - ".implode("\n - ", $missing)
        );
    }

    public function test_annotations_are_not_stale(): void
    {
        $writeFamilies = [];
        $invalidationFamilies = [];
        foreach (self::$registry['entries'] as $entry) {
            if ($entry['family'] === null) {
                continue;
            }
            if ($entry['op'] === 'write') {
                $writeFamilies[$entry['family']] = true;
            } else {
                $invalidationFamilies[$entry['family']] = true;
            }
        }

        $stale = [];
        foreach (array_keys(self::$registry['ttl_only_families'] ?? []) as $family) {
            if (! isset($writeFamilies[$family])) {
                $stale[] = $family.' (no longer a write family)';

                continue;
            }
            if (isset($invalidationFamilies[$family])) {
                $stale[] = $family.' (now invalidated exactly — drop the annotation)';
            }
        }

        self::assertSame([], $stale, "Stale ttl_only_families annotations:\n - ".implode("\n - ", $stale));
    }

    /**
     * @param  list<string>  $invalidationFamilies
     */
    private function hasFuzzyInvalidation(string $family, array $invalidationFamilies): bool
    {
        foreach ($invalidationFamilies as $invalidation) {
            if ($this->sharesSignificantSubstring($family, $invalidation)) {
                return true;
            }
        }

        return false;
    }

    private function sharesSignificantSubstring(string $a, string $b): bool
    {
        // file-local opaque tokens carry their filename for uniqueness, but the
        // filename must not participate in family matching — two controllers
        // both using $cacheKey are not the same key because both strings
        // contain "Controller.php:$cacheKey"
        $a = $this->stripTokenNamespace($a);
        $b = $this->stripTokenNamespace($b);
        // full containment is a match regardless of prefixes: a plain-literal
        // write family inside a loop-invalidation list shape
        if ($a !== '' && $b !== '' && (str_contains($b, $a) || str_contains($a, $b))) {
            return true;
        }
        // a shared prefix alone is not coverage: meilisearch:prev_index and
        // meilisearch:rebuild_lock are different families that happen to share
        // the meilisearch: namespace
        $prefixLen = 0;
        $maxPrefix = min(strlen($a), strlen($b));
        while ($prefixLen < $maxPrefix && $a[$prefixLen] === $b[$prefixLen]) {
            $prefixLen++;
        }
        $a = substr($a, $prefixLen);
        $b = substr($b, $prefixLen);

        // longest-common-substring over the normalised family shapes
        $best = 0;
        $lenA = strlen($a);
        $lenB = strlen($b);
        if ($lenA === 0 || $lenB === 0 || $lenA > 512 || $lenB > 512) {
            return false;
        }
        $prev = array_fill(0, $lenB + 1, 0);
        for ($i = 1; $i <= $lenA; $i++) {
            $curr = array_fill(0, $lenB + 1, 0);
            for ($j = 1; $j <= $lenB; $j++) {
                if ($a[$i - 1] === $b[$j - 1]) {
                    $curr[$j] = $prev[$j - 1] + 1;
                    $best = max($best, $curr[$j]);
                }
            }
            $prev = $curr;
        }

        return $best >= self::MIN_SHARED_SUBSTRING;
    }

    private function stripTokenNamespace(string $family): string
    {
        if (preg_match('/^(?:var|prop|list):[^:]+\.php:(.*)$/', $family, $m)) {
            return $m[1];
        }

        return $family;
    }
}
