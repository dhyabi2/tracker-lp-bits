<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\InfoRepositoryInterface;
use App\Enums\FaqType;
use App\Models\Faq;
use App\Models\Language;
use App\Models\User;
use App\Support\Cache;
use App\Support\Email;
use App\Support\Html\SafeHtml;
use App\Support\Pagination;
use App\Support\Settings;
use App\Support\Url;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Facades\DB;

final class InfoRepository implements InfoRepositoryInterface
{
    /**
     * @return array<string, mixed>
     */
    public function aboutNexus(): array
    {
        $siteName = (string) Settings::get('basic.SITENAME', '');

        return [
            'languages' => Language::query()
                ->orderBy('trans_state')
                ->get(['flagpic', 'lang_name', 'trans_state'])
                ->toArray(),
            'stylesheets' => DB::table('stylesheets')
                ->orderBy('id')
                ->get(['name', 'designer', 'comment'])
                ->map(fn ($row) => (array) $row)
                ->all(),
            'siteName' => $siteName,
            'captions' => [
                'version' => (string) (__('aboutnexus.text_version')),
                'nexus' => (__('aboutnexus.text_nexus')).PROJECTNAME,
                'authorization' => (string) (__('aboutnexus.text_authorization')),
                'translation' => (string) (__('aboutnexus.text_translation')),
                'stylesheet' => (__('aboutnexus.text_stylesheet')).PROJECTNAME,
                'contact' => (__('aboutnexus.text_contact')).PROJECTNAME,
            ],
            'notes' => [
                'version' => SafeHtml::fromPlainText(sprintf(__('aboutnexus.text_version_note'), $siteName, PROJECTNAME)),
                'nexus' => view('components.aboutnexus.nexus', ['projectName' => PROJECTNAME]),
                'authorization' => view('components.aboutnexus.authorization', ['projectName' => PROJECTNAME]),
                'translation' => view('components.aboutnexus.translation', ['projectName' => PROJECTNAME]),
                'stylesheet' => view('components.aboutnexus.stylesheet', ['projectName' => PROJECTNAME, 'siteName' => $siteName]),
                'contact' => SafeHtml::fromPlainText(__('aboutnexus.text_contact_note')),
            ],
        ];
    }

    public function resolveRuleLangId(int $langId): int
    {
        $hasRules = Language::query()->where('id', $langId)->value('rule_lang');

        if (! $hasRules) {
            return 6;
        }

        return $langId;
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function faqCategories(int $langId): array
    {
        $faqCategories = [];

        $categories = Faq::query()
            ->where('type', FaqType::CATEG->value)
            ->where('lang_id', $langId)
            ->orderBy('order')
            ->get(['question', 'flag', 'link_id']);

        foreach ($categories as $category) {
            $linkId = (string) $category->link_id;
            $faqCategories[$linkId] = [
                'title' => $category->question,
                'flag' => $category->flag,
                'link_id' => $category->link_id,
            ];
        }

        $items = Faq::query()
            ->where('type', FaqType::ITEM->value)
            ->where('lang_id', $langId)
            ->get(['id', 'question', 'answer', 'flag', 'categ', 'link_id']);

        foreach ($items as $item) {
            $categLinkId = (string) $item->categ;
            $itemId = (int) $item->id;
            $faqCategories[$categLinkId]['items'][$itemId] = [
                'question' => $item->question,
                'answer' => $item->answer,
                'flag' => $item->flag,
                'link_id' => $item->link_id,
            ];
        }

        return $faqCategories;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function rules(int $langId): array
    {
        return DB::table('rules')
            ->where('lang_id', $langId)
            ->orderBy('id')
            ->get(['title', 'text'])
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function donationPageData(): array
    {
        $enabled = Settings::get('main.donation', 'no') === 'yes';
        $paypal = Email::sanitizeForDisplay((string) Settings::get('main.PAYPALACCOUNT', ''));
        $showPaypal = $paypal !== '' && Email::isWellFormed($paypal);

        $accountantId = (int) Settings::get('main.ACCOUNTANTID', 1);

        $crypto = [];
        foreach (['BITCOINADDRESS' => 'BTC', 'ETHEREUMADDRESS' => 'ETH', 'USDTADDRESS' => 'USDT (BEP20)', 'NANOADDRESS' => 'XNO'] as $key => $coin) {
            $address = trim((string) Settings::get('main.'.$key, ''));
            if ($address !== '') {
                $crypto[] = [
                    'coin' => $coin,
                    'address' => $address,
                    'qr' => self::cryptoQr($key, $address),
                ];
            }
        }

        return [
            'enabled' => $enabled,
            'paypal' => $paypal,
            'showPaypal' => $showPaypal,
            'crypto' => $crypto,
            'showAny' => $showPaypal || $crypto !== [],
            'accountantId' => $accountantId,
            'baseUrl' => Url::schemeAndHost(false),
        ];
    }

    private static function cryptoQr(string $key, string $address): string
    {
        $payload = match ($key) {
            'BITCOINADDRESS' => 'bitcoin:'.$address,
            'ETHEREUMADDRESS' => 'ethereum:'.$address,
            'NANOADDRESS' => 'nano:'.$address,
            default => $address,
        };

        return (new QRCode(new QROptions([
            'outputType' => QROutputInterface::MARKUP_SVG,
            'outputBase64' => true,
            'eccLevel' => EccLevel::M,
        ])))->render($payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function getUserHistoryPosts(int $userId, int $userClass, int $perpage, string $phpSelf): array
    {
        $postcount = (int) DB::table('posts as p')
            ->leftJoin('topics as t', 'p.topicid', '=', 't.id')
            ->leftJoin('forums as f', 't.forumid', '=', 'f.id')
            ->where('p.userid', $userId)
            ->where('f.minclassread', '<=', $userClass)
            ->distinct()
            ->count('p.id');

        [$pagertop, $pagerbottom, , $offset, $perpage, , $pager] = Pagination::pager($perpage, $postcount, $phpSelf."?action=viewposts&id=$userId&");

        $posts = DB::table('posts as p')
            ->leftJoin('topics as t', 'p.topicid', '=', 't.id')
            ->leftJoin('forums as f', 't.forumid', '=', 'f.id')
            ->leftJoin('readposts as r', function ($join) {
                $join->on('p.topicid', '=', 'r.topicid')->on('p.userid', '=', 'r.userid');
            })
            ->where('p.userid', $userId)
            ->where('f.minclassread', '<=', $userClass)
            ->orderByDesc('p.id')
            ->offset($offset)
            ->limit($perpage)
            ->get(['f.id AS f_id', 'f.name', 't.id AS t_id', 't.subject', 't.lastpost', 'r.lastpostread', 'p.*'])
            ->map(fn ($row) => (array) $row)
            ->all();

        $editorIds = array_filter(array_unique(array_column($posts, 'editedby')));
        $editorNames = ! empty($editorIds)
            ? User::query()->whereIn('id', $editorIds)->pluck('username', 'id')->all()
            : [];

        return [
            'postcount' => $postcount,
            'pagertop' => $pagertop,
            'pagerbottom' => $pagerbottom,
            'pager' => $pager,
            'perpage' => $perpage,
            'posts' => $posts,
            'editorNames' => $editorNames,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getUserHistoryComments(int $userId, int $perpage, string $phpSelf): array
    {
        $commentcount = (int) DB::table('comments as c')
            ->leftJoin('torrents as t', 'c.torrent', '=', 't.id')
            ->where('c.user', $userId)
            ->count();

        [$pagertop, $pagerbottom, , $offset, $perpage, , $pager] = Pagination::pager($perpage, $commentcount, $phpSelf."?action=viewcomments&id=$userId&");

        $comments = DB::table('comments as c')
            ->leftJoin('torrents as t', 'c.torrent', '=', 't.id')
            ->where('c.user', $userId)
            ->orderByDesc('c.id')
            ->offset($offset)
            ->limit($perpage)
            ->get(['t.name', 'c.torrent AS t_id', 'c.id', 'c.added', 'c.text'])
            ->map(fn ($row) => (array) $row)
            ->all();

        $torrentIds = array_filter(array_unique(array_column($comments, 't_id')));
        $countsBefore = [];
        if (! empty($comments)) {
            $commentIds = array_column($comments, 'id');
            $counts = DB::table('comments as c1')
                ->leftJoin('comments as c2', function ($join) {
                    $join->on('c1.torrent', '=', 'c2.torrent')
                        ->on('c2.id', '<', 'c1.id');
                })
                ->whereIn('c1.id', $commentIds)
                ->groupBy('c1.id')
                ->selectRaw('c1.id as comment_id, COUNT(c2.id) as count_before')
                ->pluck('count_before', 'comment_id')
                ->all();
            foreach ($counts as $commentId => $count) {
                $countsBefore[(int) $commentId] = (int) $count;
            }
        }

        return [
            'commentcount' => $commentcount,
            'pagertop' => $pagertop,
            'pagerbottom' => $pagerbottom,
            'pager' => $pager,
            'perpage' => $perpage,
            'comments' => $comments,
            'commentPageMap' => $countsBefore,
        ];
    }

    /**
     * @return array{faqCateg: array<string, mixed>, faqOrphaned: array<string, mixed>}
     */
    public function faqManageData(): array
    {
        $categRows = DB::table('faq')
            ->leftJoin('language', 'faq.lang_id', '=', 'language.id')
            ->where('faq.type', FaqType::CATEG->value)
            ->orderBy('language.lang_name')
            ->orderBy('faq.order')
            ->get(['faq.id', 'faq.link_id', 'faq.lang_id', 'language.lang_name', 'faq.question', 'faq.flag', 'faq.order']);

        $faqCateg = [];
        foreach ($categRows as $row) {
            $arr = (array) $row;
            $faqCateg[$arr['lang_id']][$arr['link_id']] = [
                'title' => $arr['question'],
                'flag' => $arr['flag'],
                'order' => $arr['order'],
                'id' => $arr['id'],
                'lang_name' => $arr['lang_name'],
                'items' => $faqCateg[$arr['lang_id']][$arr['link_id']]['items'] ?? [],
            ];
        }

        $itemRows = DB::table('faq')
            ->where('type', FaqType::ITEM->value)
            ->orderBy('order')
            ->get(['id', 'question', 'lang_id', 'flag', 'categ', 'order']);

        foreach ($itemRows as $row) {
            $arr = (array) $row;
            $faqCateg[$arr['lang_id']][$arr['categ']]['items'][$arr['id']] = [
                'question' => $arr['question'],
                'flag' => $arr['flag'],
                'order' => $arr['order'],
            ];
        }

        $faqOrphaned = [];
        foreach ($faqCateg as $lang => $temp2) {
            foreach ($temp2 as $id => $temp) {
                if (! array_key_exists('title', $temp)) {
                    foreach ($temp['items'] as $id2 => $tempItem) {
                        $faqOrphaned[$lang][$id2] = $tempItem;
                    }
                    unset($faqCateg[$lang][$id]);
                }
            }
        }

        return [
            'faqCateg' => $faqCateg,
            'faqOrphaned' => $faqOrphaned,
        ];
    }

    /**
     * @param  array<int|string, int>  $order
     */
    public function reorderFaq(array $order): void
    {
        foreach ($order as $id => $position) {
            DB::table('faq')->where('id', (int) $id)->update(['order' => (int) $position]);
        }
        Cache::forgetWithLocales('faq');
    }

    /** @param  array<string, mixed>  $data */
    public function updateFaq(int $id, array $data): void
    {
        DB::table('faq')->where('id', $id)->update($data);
        Cache::forgetWithLocales('faq');
    }

    public function deleteFaq(int $id): void
    {
        DB::table('faq')->where('id', $id)->delete();
        Cache::forgetWithLocales('faq');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getFaqById(int $id): ?array
    {
        $arr = (array) DB::table('faq')->where('id', $id)->first();

        return empty($arr) ? null : $arr;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getFaqCategoriesByLang(int $langId): array
    {
        return DB::table('faq')
            ->where('type', FaqType::CATEG->value)
            ->where('lang_id', $langId)
            ->orderBy('order')
            ->get(['id', 'question', 'link_id'])
            ->map(fn ($r) => (array) $r)
            ->all();
    }

    public function getLanguageName(int $langId): string
    {
        return (string) (DB::table('language')->where('id', $langId)->value('lang_name') ?? '');
    }

    /**
     * @return array{maxorder: int, maxlinkid: int}
     */
    public function getFaqMaxOrderAndLinkId(string $type, int $langId): array
    {
        $maxRow = (array) DB::table('faq')
            ->where('type', FaqType::fromStringSafe($type)->value)
            ->where('lang_id', $langId)
            ->selectRaw('MAX(`order`) AS maxorder, MAX(`link_id`) AS maxlinkid')
            ->first();

        return [
            'maxorder' => (int) ($maxRow['maxorder'] ?? 0),
            'maxlinkid' => (int) ($maxRow['maxlinkid'] ?? 0),
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function insertFaq(array $data): void
    {
        DB::table('faq')->insert($data);
        Cache::forgetWithLocales('faq');
    }
}
