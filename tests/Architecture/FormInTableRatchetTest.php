<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * ADR 0045: `<form>` cannot be a direct child of the `x-data-table` slot.
 *
 * The component renders its slot inside `<tbody>`, where `<form>` is invalid
 * HTML: the browser hoists the form out of the table and the row controls
 * lose their form owner — bulk actions silently submit nothing. This killed
 * the reports moderation actions in production (audit-3 finding 2). Zero
 * tolerance: a form wraps the whole table or controls use the form=""
 * attribute, never the slot-direct-child shape.
 */
#[TestCategory(TestCategory::ARCHITECTURE)]
final class FormInTableRatchetTest extends TestCase
{
    public function test_no_form_is_a_direct_child_of_a_data_table_slot(): void
    {
        $violations = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/resources/views', \FilesystemIterator::SKIP_DOTS)
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            // for every x-data-table opening tag, nothing but whitespace and
            // blade directives may precede the first row/slot content — a
            // <form> before the first <tr or <x-slot means the invalid shape
            $offset = 0;
            while (($pos = stripos($content, '<x-data-table', $offset)) !== false) {
                // self-closing or the table head component variant are fine
                $tagEnd = strpos($content, '>', $pos);
                if ($tagEnd === false) {
                    break;
                }
                $isSelfClosing = substr($content, $tagEnd - 1, 2) === '/>';
                // x-data-table-head / x-data-table-row subcomponents are not the table itself
                $isSubcomponent = preg_match('/<x-data-table-[a-z]/', substr($content, $pos, 30)) === 1;
                if ($isSelfClosing || $isSubcomponent) {
                    $offset = $tagEnd + 1;

                    continue;
                }
                $closePos = stripos($content, '</x-data-table>', $tagEnd);
                if ($closePos === false) {
                    break;
                }
                $slotContent = substr($content, $tagEnd + 1, $closePos - $tagEnd - 1);
                $formPos = stripos($slotContent, '<form');
                if ($formPos !== false) {
                    $firstRowPos = stripos($slotContent, '<tr');
                    $firstSlotPos = stripos($slotContent, '<x-slot');
                    $firstContentPos = min(
                        $firstRowPos === false ? PHP_INT_MAX : $firstRowPos,
                        $firstSlotPos === false ? PHP_INT_MAX : $firstSlotPos
                    );
                    if ($formPos < $firstContentPos) {
                        $line = substr_count(substr($content, 0, $pos + $formPos), "\n") + 1;
                        $violations[] = str_replace(dirname(__DIR__, 2).'/', '', $file->getPathname()).':'.$line;
                    }
                }
                $offset = $closePos + 1;
            }
        }

        self::assertSame(
            [],
            $violations,
            "<form> as a direct child of an x-data-table slot is invalid HTML — the browser hoists it out and controls lose their owner (ADR 0045). Wrap the table in the form or use the form attribute:\n - ".implode("\n - ", $violations)
        );
    }
}
