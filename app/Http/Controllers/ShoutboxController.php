<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Contracts\Repositories\ShoutboxRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Enums\UserFontsize;
use App\Enums\UserTheme;
use App\Services\ShoutboxService;
use App\Support\AssetAppender;
use App\Support\NotificationFeed;
use App\Support\Shoutbox;
use App\Support\SseEventId;
use App\Support\SseWriter;
use App\Support\UserDisplay;
use App\ViewModels\ShoutboxHistoryPageViewModel;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ShoutboxController extends BasePageController
{
    public function __construct(
        private readonly ShoutboxRepositoryInterface $repository,
        private readonly ActorContext $actorContext,
        private readonly NotificationFeed $notificationFeed,
        private readonly SseWriter $sseWriter,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function index(Request $request): array
    {
        return $this->success($this->repository->history($request));
    }

    public function shoutboxPost(Request $request, ShoutboxService $shoutboxService): RedirectResponse
    {
        $text = trim((string) $request->input('shbox_text', $request->input('text', '')));
        if ($text !== '' && mb_strlen($text) <= Shoutbox::MAX_MESSAGE_LENGTH) {
            $shoutboxService->postMessage($this->actorContext, $text);
        }

        return back();
    }

    public function shoutbox(Request $request): Response
    {
        $actor = $this->actorContext;
        $currentUser = $actor->toLegacyArray();
        $currentUserId = $actor->id;

        $isAjax = ! empty($request->input('ajax'));
        $where = 'shoutbox';
        $refresh = (int) ($currentUser['sbrefresh'] ?? 120);
        $limit = (int) ($currentUser['sbnum'] ?? 70);

        $lastId = $this->repository->maxId();
        $rows = $this->repository->listLatest($limit);

        $shoutIds = array_values($rows->pluck('id')->map(fn ($id) => (int) $id)->all());
        $reactionData = Shoutbox::prefetchReactions($shoutIds, $currentUserId);

        $userIds = array_filter(array_unique($rows->pluck('userid')->map(fn ($id) => (int) $id)->all()));
        UserDisplay::preload(array_values($userIds));

        $isStaff = $actor->can(PermissionEnum::SB_MANAGE);
        $items = Shoutbox::decorateRows($rows, $currentUser, $currentUserId, $isStaff, $reactionData);

        $content = view('shoutbox.index', [
            'isAjax' => $isAjax,
            'where' => $where,
            'refresh' => $refresh,
            'lastId' => $lastId,
            'items' => $items,
            'shoutCsrf' => Shoutbox::csrfToken($currentUserId),
            'theme' => UserTheme::fromStringSafe(is_string($currentUser['theme'] ?? null) ? $currentUser['theme'] : null)->value,
            'fontSize' => UserFontsize::fromMixed($currentUser['fontsize'] ?? null)->stringValue(),
        ])->render();

        return response($content, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public function shoutboxHistory(Request $request): View|RedirectResponse
    {
        $result = $this->repository->history($request);

        $currentUser = $this->actorContext->toLegacyArray();
        $currentUserId = (int) ($this->actorContext->id);
        $rows = (array) ($result['data'] ?? []);
        $shoutIds = array_map(fn ($r) => (int) ($r['id'] ?? 0), $rows);
        $userIds = array_filter(array_unique(array_map(fn ($r) => (int) ($r['userid'] ?? 0), $rows)));

        UserDisplay::preload(array_values($userIds));

        $isStaff = Permission::can(PermissionEnum::SB_MANAGE);
        $reactionData = Shoutbox::prefetchReactions(array_values($shoutIds), $currentUserId);
        $filters = (array) ($result['filters'] ?? []);
        $perPage = (int) ($result['per_page'] ?? 50);
        $total = (int) ($result['total'] ?? 0);
        $totalPages = $perPage > 0 ? (int) ceil($total / $perPage) : 0;
        $page = (int) ($result['page'] ?? 1);
        $paginationBase = $totalPages > 1
            ? '/web/shoutbox_history?'.http_build_query(array_filter($filters, fn ($v) => $v !== '')).'&page='
            : '';

        $items = Shoutbox::decorateRows($rows, $currentUser, $currentUserId, $isStaff, $reactionData);
        $prevDayLabel = null;
        foreach ($items as &$item) {
            $ts = (int) ($item['ts'] ?? 0);
            $carbon = $ts > 0 ? Carbon::createFromTimestamp($ts, date_default_timezone_get()) : null;
            $item['clock'] = $carbon !== null ? $carbon->format('H:i') : '';
            $item['dayLabel'] = $carbon !== null ? $carbon->translatedFormat('j F') : '';
            $item['newDay'] = $item['dayLabel'] !== $prevDayLabel;
            $prevDayLabel = $item['dayLabel'];
        }
        unset($item);

        $windowed = [];
        for ($i = 1; $i <= $totalPages; $i++) {
            if ($i === 1 || $i === $totalPages || abs($i - $page) <= 2) {
                $windowed[] = $i;
            }
        }
        $pages = [];
        $prevPage = 0;
        foreach ($windowed as $n) {
            if ($prevPage > 0 && $n - $prevPage > 1) {
                $pages[] = '…';
            }
            $pages[] = $n;
            $prevPage = $n;
        }

        AssetAppender::css('styles/shoutbox.css', 'header', true);

        return $this->renderPage($request, 'shoutbox_history', true, [
            'vm' => ShoutboxHistoryPageViewModel::fromPageData([
                'items' => $items,
                'page' => $page,
                'totalPages' => $totalPages,
                'total' => $total,
                'pages' => $pages,
                'paginationBase' => $paginationBase,
                'filters' => $filters,
                'csrfToken' => Shoutbox::csrfToken($currentUserId),
            ])]);
    }

    public function shoutboxSse(Request $request): SymfonyResponse
    {
        if ($this->actorContext->isGuest()) {
            return new SymfonyResponse('', 403);
        }

        $type = (string) $request->input('type', 'shoutbox');
        $isNotifications = $type === 'notifications';
        $lastId = (int) ($request->header('Last-Event-ID') ?: $request->input('last_id', 0));
        $feedCursors = SseEventId::applyTo(
            (string) ($request->header('Last-Event-ID') ?? ''),
            [
                'pm' => (int) $request->input('last_pm_id', 0),
                'shout' => (int) $request->input('last_shout_id', 0),
                'comment' => (int) $request->input('last_comment_id', 0),
                'topic_reply' => (int) $request->input('last_reply_id', 0),
                'staff' => (int) $request->input('last_staff_id', 0),
            ]
        );
        $userId = (int) ($this->actorContext->id);

        // Bounded stream lifetime: the client reconnects after the loop
        // ends and resumes via Last-Event-ID/cursor params.
        $maxLoops = max(1, min(30, (int) $request->input('loops', 30)));
        $interval = max(0, min(2, (int) $request->input('interval', 2)));
        $ttl = $maxLoops * ($interval + 1) + 10;
        $maxStreams = 30;
        $globalKey = 'shoutbox_sse_global';
        $lockKey = 'sse:'.$type.':'.$userId;

        // Admission control must run before StreamedResponse: once the
        // callback starts the status line is committed and a refusal
        // could no longer carry a real HTTP status.
        try {
            $redis = Redis::connection()->client();
            $active = (int) $redis->incr($globalKey);
            if ($active < 1) {
                // The key lapsed while displaced streams still held
                // slots — their later decr() drove the count negative.
                // Snap back so the admission bound keeps working.
                $redis->set($globalKey, 1);
                $active = 1;
            }
            // Refresh the expiry on every admission — a long-lived
            // stream would otherwise let the key lapse while it still
            // holds a slot.
            $redis->expire($globalKey, $ttl + 60);
            if ($active > $maxStreams) {
                try {
                    $redis->decr($globalKey);
                } catch (\Throwable) {
                }
                $this->sseCount('rejected', 'limit');

                return new SymfonyResponse('', 503);
            }

            // Latest-wins slot: a fresh stream from the same user
            // supersedes the previous one — otherwise a quick navigation
            // would keep getting rejected until the displaced loop notices
            // the client abort, which behind a proxy can take the whole
            // bounded lifetime. The displaced stream sees its token
            // overwritten, exits at the next iteration and its
            // owner-checked release no-ops on the stolen key.
            $streamToken = Str::random(32);
            $redis->setex($lockKey, $ttl, $streamToken);
        } catch (\Throwable) {
            // Fail closed: without Redis there is no counter/slot, so
            // allowing the stream would silently remove the bound.
            return new SymfonyResponse('', 503);
        }
        $this->sseCount('connects', $isNotifications ? 'notifications' : 'shoutbox');

        $owns = function () use ($redis, $lockKey, $streamToken): bool {
            try {
                return $redis->get($lockKey) === $streamToken;
            } catch (\Throwable) {
                // Transient Redis failure: keep streaming — the global
                // bound was enforced at admission and the loop is bounded.
                return true;
            }
        };

        $released = false;
        $release = function () use (&$released, $redis, $globalKey, $lockKey, $streamToken) {
            if ($released) {
                return;
            }
            $released = true;
            try {
                // Owner-checked delete: a displaced stream must not
                // remove the slot the newer stream now owns.
                $redis->eval(
                    'if redis.call("get", KEYS[1]) == ARGV[1] then return redis.call("del", KEYS[1]) else return 0 end',
                    [$lockKey, $streamToken],
                    1
                );
            } catch (\Throwable) {
            }
            try {
                $redis->decr($globalKey);
            } catch (\Throwable) {
            }
        };
        // Safety net for hard fatals where finally{} never runs.
        register_shutdown_function($release);

        $callback = function () use ($lastId, $feedCursors, $userId, $maxLoops, $interval, $isNotifications, $release, $owns) {
            @ini_set('zlib.output_compression', 'Off');
            if (PHP_SAPI !== 'cli') {
                // Drop pre-existing output buffers so frames flush in real
                // time under php-fpm. CLI SAPI covers both PHPUnit
                // (streamedContent() captures output in its own buffer —
                // clearing it would break the capture).
                while (ob_get_level()) {
                    ob_end_clean();
                }
            }
            ob_implicit_flush(true);
            set_time_limit(0);
            ignore_user_abort(true);

            try {
                if ($isNotifications) {
                    $this->runNotificationLoop($userId, $feedCursors, $maxLoops, $interval, $owns);
                } else {
                    $this->runShoutLoop($lastId, $maxLoops, $interval, $owns);
                }
            } catch (\Throwable $e) {
                // Headers and the first frames are already on the wire —
                // letting the exception escape would make Laravel try to
                // send an error response and die on "headers already sent".
                logger()->warning('shoutbox_sse stream aborted', ['error' => $e->getMessage(), 'type' => $isNotifications ? 'notifications' : 'shoutbox']);
            } finally {
                $release();
            }
        };

        return new StreamedResponse($callback, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * @param  callable(): bool  $owns
     */
    private function runShoutLoop(int $lastId, int $maxLoops, int $interval, callable $owns): void
    {
        $buildQuery = fn (int $lastId) => $this->repository->newAfterIdQuery($lastId);
        $query = $buildQuery($lastId);

        for ($i = 0; $i < $maxLoops; $i++) {
            if (connection_aborted() || ! $owns()) {
                break;
            }

            $rows = $query->get();
            if (! $rows->isEmpty()) {
                $maxId = (int) $rows->last()->id;
                $this->sseWriter->event('refresh', (string) json_encode(['count' => $rows->count()]), $maxId);
                $this->sseCount('events', 'shoutbox');
                $lastId = $maxId;
                $query = $buildQuery($lastId);
            }

            $this->sseWriter->ping();

            sleep($interval);
        }
    }

    /**
     * @param  array<string, int>  $cursors
     * @param  callable(): bool  $owns
     */
    private function runNotificationLoop(int $userId, array $cursors, int $maxLoops, int $interval, callable $owns): void
    {
        for ($i = 0; $i < $maxLoops; $i++) {
            if (connection_aborted() || ! $owns()) {
                break;
            }

            // Idle ticks cost one primary-key probe; the full joined
            // fetch only runs when a source actually moved.
            if (! $this->notificationFeed->hasNewerThan($userId, $cursors)) {
                $this->sseWriter->ping();
                sleep($interval);

                continue;
            }

            $data = $this->notificationFeed->since($userId, $cursors);
            $cursors = $data['cursors'];

            if ($data['notifications'] !== []) {
                $this->sseWriter->event(
                    'notifications',
                    (string) json_encode($data),
                    SseEventId::encode($cursors)
                );
                $this->sseCount('events', 'notifications');
                $this->sseLag('notifications', $data['notifications']);
            } else {
                $this->sseWriter->ping();
            }

            sleep($interval);
        }
    }

    private function sseCount(string $name, string $label): void
    {
        try {
            Redis::connection()->client()->incr('metrics:sse_'.$name.':'.$label);
        } catch (\Throwable) {
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function sseLag(string $type, array $items): void
    {
        $newest = 0;
        foreach ($items as $item) {
            $newest = max($newest, (int) ($item['timestamp'] ?? 0));
        }
        if ($newest === 0) {
            return;
        }
        try {
            Redis::connection()->client()->set(
                'metrics:sse_lag_seconds:'.$type,
                (string) max(0, time() - $newest)
            );
        } catch (\Throwable) {
        }
    }
}
