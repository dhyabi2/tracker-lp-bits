<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * ADR 0043: plain Alpine `x-data` is banned in Blade templates — the count
 * is pinned at zero. Interactivity has exactly two mechanisms: Livewire
 * for server state and vanilla `data-*` hooks in public/js/ for client
 * state. Alpine would be a third parallel model. Watch the false positive:
 * `x-data-table` is a Blade component prefix, not an Alpine directive.
 */
#[TestCategory(TestCategory::ARCHITECTURE)]
final class NoAlpineRatchetTest extends TestCase
{
    private const VIEWS_DIR = __DIR__.'/../../resources/views';

    public function test_no_alpine_x_data_directives_in_views(): void
    {
        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::VIEWS_DIR, \FilesystemIterator::SKIP_DOTS)
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! str_ends_with($file->getPathname(), '.blade.php')) {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $lineNumber => $line) {
                // x-data / x-data=… but not the x-data-table component tag
                if (preg_match('/(?<![\w-])x-data(?!-table)(?=[\s=>])/', $line)) {
                    $offenders[] = $file->getPathname().':'.($lineNumber + 1);
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "Alpine x-data directives found in Blade views — interactivity is Livewire (server state) or vanilla data-* hooks (client state), never a third model:\n".implode("\n", $offenders)
        );
    }
}
