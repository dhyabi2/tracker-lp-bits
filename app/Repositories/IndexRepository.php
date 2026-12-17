<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\PeerSeeder;
use App\Enums\TorrentVisible;
use App\Enums\UserClass as UserClassEnum;
use App\Enums\UserGender;
use App\Enums\UserPrivacy;
use App\Enums\UserStatus;
use App\Models\News;
use App\Models\Peer;
use App\Models\Poll;
use App\Models\PollAnswer;
use App\Models\Post;
use App\Models\Torrent;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class IndexRepository
{
    /**
     * Fetch the latest visible torrents with their category.
     *
     * @return Collection<int, Torrent>
     */
    public function getLatestTorrents(int $limit = 9): Collection
    {
        return Cache::remember(
            $this->cacheKey('latest_torrents', [(string) $limit]),
            300,
            function () use ($limit) {
                return Torrent::with('basic_category')
                    ->where('visible', TorrentVisible::YES->value)
                    ->orderByDesc('id')
                    ->limit($limit)
                    ->get();
            }
        );
    }

    /**
     * @param  array<int, string>  $parts
     */
    private function cacheKey(string $name, array $parts): string
    {
        return 'index_repo:'.$name.':'.implode(':', $parts);
    }

    /**
     * Fetch top uploaders ordered by uploaded torrent count.
     *
     * @return Collection<int, User>
     */
    public function getTopUploaders(int $limit = 10, ?int $days = null): Collection
    {
        $cacheKey = $this->cacheKey('top_uploaders', [(string) $limit, $days === null ? 'all' : (string) $days]);

        return Cache::remember($cacheKey, 300, function () use ($limit, $days) {
            $query = User::query()
                ->whereHas('torrents', function ($query) use ($days) {
                    if ($days !== null) {
                        $query->where('added', '>=', Carbon::today()->subDays($days));
                    }
                })
                ->withCount(['torrents as count' => function ($query) use ($days) {
                    if ($days !== null) {
                        $query->where('added', '>=', Carbon::today()->subDays($days));
                    }
                }])
                ->orderByDesc('count')
                ->take($limit);

            return $query->get(['id', 'username']);
        });
    }

    /**
     * Users active in the last 24h for the index "Active users today" panel.
     * Strong-privacy (anonymous) and disabled accounts are never listed.
     *
     * @return array{count: int, ids: array<int>}
     */
    public function getTodayActiveUsers(int $limit = 300): array
    {
        return Cache::remember($this->cacheKey('today_active_users', [(string) $limit]), 300, function () use ($limit) {
            $cutoff = Carbon::now()->subDay();

            $query = User::query()
                ->where('last_access', '>=', $cutoff)
                ->where('enabled', true)
                ->where('privacy', '!=', UserPrivacy::STRONG->value);

            $ids = (clone $query)
                ->orderByDesc('class')
                ->orderBy('username')
                ->limit($limit)
                ->pluck('id')
                ->all();

            return ['count' => (int) (clone $query)->count(), 'ids' => $ids];
        });
    }

    /** @return  array<int|string, mixed> */
    public function getUserStats(): array
    {
        return Cache::remember($this->cacheKey('user_stats', []), 60, function () {
            $cutoffDay = Carbon::now()->subDay()->format('Y-m-d H:i:s');
            $cutoffWeek = Carbon::now()->subWeek()->format('Y-m-d H:i:s');

            return [
                'registered' => User::count(),
                'unverified' => User::where('status', UserStatus::PENDING->value)->where('enabled', true)->count(),
                'totalonlinetoday' => User::where('last_access', '>=', $cutoffDay)->where('enabled', true)->where('privacy', '!=', UserPrivacy::STRONG->value)->count(),
                'totalonlineweek' => User::where('last_access', '>=', $cutoffWeek)->where('enabled', true)->where('privacy', '!=', UserPrivacy::STRONG->value)->count(),
                'vip' => User::where('class', UserClassEnum::VIP->value)->count(),
                'donated' => User::where('donor', true)->count(),
                'warned' => User::where('warned', true)->count(),
                'disabled' => User::where('enabled', false)->count(),
                'registered_male' => User::where('gender', UserGender::MALE->value)->count(),
                'registered_female' => User::where('gender', UserGender::FEMALE->value)->count(),
            ];
        });
    }

    public function touchLastHome(int $userId): bool
    {
        return (bool) User::query()->where('id', $userId)->update(['last_home' => now()]);
    }

    /** @return  array<int|string, mixed> */
    public function getTorrentStats(): array
    {
        return Cache::remember($this->cacheKey('torrent_stats', []), 60, function () {
            $seeders = Peer::where('seeder', PeerSeeder::YES->value)->count();
            $leechers = Peer::where('seeder', PeerSeeder::NO->value)->count();
            $cutoffQuarterHour = Carbon::now()->subSeconds(900)->format('Y-m-d H:i:s');

            return [
                'torrents' => Torrent::count(),
                'dead' => Torrent::where('visible', TorrentVisible::NO->value)->count(),
                'seeders' => $seeders,
                'leechers' => $leechers,
                'peers' => $seeders + $leechers,
                'ratio' => $leechers == 0 ? 0 : round($seeders / $leechers * 100),
                'activewebusernow' => User::where('last_access', '>=', $cutoffQuarterHour)->count(),
                'activetrackerusernow' => Peer::distinct()->count('userid'),
                'totaltorrentssize' => (int) Torrent::sum('size'),
                'totaluploaded' => (int) User::sum('uploaded'),
                'totaldownloaded' => (int) User::sum('downloaded'),
                'totaldata' => (int) User::sum('uploaded') + (int) User::sum('downloaded'),
            ];
        });
    }

    /** @return  array<int|string, mixed> */
    public function getClassStats(): array
    {
        return Cache::remember($this->cacheKey('class_stats', []), 60, function () {
            return [
                UC_PEASANT => User::where('class', UC_PEASANT)->count(),
                UC_USER => User::where('class', UC_USER)->count(),
                UC_POWER_USER => User::where('class', UC_POWER_USER)->count(),
                UC_ELITE_USER => User::where('class', UC_ELITE_USER)->count(),
                UC_VETERAN_USER => User::where('class', UC_VETERAN_USER)->count(),
                UC_ULTIMATE_USER => User::where('class', UC_ULTIMATE_USER)->count(),
            ];
        });
    }

    /** @return  ?array<int|string, mixed> */
    public function getCurrentPoll(): ?array
    {
        return Cache::remember($this->cacheKey('current_poll', []), 60, function () {
            $poll = Poll::query()->orderByDesc('id')->first();

            return $poll ? $poll->toArray() : null;
        });
    }

    public function hasVoted(int $pollId, int $userId): bool
    {
        return (bool) (int) Cache::remember(
            $this->cacheKey('poll_voted', [(string) $pollId, (string) $userId]),
            60,
            fn () => PollAnswer::where('pollid', $pollId)->where('userid', $userId)->exists()
        );
    }

    public function getUserVote(int $pollId, int $userId): ?int
    {
        $result = Cache::remember(
            $this->cacheKey('poll_user_vote', [(string) $pollId, (string) $userId]),
            60,
            function () use ($pollId, $userId) {
                $selection = PollAnswer::where('pollid', $pollId)->where('userid', $userId)->value('selection');

                return $selection === null ? null : (int) $selection;
            }
        );

        return $result === null ? null : (int) $result;
    }

    public function recordPollVote(int $pollId, int $userId, int $choice): bool
    {
        // insertOrIgnore + the (pollid, userid) unique key: a concurrent
        // duplicate vote loses at the engine level instead of passing a
        // stale hasVoted() check and double-inserting.
        $inserted = PollAnswer::query()->insertOrIgnore([
            'pollid' => $pollId,
            'userid' => $userId,
            'selection' => $choice,
        ]);

        if ($inserted === 0) {
            return false;
        }

        Cache::forget($this->cacheKey('poll_voted', [(string) $pollId, (string) $userId]));
        Cache::forget($this->cacheKey('poll_user_vote', [(string) $pollId, (string) $userId]));
        PollRepository::clearPollResultCaches($pollId);

        return true;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getPollResults(int $pollId): array
    {
        return Cache::remember(
            $this->cacheKey('poll_results', [(string) $pollId]),
            300,
            function () use ($pollId) {
                $counts = PollAnswer::where('pollid', $pollId)
                    ->where('selection', '<=', Poll::MAX_OPTION_INDEX)
                    ->selectRaw('selection, count(*) as cnt')
                    ->groupBy('selection')
                    ->pluck('cnt', 'selection')
                    ->map(fn ($cnt) => (int) $cnt)
                    ->all();

                $poll = Poll::find($pollId);
                $items = [];
                for ($i = 0; $i <= Poll::MAX_OPTION_INDEX; $i++) {
                    $option = $poll ? $poll->getAttribute("option{$i}") : '';
                    if ($option) {
                        $items[] = [
                            'count' => $counts[$i] ?? 0,
                            'option' => (string) $option,
                            'index' => $i,
                        ];
                    }
                }

                usort($items, function ($a, $b) {
                    if ($a['count'] > $b['count']) {
                        return -1;
                    }
                    if ($a['count'] < $b['count']) {
                        return 1;
                    }

                    return 0;
                });

                return $items;
            }
        );
    }

    public function forgetLatestNews(int $limit): void
    {
        Cache::forget($this->cacheKey('latest_news', [(string) $limit]));
    }

    public function forgetStats(): void
    {
        Cache::forget($this->cacheKey('user_stats', []));
        Cache::forget($this->cacheKey('torrent_stats', []));
        Cache::forget($this->cacheKey('class_stats', []));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getLatestNews(int $limit): array
    {
        return Cache::remember(
            $this->cacheKey('latest_news', [(string) $limit]),
            300,
            function () use ($limit) {
                return News::query()
                    ->orderByDesc('added')
                    ->limit($limit)
                    ->get()
                    ->map(fn ($news) => $news->toArray())
                    ->all();
            }
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getLatestForumPosts(int $limit, int $minClassRead): array
    {
        return Cache::remember(
            $this->cacheKey('latest_forum_posts', [(string) $limit, (string) $minClassRead]),
            60,
            function () use ($limit, $minClassRead) {
                return Post::query()
                    ->join('topics', 'posts.topicid', '=', 'topics.id')
                    ->join('forums', 'topics.forumid', '=', 'forums.id')
                    ->where('forums.minclassread', '<=', $minClassRead)
                    ->orderByDesc('posts.id')
                    ->limit($limit)
                    ->get([
                        'posts.id as pid',
                        'posts.userid as userpost',
                        'posts.added',
                        'topics.id as tid',
                        'topics.subject',
                        'topics.forumid',
                        'topics.views',
                        'forums.name',
                    ])
                    ->toArray();
            }
        );
    }
}
