<?php

declare(strict_types=1);

namespace App\Support;

use App\Jobs\GenerateCoverThumbnail;
use App\Support\Cache\NexusCache;
use App\Support\Config\SiteConfig;

/**
 * Cover-thumbnail URL resolver extracted from `include/functions.php`.
 *
 * Backs the legacy `cover_thumb_url()` global. The helper decides
 * whether a cached thumbnail exists, dispatches remote covers to the
 * `GenerateCoverThumbnail` queue job, and resizes local paths
 * synchronously.
 */
final class CoverThumb
{
    public function __construct(
        private readonly ?NexusCache $cache = null,
    ) {}

    /**
     * @param  NexusCache|null  $cache  Cache exposing the phpredis client for the NX lock.
     */
    public function url(
        string $url,
        int $maxWidth,
        int $maxHeight,
        int $quality,
        string $saveDir,
        string $httpDir,
        string $rootPath,
        ?NexusCache $cache = null,
    ): string {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        if (! extension_loaded('gd')) {
            return $url;
        }

        // Audit2-11: quality is part of the thumbnail identity — without
        // it requests for the same geometry at different qualities
        // collided on one cached file.
        $key = md5($url.'|'.$maxWidth.'x'.$maxHeight.'|q'.$quality);
        $relativeDir = 'covers/'.substr($key, 0, 2);
        $filename = $key.'.jpg';
        $absoluteDir = Path::makeFolder($saveDir.'/', $relativeDir, $rootPath);
        $absolutePath = rtrim($absoluteDir, '/').'/'.$filename;
        // nginx serves /attachments/ as `internal` (X-Accel-Redirect only) —
        // generated covers go through the app.
        $publicUrl = '/web/coverimage?p='.rawurlencode($relativeDir.'/'.$filename);

        if (is_file($absolutePath) && filesize($absolutePath) > 0) {
            return $publicUrl;
        }

        if (preg_match('#^https?://#i', $url)) {
            $this->dispatchRemote($url, $absolutePath, $maxWidth, $maxHeight, $quality, $cache);

            return $url;
        }

        return $this->resizeLocal($url, $absolutePath, $maxWidth, $maxHeight, $quality, $rootPath, $publicUrl);
    }

    /**
     * Context-aware wrapper for {@see url()}.
     */
    public function urlWithContext(string $url, int $maxWidth = 240, int $maxHeight = 360, int $quality = 82): string
    {
        $attachmentConfig = SiteConfig::current()->attachment;
        $saveDirectory = $attachmentConfig->saveDirectory();
        $httpDirectory = $attachmentConfig->httpDirectory();

        return $this->url(
            $url,
            $maxWidth,
            $maxHeight,
            $quality,
            $saveDirectory ?: 'attachments',
            $httpDirectory ?: 'attachments',
            defined('ROOT_PATH') ? (string) ROOT_PATH : '',
            $this->cache,
        );
    }

    private function dispatchRemote(
        string $url,
        string $absolutePath,
        int $maxWidth,
        int $maxHeight,
        int $quality,
        ?NexusCache $cache,
    ): void {
        $lockSet = false;
        if ($cache?->redis !== null) {
            $lockKey = 'cover_thumb:'.$absolutePath;
            $lockSet = (bool) $cache->redis->set($lockKey, 1, ['nx', 'ex' => 300]);
        }

        if ($lockSet) {
            dispatch(new GenerateCoverThumbnail($url, $absolutePath, $maxWidth, $maxHeight, $quality));
        }
    }

    private function resizeLocal(
        string $url,
        string $absolutePath,
        int $maxWidth,
        int $maxHeight,
        int $quality,
        string $rootPath,
        string $publicUrl,
    ): string {
        $localPath = $rootPath.ltrim($url, '/');

        $realRoot = realpath($rootPath);
        $realLocal = realpath($localPath);
        if ($realRoot === false || $realLocal === false || ! str_starts_with($realLocal, $realRoot.DIRECTORY_SEPARATOR)) {
            return $url;
        }

        $data = @file_get_contents($realLocal);
        if ($data === false) {
            return $url;
        }

        if (ImageLimits::sizeFromString($data) === null) {
            return $url;
        }

        $src = @imagecreatefromstring($data);
        if (! $src) {
            return $url;
        }

        $srcWidth = imagesx($src);
        $srcHeight = imagesy($src);

        $scale = min(1.0, $maxWidth / $srcWidth, $maxHeight / $srcHeight);
        $dstWidth = max(1, (int) floor($srcWidth * $scale));
        $dstHeight = max(1, (int) floor($srcHeight * $scale));
        $dst = imagecreatetruecolor($dstWidth, $dstHeight);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstWidth, $dstHeight, $srcWidth, $srcHeight);
        $ok = @imagejpeg($dst, $absolutePath, max(1, min(100, $quality)));

        if (! $ok) {
            return $url;
        }

        return $publicUrl;
    }
}
