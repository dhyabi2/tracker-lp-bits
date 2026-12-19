<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\Repositories\AuthRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Models\UserMeta;
use App\Repositories\UserMetaRepository;
use App\Support\Html\SafeHtml;
use App\Support\State\UserDisplayState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Illuminate\View\View;

/**
 * Legacy user display helpers extracted from `include/functions.php`.
 *
 * Backs `get_plain_username`, `return_avatar_image` and
 * `username_for_admin`.
 */
final class UserDisplay
{
    /**
     * Clear the in-process caches. Called between tests and on each
     * queue job reset so rows read under a rolled-back transaction
     * or a previous request cannot leak stale data.
     *
     * Only the in-memory state is dropped — the shared Redis entries
     * belong to every worker, so per-request cleanup must not evict
     * them (that turned the 1 h cache into a per-request write storm).
     * Test-only invalidation of the shared entries lives in
     * {@see flushCachedRows()}.
     */
    public static function resetState(): void
    {
        UserDisplayState::instance()->reset();
    }

    /**
     * Forget the Redis `user_{id}_content` entries backing the current
     * in-process row cache.
     *
     * Must run BEFORE {@see resetState()} (which clears the id list).
     * Intended for tests: rows cached inside a `DatabaseTransactions`
     * block survive the rollback in Redis and would otherwise leak
     * phantom users into later tests/processes.
     */
    public static function flushCachedRows(): void
    {
        foreach (array_keys(UserDisplayState::instance()->rowCache) as $id) {
            RedisGuard::attempt(static fn () => Cache::forget("user_{$id}_content"), false);
        }
    }

    /**
     * Return the current user's class value, or '' in the legacy context
     * when the user is not loaded.
     *
     * Mirrors `get_user_class()`.
     */
    public static function currentClass(): string|int
    {
        if (RuntimeContext::instance()->isLegacy()) {
            $actor = ActorContext::current();

            return $actor->isAuthenticated() ? $actor->class->value : '';
        }

        if (! auth()->check()) {
            return '';
        }

        return auth()->user()->class ?? '';
    }

    /**
     * Resolve a user id from a username (case-insensitive).
     *
     * Mirrors the legacy `get_user_id_from_name()` helper.
     */
    public static function userIdFromName(string $username): int
    {
        $id = app(AuthRepositoryInterface::class)->getUserIdByUsername($username);

        if ($id === null) {
            PageResponses::abort(
                (string) (__('functions.std_error')),
                (string) (__('functions.std_no_user_named'))."'".e($username)."'",
            );
        }

        return (int) $id;
    }

    /**
     * Return the current user's id, or 0 when not authenticated.
     *
     * Mirrors `get_user_id()`.
     */
    public static function currentId(): int
    {
        if (RuntimeContext::instance()->isLegacy()) {
            return ActorContext::current()->id;
        }

        if (! auth()->check()) {
            return 0;
        }

        return (int) (auth()->user()->id ?? 0);
    }

    /**
     * Fetch a user row with the legacy common columns and in-request cache.
     *
     * Mirrors `get_user_row()`.
     *
     * @return array<int|string, mixed>|false
     */
    public static function row(int|string $id): array|false
    {
        if (isset(UserDisplayState::instance()->rowCache[$id])) {
            return UserDisplayState::instance()->rowCache[$id];
        }

        $row = RedisGuard::remember("user_{$id}_content", 3600, function () use ($id) {
            $user = self::userRepository()->findForDisplay($id);

            if (! $user) {
                return false;
            }

            $arr = $user->toArray();
            $metas = self::userRepository()->listMetas($id, UserMeta::META_KEY_PERSONALIZED_USERNAME);
            $arr['__is_rainbow'] = $metas->isNotEmpty() ? 1 : 0;
            $arr['__is_donor'] = self::isDonor($arr);

            return $arr;
        });

        if (is_array($row)) {
            /** @var array<int|string, mixed> $row */
            UserDisplayState::instance()->rowCache[$id] = $row;

            return $row;
        }

        UserDisplayState::instance()->rowCache[$id] = false;

        return false;
    }

    /**
     * Preload user display rows for a list of ids in a single query.
     *
     * This warms the in-request cache used by {@see row()} and therefore
     * by {@see username()}, avoiding N+1 queries when rendering tables
     * with many distinct owners/posters.
     *
     * @param  array<int, int|string>  $ids
     */
    public static function preload(array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return;
        }

        $missing = array_values(array_diff($ids, array_keys(UserDisplayState::instance()->rowCache)));
        if ($missing === []) {
            return;
        }

        $columns = [
            'id', 'class', 'enabled', 'privacy', 'avatar', 'signature', 'uploaded', 'downloaded',
            'last_access', 'username', 'donor', 'donoruntil', 'leechwarn', 'warned', 'title',
            'downloadpos', 'parked', 'clientselect', 'showclienterror',
        ];

        $users = self::userRepository()->getByIds($missing, $columns);
        if ($users->isEmpty()) {
            foreach ($missing as $id) {
                UserDisplayState::instance()->rowCache[$id] = false;
            }

            return;
        }

        $rainbowIds = array_flip(
            self::userMetaRepository()->pluckActiveMetaUids($missing, UserMeta::META_KEY_PERSONALIZED_USERNAME)
        );

        foreach ($users as $user) {
            $id = (int) $user->id;
            $arr = $user->toArray();
            $arr['__is_rainbow'] = isset($rainbowIds[$id]) ? 1 : 0;
            $arr['__is_donor'] = self::isDonor($arr);

            UserDisplayState::instance()->rowCache[$id] = $arr;
        }

        foreach ($missing as $id) {
            if (! isset(UserDisplayState::instance()->rowCache[$id])) {
                UserDisplayState::instance()->rowCache[$id] = false;
            }
        }
    }

    /**
     * Check whether the user is a donor with an active donoruntil window.
     *
     * Mirrors `is_donor()`.
     *
     * @param  array<int|string, mixed>  $userInfo
     */
    public static function isDonor(array $userInfo): bool
    {
        $donorUntil = $userInfo['donoruntil'] ?? null;

        return $userInfo['donor']
            && ($donorUntil === null
                || $donorUntil == '0000-00-00 00:00:00'
                || $donorUntil >= date('Y-m-d H:i:s'));
    }

    /**
     * Return the raw username for a user id.
     *
     * Mirrors `get_plain_username()`.
     */
    public static function plainUsername(int|string $id): string
    {
        $row = UserDisplay::row($id);

        return (string) ($row['username'] ?? '');
    }

    public static function avatarImage(string $url, string $langFolder): View
    {
        return view('components.support.avatar-img', ['url' => $url, 'langFolder' => $langFolder]);
    }

    /**
     * Context-aware wrapper for {@see avatarImage()}.
     */
    public static function avatarImageWithContext(string $url): View
    {
        return self::avatarImage($url, Locale::currentLangDir());
    }

    /**
     * Build the admin-area username link.
     *
     * Mirrors `username_for_admin()`.
     */
    public static function adminUsername(int $id): HtmlString
    {
        if ($id <= 0) {
            return new HtmlString('');
        }

        return new HtmlString((string) UserDisplay::username($id, false, true, true, true));
    }

    /**
     * Build a rich username display with icons and link.
     *
     * Mirrors `get_username()`.
     */
    public static function username(
        int|string $id,
        bool $big = false,
        bool $link = true,
        bool $bold = true,
        bool $target = false,
        bool $bracket = false,
        bool $withtitle = false,
        ?SafeHtml $link_ext = null,
        bool $underline = false,
    ): SafeHtml {
        $id = (int) $id;

        if (func_num_args() === 1 && isset(UserDisplayState::instance()->usernameCache[$id])) {
            return UserDisplayState::instance()->usernameCache[$id];
        }

        $arr = UserDisplay::row($id);
        if ($arr) {
            if ($big) {
                $donorpic = 'starbig';
                $leechwarnpic = 'leechwarnedbig';
                $warnedpic = 'warnedbig';
                $disabledpic = 'disabledbig';
            } else {
                $donorpic = 'star';
                $leechwarnpic = 'leechwarned';
                $warnedpic = 'warned';
                $disabledpic = 'disabled';
            }

            $now = date('Y-m-d H:i:s');
            $donorUntil = $arr['donoruntil'] ?? null;
            $isDonor = $arr['donor'] && ($donorUntil === null || $donorUntil < '1970' || $donorUntil >= $now);
            $pic = fn (string $cls, string $alt): string => trim(view('components.support.user-pic', ['cls' => $cls, 'alt' => $alt])->render());
            $pics = $isDonor ? $pic($donorpic, 'Donor') : '';

            if ($arr['enabled']) {
                $pics .= ($arr['leechwarn'] ? $pic($leechwarnpic, 'Leechwarned') : '')
                    .($arr['warned'] ? $pic($warnedpic, 'Warned') : '');
            } else {
                $pics .= $pic($disabledpic, 'Disabled')."\n";
            }

            $username = SafeHtml::fromPlainText((string) $arr['username']);
            $rainbow = isset($arr['__is_rainbow']) && $arr['__is_rainbow'];
            $hasSetRainbow = false;
            if ($underline) {
                $hasSetRainbow = true;
                $username = self::inlineWrap('u', $rainbow, $username);
            }
            if ($bold) {
                if ($hasSetRainbow) {
                    $username = self::inlineWrap('b', false, $username);
                } else {
                    $username = self::inlineWrap('b', $rainbow, $username);
                }
            }

            $href = "/userdetails?id=$id";
            $classNameColored = UserClass::name($arr['class'], true, false, false);
            $className = UserClass::name($arr['class'], false, true, true, ['with_alias' => true]);
            $title = $arr['title'] ?? '';

            if ($link) {
                $username = SafeHtml::fromView('components.support.user-link', [
                    'linkExt' => $link_ext,
                    'href' => $href,
                    'target' => $target,
                    'cls' => $classNameColored,
                    'inner' => $username,
                ]);
            }

            $username = $username->append(new HtmlString($pics));
            if ($withtitle) {
                $username = $username
                    ->append(SafeHtml::fromPlainText(' ('))
                    ->append($title === ''
                        ? $className
                        : SafeHtml::fromView('components.support.user-title', [
                            'cls' => $classNameColored,
                            'title' => $title,
                        ]))
                    ->append(SafeHtml::fromPlainText(')'));
            }

            $username = SafeHtml::fromView('components.support.user-nowrap', [
                'inner' => $bracket
                    ? SafeHtml::fromPlainText('(')->append($username)->append(SafeHtml::fromPlainText(')'))
                    : $username,
            ]);
        } else {
            $username = self::inlineWrap('i', false, SafeHtml::fromPlainText((string) Locale::trans('nexus.user_not_exists')));
            $username = SafeHtml::fromView('components.support.user-nowrap', [
                'inner' => $bracket
                    ? SafeHtml::fromPlainText('(')->append($username)->append(SafeHtml::fromPlainText(')'))
                    : $username,
            ]);
        }

        if (func_num_args() === 1) {
            UserDisplayState::instance()->usernameCache[$id] = $username;
        }

        return $username;
    }

    private static function inlineWrap(string $tag, bool $isRainbow, SafeHtml $inner): SafeHtml
    {
        return SafeHtml::fromView('components.support.user-inline', [
            'tag' => $tag,
            'isRainbow' => $isRainbow,
            'inner' => $inner,
        ]);
    }

    private static function userRepository(): UserRepositoryInterface
    {
        return app(UserRepositoryInterface::class);
    }

    private static function userMetaRepository(): UserMetaRepository
    {
        return app(UserMetaRepository::class);
    }
}
