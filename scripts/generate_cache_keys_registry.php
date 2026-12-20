<?php

declare(strict_types=1);
use Tests\Support\CacheKeyScanner;

/**
 * ADR 0038: regenerate cache-keys.json from a fresh scan of app/.
 * Usage: php scripts/generate_cache_keys_registry.php
 * The test CacheKeyRegistryTest enforces sync — run this after touching
 * any cache put/forget call site.
 */

require __DIR__.'/../vendor/autoload.php';

$scanner = new CacheKeyScanner;
$calls = $scanner->scan(__DIR__.'/../app');

usort($calls, static function (array $a, array $b): int {
    return [$a['file'], $a['line'], $a['op']] <=> [$b['file'], $b['line'], $b['op']];
});

$entries = [];
foreach ($calls as $call) {
    $entries[] = [
        'file' => $call['file'],
        'line' => $call['line'],
        'op' => $call['op'],
        'family' => $call['family'],
    ];
}

$existingNotes = [];
$registryPath = __DIR__.'/../cache-keys.json';
if (is_file($registryPath)) {
    $existing = json_decode((string) file_get_contents($registryPath), true);
    if (is_array($existing) && isset($existing['ttl_only_families']) && is_array($existing['ttl_only_families'])) {
        $existingNotes = $existing['ttl_only_families'];
    }
}

$registry = [
    'entries' => $entries,
    'ttl_only_families' => $existingNotes,
];

file_put_contents(
    $registryPath,
    json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"
);

$unresolved = array_filter($entries, static fn (array $e): bool => $e['family'] === null);
fwrite(STDERR, 'entries: '.count($entries).', unresolved families: '.count($unresolved)."\n");
foreach ($unresolved as $u) {
    fwrite(STDERR, '  unresolved: '.$u['file'].':'.$u['line']."\n");
}

@chmod($registryPath, 0666);
