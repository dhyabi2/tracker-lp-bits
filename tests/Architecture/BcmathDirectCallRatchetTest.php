<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * ADR 0036: bcadd/bcsub/bcmul are banned in app/ outside
 * App\Support\Decimal — the Decimal::add/sub/mul entry points are the
 * only scale-aware path. A bare bc* call falls back to bcmath.scale = 0
 * and silently truncates fractions; with a decimal(20,1) seedbonus
 * column that made fractional bonus purchases undercharge (audit2 №2).
 *
 * bcdiv is intentionally out of scope: its call sites already pass an
 * explicit scale, and division without one is meaningless anyway.
 */
#[TestCategory(TestCategory::ARCHITECTURE)]
final class BcmathDirectCallRatchetTest extends TestCase
{
    private const APP_DIR = __DIR__.'/../../app';

    public function test_no_direct_bcmath_calls_outside_decimal(): void
    {
        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::APP_DIR, \FilesystemIterator::SKIP_DOTS)
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            if (str_ends_with($path, 'Support/Decimal.php')) {
                continue;
            }
            foreach (file($path) ?: [] as $lineNumber => $line) {
                $trimmed = trim($line);
                if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '/*')) {
                    continue;
                }
                if (preg_match('/(?<![a-zA-Z0-9_>:$])bc(?:add|sub|mul)\s*\(/', $line)) {
                    $offenders[] = $path.':'.($lineNumber + 1);
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "Direct bcadd/bcsub/bcmul calls found in app/. Use Decimal::add/sub/mul instead:\n".implode("\n", $offenders)
        );
    }
}
