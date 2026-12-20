<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * ADR 0044: escaping is the output layer's responsibility alone.
 *
 * The audit-3 wave removed read/model-layer `htmlspecialchars()` calls that
 * pre-escaped values later escaped again by Blade `{{ }}` (the avatar
 * triple-escape pipeline being the canonical bug). What remains is a mix of
 * legitimate output-layer uses (BBCode, Format, Tag — results become trusted
 * HTML) and not-yet-audited legacy. This ratchet freezes the per-namespace
 * counts: new `htmlspecialchars()` anywhere fails CI, reductions are
 * permanent. Baselines may only be lowered (ADR 0005).
 */
#[TestCategory(TestCategory::ARCHITECTURE)]
final class OutputEscapingRatchetTest extends TestCase
{
    /**
     * Per-namespace baselines for lines containing htmlspecialchars(.
     *
     * @var array<string, int>
     */
    private const BASELINES = [
        'Http/Controllers' => 28,
        'Services' => 21,
        'ViewModels' => 4,
        'Support' => 20,
        'Repositories' => 2,
        'Other' => 3,
    ];

    /**
     * @return array<string, int>
     */
    private function countByNamespace(): array
    {
        $counts = array_fill_keys(array_keys(self::BASELINES), 0);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app', \FilesystemIterator::SKIP_DOTS)
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen(dirname(__DIR__, 2).'/app/'));
            $hits = substr_count((string) file_get_contents($file->getPathname()), 'htmlspecialchars(');
            if ($hits === 0) {
                continue;
            }
            $matched = false;
            foreach (array_keys(self::BASELINES) as $namespace) {
                if ($namespace !== 'Other' && str_starts_with($relative, $namespace.'/')) {
                    $counts[$namespace] += $hits;
                    $matched = true;

                    break;
                }
            }
            if (! $matched) {
                $counts['Other'] += $hits;
            }
        }

        return $counts;
    }

    public function test_htmlspecialchars_calls_do_not_exceed_baselines(): void
    {
        $counts = $this->countByNamespace();
        $violations = [];
        foreach (self::BASELINES as $namespace => $baseline) {
            if ($counts[$namespace] > $baseline) {
                $violations[] = sprintf(
                    'app/%s: %d uses (baseline %d, +%d)',
                    $namespace,
                    $counts[$namespace],
                    $baseline,
                    $counts[$namespace] - $baseline
                );
            }
        }

        self::assertSame(
            [],
            $violations,
            "New htmlspecialchars() calls outside the output layer (ADR 0044) — escaping belongs in Blade/output helpers; pre-escaped values get double-escaped downstream:\n - ".implode("\n - ", $violations)
        );
    }

    public function test_baselines_shrink_when_counts_drop(): void
    {
        $counts = $this->countByNamespace();
        foreach (self::BASELINES as $namespace => $baseline) {
            self::assertLessThanOrEqual(
                $baseline,
                $counts[$namespace],
                "app/{$namespace} baseline must be lowered to {$counts[$namespace]} — baselines only move down"
            );
        }
    }
}
