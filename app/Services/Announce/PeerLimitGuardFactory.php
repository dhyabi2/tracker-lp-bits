<?php

declare(strict_types=1);

namespace App\Services\Announce;

use App\Contracts\PeerLimitGuardInterface;
use App\DTOs\AnnounceRequestDto;

/**
 * Audit2-17: construction point for the per-announce peer limit guard.
 * The guard carries runtime state (the request DTO and torrent row), so
 * the interface cannot be container-bound directly — injecting this
 * factory instead of `new PeerLimitGuard(...)` keeps the interface
 * substitutable in tests.
 */
final class PeerLimitGuardFactory
{
    /**
     * @param  array<string, mixed>  $torrent
     */
    public function create(AnnounceRequestDto $dto, array $torrent): PeerLimitGuardInterface
    {
        return new PeerLimitGuard($dto, $torrent);
    }
}
