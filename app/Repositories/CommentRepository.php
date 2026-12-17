<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\CommentType;
use App\Models\Comment;
use App\Models\Offer;
use App\Models\Torrent;
use App\Models\User;
use App\Support\Cache;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CommentRepository
{
    /**
     * @return ?array<int|string, mixed>
     */
    public function getParent(int $parentId, string $type): ?array
    {
        $row = match ($type) {
            'torrent' => Torrent::query()->where('id', $parentId)->select(['name', 'owner'])->first(),
            'offer' => Offer::query()->where('id', $parentId)->select(['name', 'userid as owner'])->first(),
            default => DB::table('requests')->where('id', $parentId)->selectRaw('request as name, userid as owner')->first(),
        };

        if ($row === null) {
            return null;
        }

        return $row instanceof Model ? $row->toArray() : (array) $row;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getLatest(int $limit, int $offset): array
    {
        return DB::table('comments as c')
            ->leftJoin('users as u', 'c.user', '=', 'u.id')
            ->leftJoin('torrents as t', 'c.torrent', '=', 't.id')
            ->leftJoin('offers as o', 'c.offer', '=', 'o.id')
            ->orderByDesc('c.id')
            ->offset($offset)
            ->limit($limit)
            ->selectRaw('c.*, u.username, u.avatar, COALESCE(t.name, o.name) as parent_name, CASE WHEN c.torrent > 0 THEN "torrent" WHEN c.offer > 0 THEN "offer" ELSE NULL END as parent_type, COALESCE(c.torrent, c.offer) as parent_id')
            ->get()
            ->toArray();
    }

    public function countLatest(): int
    {
        return (int) DB::table('comments')->count();
    }

    /**
     * @return ?array<int|string, mixed>
     */
    public function getQuote(int $commentId): ?array
    {
        $row = DB::table('comments')
            ->leftJoin('users', 'comments.user', '=', 'users.id')
            ->where('comments.id', $commentId)
            ->select('comments.text', 'users.username')
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * @return ?array<int|string, mixed>
     */
    public function getForEdit(int $commentId, string $type): ?array
    {
        $query = DB::table('comments as c');

        if ($type == 'torrent') {
            $query = $query->join('torrents as t', 'c.torrent', '=', 't.id')
                ->where('c.id', $commentId)
                ->select('c.*', 't.name', 't.id as parent_id');
        } elseif ($type == 'offer') {
            $query = $query->join('offers as o', 'c.offer', '=', 'o.id')
                ->where('c.id', $commentId)
                ->select('c.*', 'o.name', 'o.id as parent_id');
        } else {
            $query = $query->join('requests as r', 'c.request', '=', 'r.id')
                ->where('c.id', $commentId)
                ->select('c.*', 'r.request as name', 'r.id as parent_id');
        }

        $row = $query->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * @return ?array<int|string, mixed>
     */
    public function getForDelete(int $commentId, string $type): ?array
    {
        $row = DB::table('comments')
            ->where('id', $commentId)
            ->selectRaw("{$type} as pid, user") // @phpstan-ignore argument.type
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * @return ?array<int|string, mixed>
     */
    public function getForViewOriginal(int $commentId, string $type): ?array
    {
        $query = DB::table('comments as c');

        if ($type == 'torrent') {
            $query = $query->join('torrents as t', 'c.torrent', '=', 't.id')
                ->where('c.id', $commentId)
                ->select('c.*', 't.name');
        } elseif ($type == 'offer') {
            $query = $query->join('offers as o', 'c.offer', '=', 'o.id')
                ->where('c.id', $commentId)
                ->select('c.*', 'o.name');
        } else {
            $query = $query->join('requests as r', 'c.request', '=', 'r.id')
                ->where('c.id', $commentId)
                ->select('c.*', 'r.request as name');
        }

        $row = $query->first();

        return $row === null ? null : (array) $row;
    }

    public function getCommentPmSetting(int $userId): bool
    {
        return (bool) User::query()->where('id', $userId)->value('commentpm');
    }

    /**
     * Store a comment from the API CommentController.
     *
     * @param  array<string, mixed>  $data
     */
    public function store(array $data, ?User $user): Comment
    {
        $userId = max(0, (int) ($user->id ?? 0));
        $type = (string) ($data['type'] ?? '');
        $text = (string) ($data['text'] ?? '');

        $typeMap = Comment::TYPE_MAPS[$type] ?? null;
        $parentId = 0;
        if ($typeMap !== null) {
            $parentId = max(0, (int) ($data[$typeMap['foreign_key']] ?? 0));
        }

        $comment = new Comment;
        $comment->user = $userId;
        $comment->added = Carbon::now();
        $comment->text = $text;
        $comment->ori_text = (string) ($data['ori_text'] ?? $text);
        $comment->anonymous = (bool) ($data['anonymous'] ?? false);

        if ($typeMap !== null) {
            $comment->{$typeMap['foreign_key']} = $parentId;
        }

        DB::transaction(function () use ($comment, $type, $parentId, $userId) {
            $comment->save();

            if ($type === 'torrent' && $parentId > 0) {
                Torrent::query()->where('id', $parentId)->increment('comments');
            } elseif ($type === 'offer' && $parentId > 0) {
                Offer::query()->where('id', $parentId)->increment('comments');
            }

            User::query()->where('id', $userId)->update(['last_comment' => Carbon::now()]);
        });

        if ($typeMap !== null && $parentId > 0) {
            // Invalidate from the single write path — the API channel used
            // to skip this, so cards served the previous comment for the
            // key's full TTL.
            Cache::forgetWithLocales($type.'_'.$parentId.'_last_comment_content');
        }

        return $comment;
    }

    /**
     * Fetch a paginated list of comments for the given parent and type.
     *
     * @return LengthAwarePaginator<int, Comment>
     */
    public function getList(Request $request, User $user)
    {
        $type = $request->input('type', CommentType::TORRENT->value);
        $parentId = (int) $request->input('parent_id', 0);

        $query = Comment::query()->with(['create_user', 'update_user']);

        $typeMap = Comment::TYPE_MAPS[$type] ?? null;
        if ($typeMap !== null) {
            foreach (Comment::TYPE_MAPS as $key => $value) {
                if ($type === $key) {
                    $query->where($value['foreign_key'], $parentId);
                } else {
                    $query->where($value['foreign_key'], 0);
                }
            }
        } else {
            $query->where('torrent', 0)->where('offer', 0);
        }

        return $query->orderBy('id', 'desc')->paginate((int) $request->input('per_page', 20));
    }

    public function create(int $parentId, string $type, string $text, int $userId): int
    {
        return DB::transaction(function () use ($parentId, $type, $text, $userId) {
            $now = Carbon::now();

            if ($type == 'torrent') {
                $comment = Comment::create([
                    'user' => $userId,
                    'torrent' => $parentId,
                    'added' => $now,
                    'text' => $text,
                    'ori_text' => $text,
                ]);
                Torrent::query()->where('id', $parentId)->increment('comments');
            } elseif ($type == 'offer') {
                $comment = Comment::create([
                    'user' => $userId,
                    'offer' => $parentId,
                    'added' => $now,
                    'text' => $text,
                    'ori_text' => $text,
                ]);
                Offer::query()->where('id', $parentId)->increment('comments');
            } else {
                $id = (int) DB::table('comments')->insertGetId([
                    'user' => $userId,
                    'request' => $parentId,
                    'added' => $now->toDateTimeString(),
                    'text' => $text,
                    'ori_text' => $text,
                ]);
                DB::table('requests')->where('id', $parentId)->increment('comments');
                $comment = (object) ['id' => $id];
            }

            User::query()->where('id', $userId)->update(['last_comment' => $now]);

            return (int) $comment->id;
        });
    }

    public function update(int $commentId, string $text, int $editedBy): void
    {
        Comment::query()->where('id', $commentId)->update([
            'text' => $text,
            'editdate' => Carbon::now(),
            'editedby' => $editedBy,
        ]);
    }

    public function delete(int $commentId, string $type, int $parentId): bool
    {
        return (bool) DB::transaction(function () use ($commentId, $type, $parentId) {
            $deleted = Comment::query()->where('id', $commentId)->delete();

            if ($deleted) {
                if ($type == 'torrent') {
                    Torrent::query()->where('id', $parentId)->update(['comments' => DB::raw('GREATEST(CAST(comments AS SIGNED) - 1, 0)')]);
                } elseif ($type == 'offer') {
                    Offer::query()->where('id', $parentId)->update(['comments' => DB::raw('GREATEST(CAST(comments AS SIGNED) - 1, 0)')]);
                } else {
                    DB::table('requests')->where('id', $parentId)->update(['comments' => DB::raw('GREATEST(CAST(comments AS SIGNED) - 1, 0)')]);
                }
            }

            return $deleted;
        });
    }

    /**
     * @param  array<string>  $columns
     */
    public function findById(int $id, array $columns = ['*']): ?Comment
    {
        return Comment::query()->find($id, $columns);
    }

    /**
     * @param  array<int>  $offerIds
     */
    public function deleteForOffers(array $offerIds): int
    {
        return Comment::query()->whereIn('offer', $offerIds)->delete();
    }

    /**
     * Comment counts grouped by torrent for the batch refresh job.
     *
     * @param  array<int, int>  $torrentIds
     * @return Collection<int, array{torrent: int, c: int}>
     */
    public function countByTorrent(array $torrentIds): Collection
    {
        /** @var Collection<int, array{torrent: int, c: int}> */
        return Comment::query()
            ->toBase()
            ->selectRaw('torrent, COUNT(*) AS c')
            ->whereIn('torrent', $torrentIds)
            ->groupBy(['torrent'])
            ->get()
            ->map(fn ($row) => (array) $row);
    }
}
