<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * ADR 0038: scans app/ for cache write/invalidation call sites, extracting
 * the key family where statically possible.
 *
 * Extraction rules, in order:
 *  1. first-arg string literal — concatenation-normalised to prefix{…}suffix
 *  2. self::CONST / Class::CONST — resolved to the literal when the constant
 *     declares a plain string in the target class file
 *  3. $this->cacheKey('literal'…) / helper builders — inner literal
 *  4. $var — backward scan (25 lines) for `$var = 'literal'` / `= self::CONST`
 *  5. anything else — family null; the registry annotates it by hand
 */
final class CacheKeyScanner
{
    /** @var list<array{op: string, pattern: string}> */
    private const OPS = [
        // receiver shape shared by all ops: any class whose name carries Cache
        // (facade Cache, AppCache/CacheFacade aliases, NexusCache) statically or
        // through the NexusCache::instance() chain, cache() helper, cache-ish
        // variables and ->cache accessors, self/static inside the Cache class
        ['op' => 'write', 'pattern' => '/(?:(?:[A-Z][\w]*Cache|Cache|CacheFacade|AppCache)::(?:instance\(\)\??->)?|self::|static::|cache\(\)->|\$[\w]*[cC]ache\??->|->cache\??->)put\s*\(/'],
        ['op' => 'write', 'pattern' => '/(?:(?:[A-Z][\w]*Cache|Cache|CacheFacade|AppCache)::(?:instance\(\)\??->)?|self::|static::|cache\(\)->|\$[\w]*[cC]ache\??->|->cache\??->|RedisGuard::)remember\s*\(/'],
        ['op' => 'invalidate', 'pattern' => '/(?:(?:[A-Z][\w]*Cache|Cache|CacheFacade|AppCache)::(?:instance\(\)\??->)?|self::|static::|cache\(\)->|\$[\w]*[cC]ache\??->|->cache\??->)forget\s*\(/'],
        ['op' => 'invalidate', 'pattern' => '/(?:(?:[A-Z][\w]*Cache|Cache|CacheFacade|AppCache)::(?:instance\(\)\??->)?|self::|static::)forgetWithLocales\s*\(/'],
        ['op' => 'invalidate', 'pattern' => '/->cacheDelete\s*\(/'],
    ];

    /**
     * @return list<array{file: string, line: int, op: string, family: string|null, literal: bool}>
     */
    public function scan(string $appDir): array
    {
        $calls = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($appDir, \FilesystemIterator::SKIP_DOTS)
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            if (str_ends_with($path, 'app/Support/RedisGuard.php')) {
                continue; // generic passthrough wrapper — introduces no key families of its own
            }
            $lines = file($path) ?: [];
            $inBlockComment = false;
            foreach ($lines as $i => $line) {
                $trimmedLine = trim($line);
                if ($inBlockComment) {
                    if (str_contains($trimmedLine, '*/')) {
                        $inBlockComment = false;
                    }

                    continue;
                }
                if (str_starts_with($trimmedLine, '/*')) {
                    $inBlockComment = ! str_contains($trimmedLine, '*/');

                    continue;
                }
                if (str_starts_with($trimmedLine, '*') || str_starts_with($trimmedLine, '//')) {
                    continue;
                }
                foreach (self::OPS as $opSpec) {
                    if (! preg_match($opSpec['pattern'], $line)) {
                        continue;
                    }
                    [$family, $literal] = $this->extractFamily($line, $lines, $i, $path, $appDir);
                    if ($family !== null && ! str_starts_with($family, 'var:') && ! str_starts_with($family, 'prop:') && ! str_starts_with($family, 'list:') && ! str_starts_with($family, 'const:') && ! str_starts_with($family, 'helper:') && ! str_starts_with($family, 'key:')) {
                        // interpolation normalisation: {$var}/$var inside key
                        // strings carry no family information — one shape either way
                        $family = preg_replace('/\{\$[^}]*\}|\$\w+(?:(?:->\w+)|(?:\[[^\]]*\]))*/', '{…}', $family);
                    }
                    $calls[] = [
                        'file' => $this->relative($path, $appDir),
                        'line' => $i + 1,
                        'op' => $opSpec['op'],
                        'family' => $family,
                        'literal' => $literal,
                    ];
                    break; // one op per line — first match wins
                }
            }
        }

        return $calls;
    }

    private function relative(string $path, string $appDir): string
    {
        return 'app/'.ltrim(substr($path, strlen(rtrim($appDir, '/'))), '/');
    }

    /**
     * Cut everything past the end of the first call argument — literals in the
     * value/TTL positions ('no record', format strings) are not part of the key.
     */
    private function firstArgument(string $expr): string
    {
        $depth = 0;
        $quote = null;
        $len = strlen($expr);
        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];
            if ($quote !== null) {
                // escaped quotes are out of scope — cache keys do not carry them
                if ($ch === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;

                continue;
            }
            if ($ch === '(' || $ch === '[') {
                $depth++;
            } elseif ($ch === ')' || $ch === ']') {
                if ($depth === 0) {
                    // closing the outermost call paren — the first arg ended before it
                    return substr($expr, 0, $i);
                }
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                return substr($expr, 0, $i);
            }
        }

        return $expr;
    }

    /**
     * @param  list<string>  $lines
     * @return array{0: string|null, 1: bool}
     */
    private function extractFamily(string $line, array $lines, int $index, string $path, string $appDir): array
    {
        if (! preg_match('/(?:put|remember|forget|forgetWithLocales|cacheDelete)\s*\(\s*(.*)$/', $line, $m)) {
            return [null, false];
        }
        $expr = trim($m[1]);
        $expr = $this->firstArgument($expr);
        // multi-line call: when nothing usable follows the paren, pull in the next few lines
        if ($expr === '' || preg_match("/^[^'\$A-Za-z]/", $expr)) {
            $lookahead = '';
            for ($f = $index + 1; $f < count($lines) && $f <= $index + 4; $f++) {
                $lookahead .= ' '.trim($lines[$f]);
            }
            $expr = trim($expr.' '.$lookahead);
        }

        // 0. object property access: opaque but stable token — writes and
        // invalidations through the same property match each other
        if (preg_match('/^\$this->(\w+)(?!\s*\()(?:\s*[,\).]|$)/', $expr, $pm)) {
            return ['prop:'.basename($path).':'.$pm[1], false];
        }

        // 1. leading string literal, possibly concatenated: 'user_'.$id.'_content'
        if (preg_match("/^'([^']*)'(.*)$/", $expr, $lm) || preg_match('/^"([^"]*)"(.*)$/', $expr, $lm)) {
            if (! str_starts_with(trim($lm[2]), '.')) {
                return [$lm[1], true];
            }
            // full shape: every literal segment joined by the dynamic placeholder,
            // so 'forum_'.$a.'_post_'.$b.'_count' keeps its structure
            $keyExpr = preg_replace('/\$\w+(?:\[[^\]]*\])+/', '', $expr) ?? $expr;
            if (preg_match_all("/'([^']*)'|\"([^\"]*)\"/", $keyExpr, $all)) {
                $segments = [];
                foreach ($all[1] as $k => $seg) {
                    $segments[] = $seg !== '' ? $seg : $all[2][$k];
                }

                return [implode('{…}', $segments), true];
            }

            return [$lm[1].'{…}', true];
        }

        // 2. self::CONST / Class::CONST — resolve simple string constants
        if (preg_match('/^((?:self|static)::[A-Z_]+|(?:\\\\?[A-Z][\w]*)+::[A-Z_]+)(?:\s*([,\).])|$)/', $expr, $cm)) {
            $resolved = $this->resolveConstant($cm[1], $path, $appDir);
            if ($resolved !== null && ($cm[2] ?? '') === '.') {
                $resolved .= '{…}';
            }

            return [$resolved ?? 'const:'.$cm[1], false];
        }

        // 2b. static key-builder call: Token::challengeKey($x) — keyed helper, matched as its own token
        if (preg_match('/^((?:\\\\?[A-Z][\\w]*)+::[a-z][\\w]*(?:[Kk]ey|[Kk]eyPrefix))\\s*\\(/', $expr, $sm)) {
            return ['key:'.$sm[1], false];
        }

        // 3. builder call with inner literal: $this->cacheKey('user_stats'…) or self::magicCacheKey(…)
        if (preg_match("/(?:cacheKey|Key)\\(\\s*'([^']+)'/", $expr, $bm)) {
            return [$bm[1].'{…}', false];
        }
        if (preg_match('/(?:self::|->|\$this->)([a-zA-Z]*[cC]ache[Kk]ey|[a-zA-Z]+Key)\s*\(/', $expr, $hm)) {
            return ['helper:'.$hm[1], false];
        }

        // 3c. concatenation rooted at a variable: capture trailing literal segments
        if (preg_match('/^\\$[a-zA-Z_]\\w*\\s*\\./', $expr)) {
            preg_match_all("/'([^']+)'/", $expr, $segs);
            if ($segs[1] !== []) {
                return ['{…}'.implode('', $segs[1]), false];
            }
        }

        // 4. local variable — backward scan for its assignment
        if (preg_match('/^(\$[a-zA-Z_]\w*)(?:\s*[,\).]|$)/', $expr, $vm)) {
            $var = $vm[1];
            for ($back = $index - 1; $back >= 0 && $back >= $index - 25; $back--) {
                $assignLine = $lines[$back];
                if (preg_match('/'.preg_quote($var, '/')."\s*=\s*'([^']*)'(.*)[;,]/", $assignLine, $am)) {
                    $family = $am[1];
                    if (str_starts_with(trim($am[2]), '.')) {
                        $family .= '{…}';
                    }

                    return [$family, false];
                }
                if (preg_match('/'.preg_quote($var, '/')."\s*=\s*Env::get\('[^']*',\s*'([^']+)'\)/", $assignLine, $am)) {
                    return [$am[1], false];
                }
                if (preg_match('/'.preg_quote($var, '/').'\s*=\s*(self::[A-Z_]+)/', $assignLine, $am)) {
                    $resolved = $this->resolveConstant($am[1], $path, $appDir);

                    return [$resolved ?? 'const:'.$am[1], false];
                }
                if (preg_match('/'.preg_quote($var, '/').'\s*=\s*(?:self::|->|\$this->)([a-zA-Z][\w]*)\s*\(/', $assignLine, $am)) {
                    return ['helper:'.$am[1], false];
                }
            }

            // foreach loop over a key list: foreach ($keys as $key) — gather the
            // literals the list is built from and join them; the comma-joined
            // shape still substring-matches each individual write family
            for ($back = $index - 1; $back >= 0 && $back >= $index - 25; $back--) {
                if (preg_match('/foreach\s*\(\s*\$(\w+)\s+as\s+(?:\$\w+\s*=>\s*)?'.preg_quote($var, '/').'\b/', $lines[$back], $fm)) {
                    $listVar = '$'.$fm[1];
                    $literals = [];
                    for ($b2 = $back - 1; $b2 >= 0 && $b2 >= $back - 30; $b2--) {
                        $al = $lines[$b2];
                        if (! str_contains($al, $listVar)) {
                            continue;
                        }
                        // multi-line array literal: $list = [ … ] — collect every
                        // element up to the closing bracket, preserving the
                        // concatenation shape of each element line
                        if (preg_match('/'.preg_quote($listVar, '/').'\s*=\s*\[(?!\])/', $al)) {
                            $elementLines = [$al];
                            if (! str_contains($al, ']')) {
                                for ($b3 = $b2 + 1; $b3 < count($lines) && $b3 <= $b2 + 15; $b3++) {
                                    $elementLines[] = $lines[$b3];
                                    if (str_contains($lines[$b3], ']')) {
                                        break;
                                    }
                                }
                            }
                            foreach ($elementLines as $el) {
                                if (! preg_match_all("/'([^']+)'/", $el, $lms)) {
                                    continue;
                                }
                                if (str_contains($el, "'.") || str_contains($el, ".'")) {
                                    // concatenated element: one shape, literals joined by the placeholder
                                    $literals[] = implode('{…}', $lms[1]);
                                } else {
                                    foreach ($lms[1] as $lit) {
                                        $literals[] = $lit;
                                    }
                                }
                            }

                            continue;
                        }
                        if (preg_match_all("/'([^']+)'/", $al, $lms)) {
                            if (count($lms[1]) > 1 && (str_contains($al, "'.") || str_contains($al, ".'"))) {
                                $literals[] = implode('{…}', $lms[1]);
                            } else {
                                foreach ($lms[1] as $lit) {
                                    $literals[] = $lit;
                                }
                            }
                        }
                    }
                    if ($literals !== []) {
                        return ['list:'.basename($path).':'.implode(',', array_reverse($literals)), false];
                    }
                }
            }

            return ['var:'.basename($path).':'.$var, false];
        }

        return [null, false];
    }

    private function resolveConstant(string $ref, string $path, string $appDir): ?string
    {
        if (str_starts_with($ref, 'self::') || str_starts_with($ref, 'static::')) {
            $constName = substr($ref, strpos($ref, '::') + 2);
            $target = $path;
        } else {
            [$class, $constName] = explode('::', $ref, 2);
            $class = ltrim($class, '\\');
            // same-file short name or App\... FQCN → path guess
            $content = file_get_contents($path) ?: '';
            if (preg_match('/^use (App\\\\[\w\\\\]*\\\\'.preg_quote($class, '/').');/m', $content, $um)
                || preg_match('/^use (App\\\\[\w\\\\]*) as /m', $content, $um)) {
                $replaced = preg_replace('/^App\\\\/', 'app/', $um[1]) ?? $um[1];
                $target = $this->normalizePath(rtrim($appDir, '/').'/../'.str_replace('\\', '/', $replaced).'.php');
            } elseif (str_contains($class, '\\')) {
                $replaced = preg_replace('/^App\\\\/', 'app/', $class) ?? $class;
                $target = $this->normalizePath(rtrim($appDir, '/').'/../'.str_replace('\\', '/', $replaced).'.php');
            } else {
                $target = $path; // same-file guess for same-namespace constants
            }
        }
        if (! is_file($target)) {
            return null;
        }
        $content = file_get_contents($target) ?: '';
        if (preg_match('/const '.preg_quote($constName, '/')."\s*=\s*'([^']*)'/", $content, $km)
            || preg_match('/const '.preg_quote($constName, '/').'\s*=\s*"([^"]*)"/', $content, $km)) {
            return $km[1];
        }

        return null;
    }

    private function normalizePath(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }

        return '/'.implode('/', $parts);
    }
}
