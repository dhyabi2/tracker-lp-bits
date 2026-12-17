<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\Repositories\CategoryRepositoryInterface;
use App\Support\Cache\NexusCache;
use App\Support\State\CategoryState;

/**
 * Legacy category / icon helpers extracted from `include/functions.php`.
 *
 * Backs `get_category_row`, `get_category_icon_row`, `get_second_icon`
 * and `return_category_image`.
 */
final class Category
{
    public static function resetState(): void
    {
        CategoryState::instance()->reset();
    }

    /**
     * Return the category-icon row for `$typeId`.
     *
     * Mirrors `get_category_icon_row()`.
     */
    /**
     * @return array<string, mixed>|null
     */
    public static function iconRow(?NexusCache $cache, int|string $typeId): ?array
    {
        $typeId = (int) $typeId ?: 1;

        if (CategoryState::instance()->iconRows === null) {
            $cached = $cache !== null ? $cache->get('category_icon_content') : false;
            if ($cached !== false && is_array($cached)) {
                CategoryState::instance()->iconRows = $cached;
            } else {
                CategoryState::instance()->iconRows = self::categoryRepository()->getIconRows();
                if ($cache !== null) {
                    $cache->put('category_icon_content', CategoryState::instance()->iconRows, 156400);
                }
            }
        }

        return CategoryState::instance()->iconRows[$typeId] ?? null;
    }

    /**
     * Return one or all category rows.
     *
     * Mirrors `get_category_row($catid)`.
     *
     * @return array<string, mixed>|null
     */
    public static function row(?NexusCache $cache, int|string|null $catId = null): ?array
    {
        if (CategoryState::instance()->categoryRows === null) {
            $cached = $cache !== null ? $cache->get('category_content') : false;
            if ($cached !== false && is_array($cached)) {
                CategoryState::instance()->categoryRows = $cached;
            } else {
                CategoryState::instance()->categoryRows = self::categoryRepository()->getCategoryRows();
                if ($cache !== null) {
                    $cache->put('category_content', CategoryState::instance()->categoryRows, 126400);
                }
            }
        }

        if ($catId === null || $catId === '') {
            return CategoryState::instance()->categoryRows;
        }

        return CategoryState::instance()->categoryRows[$catId] ?? null;
    }

    /**
     * Context-aware wrapper for {@see row()}.
     *
     * @return array<string, mixed>|null
     */
    public static function rowWithContext(int|string|null $catId = null): ?array
    {
        return self::row(NexusCache::instance(), $catId);
    }

    /**
     * Context-aware wrapper for {@see iconRow()}.
     *
     * @return array<string, mixed>|null
     */
    public static function iconRowWithContext(int|string $typeId): ?array
    {
        return self::iconRow(NexusCache::instance(), $typeId);
    }

    /**
     * Context-aware wrapper for {@see listByMode()}.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listByModeWithContext(int|string $catmode = 1): array
    {
        return self::listByMode(NexusCache::instance(), $catmode);
    }

    /**
     * Return the category list for a search mode.
     *
     * Mirrors `genrelist()`.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listByMode(?NexusCache $cache, int|string $catmode = 1): array
    {
        $catmode = (int) $catmode;
        $cacheKey = 'category_list_mode_'.$catmode;

        if ($cache !== null) {
            $ret = $cache->get($cacheKey);
            if ($ret !== false && is_array($ret)) {
                return $ret;
            }
        }

        $ret = self::categoryRepository()->getCategoriesByMode($catmode);

        if ($cache !== null) {
            $cache->put($cacheKey, $ret, 3600);
        }

        return $ret;
    }

    /**
     * Typed category-icon data for view-model assembly — rendered by
     * the `x-torrent.category-icon` component.
     *
     * @return array{iconClass: string, name: string}
     */
    public static function iconData(int|string $categoryId): array
    {
        if (! isset(CategoryState::instance()->iconDataCache[$categoryId])) {
            $categoryRow = self::rowWithContext($categoryId);
            $name = (string) ($categoryRow['name'] ?? '');
            CategoryState::instance()->iconDataCache[$categoryId] = [
                'iconClass' => (string) ($categoryRow['class_name'] ?? ''),
                // Missing/stale cache row must not leave links nameless —
                // an empty alt makes the ?cat= anchor a link-name violation.
                'name' => $name !== '' ? $name : '#'.$categoryId,
            ];
        }

        return CategoryState::instance()->iconDataCache[$categoryId];
    }

    /**
     * Typed second-icon data for view-model assembly — the data
     * counterpart of {@see secondIcon()}. The "not allowed" sentinel
     * maps to `{iconClass: '', name: 'Not Allowed'}`.
     *
     * @param  array<string, mixed>  $row
     * @return array{iconClass: string, name: string}
     */
    public static function secondIconData(array $row): array
    {
        $cache = NexusCache::instance();
        $source = $row['source'] ?? '';
        $medium = $row['medium'] ?? '';
        $codec = $row['codec'] ?? '';
        $standard = $row['standard'] ?? '';
        $processing = $row['processing'] ?? '';
        $audiocodec = $row['audiocodec'] ?? '';
        $mode = $row['search_box_id'] ?? 0;

        // The query filters by search box (mode), so the key must carry it —
        // otherwise one section's icon leaks into another for up to 600 s.
        $cacheKey = 'secondicon_'.$source.'_'.$medium.'_'.$codec.'_'.$standard.'_'.$processing.'_'.$audiocodec.'_'.(int) $mode.'_content';
        $sirow = $cache !== null ? $cache->get($cacheKey) : false;

        if ($sirow === false) {
            $sirowData = self::categoryRepository()->findSecondIcon($row);
            $sirow = $sirowData ?? 'not allowed';
            if ($cache !== null) {
                $cache->put($cacheKey, $sirow, 600);
            }
        }

        if ($sirow === 'not allowed') {
            return ['iconClass' => '', 'name' => 'Not Allowed'];
        }

        return ['iconClass' => (string) ($sirow['class_name'] ?? ''), 'name' => (string) ($sirow['name'] ?? '')];
    }

    private static function categoryRepository(): CategoryRepositoryInterface
    {
        return app(CategoryRepositoryInterface::class);
    }
}
