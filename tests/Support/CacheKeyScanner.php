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
        ['op' => 'write', 'pattern' => '/(?:Cache::|AppCache::|self::|static::|cache\(\)->|\$[\w]*[cC]ache\??->|->cache->)put\s*\(/'],
        ['op' => 'write', 'pattern' => '/(?:Cache::|cache\(\)->|\$[\w]*[cC]ache\??->|RedisGuard::)remember\s*\(/'],
        ['op' => 'invalidate', 'pattern' => '/(?:Cache::|AppCache::|self::|static::|cache\(\)->|\$[\w]*[cC]ache\??->|->cache\??->)forget\s*\(/'],
        ['op' => 'invalidate', 'pattern' => '/(?:Cache::|AppCache::|self::|static::)forgetWithLocales\s*\(/'],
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
     * @param  list<string>  $lines
     * @return array{0: string|null, 1: bool}
     */
    private function extractFamily(string $line, array $lines, int $index, string $path, string $appDir): array
    {
        if (! preg_match('/(?:put|remember|forget|forgetWithLocales|cacheDelete)\s*\(\s*(.*)$/', $line, $m)) {
            return [null, false];
        }
        $expr = trim($m[1]);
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
        if (preg_match('/^\$this->(\w+)(?!\s*\()\s*[,\)]/', $expr, $pm)) {
            return ['prop:'.basename($path).':'.$pm[1], false];
        }

        // 1. leading string literal, possibly concatenated: 'user_'.$id.'_content'
        if (preg_match("/^'([^']*)'(.*)$/", $expr, $lm) || preg_match('/^"([^"]*)"(.*)$/', $expr, $lm)) {
            $family = $lm[1];
            $rest = trim($lm[2]);
            if (str_starts_with($rest, '.')) {
                $family .= '{…}';
                // trailing literal segment: .'_content'
                if (preg_match("/\\'([^']*)\\'\\s*[,\\)]/", $rest, $tm) || preg_match('/"([^"]*)"\s*[,\)]/', $rest, $tm)) {
                    $family .= $tm[1];
                }
            }

            return [$family, true];
        }

        // 2. self::CONST / Class::CONST — resolve simple string constants
        if (preg_match('/^((?:self|static)::[A-Z_]+|(?:\\\\?[A-Z][\w]*)+::[A-Z_]+)\s*[,\)]/', $expr, $cm)) {
            $resolved = $this->resolveConstant($cm[1], $path, $appDir);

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
        if (preg_match('/^(\$[a-zA-Z_]\w*)\s*[,\).]/', $expr, $vm)) {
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
                        // quoted literal up to the closing bracket
                        if (preg_match('/'.preg_quote($listVar, '/').'\s*=\s*\[(?!\])/', $al)) {
                            $collect = $al.(str_contains($al, ']') ? '' : implode('', array_map('strval', array_slice($lines, $b2 + 1, 15))));
                            if (preg_match_all("/'([^']+)'/", $collect, $lms)) {
                                foreach ($lms[1] as $lit) {
                                    $literals[] = $lit;
                                }
                            }

                            continue;
                        }
                        if (preg_match_all("/'([^']+)'/", $al, $lms)) {
                            foreach ($lms[1] as $lit) {
                                $literals[] = $lit;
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
