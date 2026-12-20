<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\Repositories\SearchBoxRepositoryInterface;
use App\Contracts\Repositories\StyleRepositoryInterface;
use App\Contracts\Repositories\TagRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\UserClass as UserClassEnum;
use App\Http\Requests\SettingsSubmitRequest;
use App\Models\Language;
use App\Models\Setting;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\IndexRepository;
use App\Repositories\LanguageRepository;
use App\Support\Config\SiteConfig;
use App\Support\Html;
use App\Support\Log;
use App\Support\Settings;
use App\Support\Url;
use App\Support\UserDisplay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class SettingsController extends BasePageController
{
    private TagRepositoryInterface $tagRepository;

    private ActorContext $actor;

    private IndexRepository $indexRepository;

    public function __construct(private readonly SearchBoxRepositoryInterface $searchBoxRepository, private readonly StyleRepositoryInterface $styleRepository, private readonly LanguageRepository $languageRepository, TagRepositoryInterface $tagRepository, ActorContext $actor, IndexRepository $indexRepository)
    {
        $this->tagRepository = $tagRepository;
        $this->actor = $actor;
        $this->indexRepository = $indexRepository;
    }

    /** @var array<string, array<int, string>> */
    private array $validConfigs = [
        'basic' => ['SITENAME', 'BASEURL', 'announce_url'],
        'code' => ['mainversion', 'subversion', 'releasedate', 'website'],
        'main' => [
            'site_online', 'max_torrent_size', 'announce_interval', 'annintertwoage', 'annintertwo', 'anninterthreeage', 'anninterthree', 'signup_timeout',
            'minoffervotes', 'offervotetimeout', 'offeruptimeout', 'maxsubsize', 'postsperpage', 'topicsperpage', 'torrentsperpage', 'maxnewsnum',
            'max_dead_torrent_time', 'maxusers', 'torrent_dir', 'iniupload', 'SITEEMAIL', 'ACCOUNTANTID', 'PAYPALACCOUNT', 'BITCOINADDRESS', 'ETHEREUMADDRESS', 'USDTADDRESS', 'NANOADDRESS', 'SLOGAN',
            'icplicense', 'autoclean_interval_one', 'autoclean_interval_two', 'autoclean_interval_three', 'autoclean_interval_four', 'autoclean_interval_five',
            'reportemail', 'invitesystem', 'registration', 'enablenfo',
            'showpolls', 'showstats', 'showlastxtorrents', 'showshoutbox', 'showoffer', 'sptime', 'enablebitbucket',
            'smalldescription', 'altname', 'defaultlang', 'defstylesheet', 'donation', 'browsecat', 'waitsystem',
            'maxdlsystem', 'bitbucket', 'torrentnameprefix', 'showforumstats', 'verification', 'invite_count', 'invite_timeout', 'seeding_leeching_time_calc_start',
            'startsubid', 'logo', 'showlastxforumposts', 'enable_technical_info', 'site_language_enabled', 'show_top_uploader', 'offer_skip_approved_count',
            'upload_deny_approval_deny_count', 'enable_global_search', 'tmp_invite_count', 'complain_enabled',
        ],
        'smtp' => ['smtptype', 'emailnotify', 'smtp_host', 'smtp_port', 'smtp_from', 'smtpaddress', 'smtpport', 'encryption', 'accountname', 'accountpassword'],
        'security' => [
            'securelogin', 'securetracker', 'https_announce_url', 'iv', 'maxip', 'maxloginattempts', 'changeemail', 'cheaterdet', 'nodetect',
            'guest_visit_type', 'guest_visit_value_static_page', 'guest_visit_value_custom_content', 'guest_visit_value_redirect',
            'login_type', 'login_secret_lifetime', 'use_challenge_response_authentication',
        ],
        'authority' => [
            'defaultclass', 'staffmem', 'newsmanage', 'sbmanage', 'pollmanage', 'postmanage',
            'commanage', 'forummanage', 'viewuserlist', 'torrentmanage', 'torrentsticky', 'torrenton_promotion', 'torrent_hr', 'askreseed', 'viewnfo',
            'torrentstructure', 'sendinvite', 'viewhistory', 'topten', 'log', 'confilog', 'userprofile', 'torrenthistory', 'prfmanage', 'cruprfmanage',
            'uploadsub', 'delownsub', 'submanage', 'updateextinfo', 'viewanonymous', 'beanonymous', 'addoffer', 'offermanage', 'upload', 'movetorrent', 'chrmanage', 'viewinvite', 'buyinvite', 'seebanned', 'againstoffer', 'userbar', 'torrent-approval',
            'torrent-delete', 'user-delete', 'user-change-class', 'torrent-set-special-tag', 'torrent-approval-allow-automatic', 'torrent-set-price',
        ],
        'tweak' => ['where', 'iplog1', 'bonus', 'datefounded', 'enablelocation', 'titlekeywords', 'metakeywords', 'metadescription', 'enablesqldebug', 'sqldebug', 'cssdate', 'enabletooltip', 'analyticscode'],
        'bonus' => [
            'donortimes', 'perseeding', 'maxseeding', 'tzero', 'nzero', 'bzero', 'l', 'uploadtorrent', 'starttopic', 'makepost',
            'addcomment', 'pollvote', 'offervote', 'saythanks', 'receivethanks', 'onegbupload', 'fivegbupload',
            'tengbupload', 'ratiolimit', 'dlamountlimit', 'oneinvite', 'customtitle', 'vipstatus', 'bonusgift', 'basictax', 'taxpercentage',
            'attendance_initial', 'attendance_step', 'attendance_max', 'cancel_hr', 'attendance_card',
            'harem_addition', 'hundredgbupload', 'tengbdownload', 'hundredgbdownload', 'official_addition', 'official_tag', 'zero_bonus_tag', 'zero_bonus_factor',
            'one_tmp_invite', 'rainbow_id', 'change_username_card', 'min_size', 'self_enable',
        ],
        'account' => [
            'neverdelete', 'neverdeletepacked', 'deletepacked', 'deleteunpacked', 'deletenotransfer', 'deletenotransfertwo', 'deletepeasant',
            'psdlone', 'psratioone', 'psdltwo', 'psratiotwo', 'psdlthree', 'psratiothree', 'psdlfour', 'psratiofour', 'psdlfive', 'psratiofive', UserClassEnum::PEASANT->value.'_alias',
            UserClassEnum::USER->value.'_alias',
            'putime', 'pudl', UserClassEnum::POWER_USER->value.'_min_seed_points', 'puprratio', 'puderatio', UserClassEnum::POWER_USER->value.'_alias',
            'eutime', 'eudl', UserClassEnum::ELITE_USER->value.'_min_seed_points', 'euprratio', 'euderatio', UserClassEnum::ELITE_USER->value.'_alias',
            'vutime', 'vudl', UserClassEnum::VETERAN_USER->value.'_min_seed_points', 'vuprratio', 'vuderatio', UserClassEnum::VETERAN_USER->value.'_alias',
            'uutime', 'uudl', UserClassEnum::ULTIMATE_USER->value.'_min_seed_points', 'uuprratio', 'uuderatio', UserClassEnum::ULTIMATE_USER->value.'_alias',
            'getInvitesByPromotion', 'destroy_disabled',
        ],
        'torrent' => [
            'prorules', 'randomhalfleech', 'randomfree', 'randomtwoup', 'randomtwoupfree', 'randomtwouphalfdown', 'largesize', 'largepro', 'expirehalfleech',
            'expirefree', 'expiretwoup', 'expiretwoupfree', 'expiretwouphalfleech', 'expirenormal', 'hotdays', 'hotseeder', 'halfleechbecome', 'freebecome',
            'twoupbecome', 'twoupfreebecome', 'twouphalfleechbecome', 'normalbecome', 'uploaderdouble', 'deldeadtorrent', 'randomthirtypercentdown',
            'thirtypercentleechbecome', 'expirethirtypercentleech', 'sticky_first_level_background_color', 'sticky_second_level_background_color',
            'download_support_passkey', 'approval_status_icon_enabled', 'approval_status_none_visible',
            'nfo_view_style_default', 'tax_factor', 'max_price', 'paid_torrent_enabled', 'reward_bonus_options', 'reward_times_limit',
        ],
        'attachment' => ['enableattach', 'classone', 'countone', 'sizeone', 'extone', 'classtwo', 'counttwo', 'sizetwo', 'exttwo', 'classthree', 'countthree', 'sizethree', 'extthree', 'classfour', 'countfour', 'sizefour', 'extfour', 'savedirectory', 'httpdirectory', 'savedirectorytype', 'thumbnailtype', 'thumbquality', 'thumbwidth', 'thumbheight', 'altthumbwidth', 'altthumbheight'],
    ];

    public function settings(Request $request): View|RedirectResponse|Response
    {
        if ($this->actor->isGuest()) {
            return redirect('/web/settings');
        }

        if (UserDisplay::currentClass() < UserClassEnum::SYSOP->value) {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        $action = (string) ($request->query('action') ?? 'showmenu');
        $allowedActions = ['showmenu', 'basicsettings', 'mainsettings', 'smtpsettings', 'securitysettings', 'authoritysettings', 'tweaksettings', 'bonussettings', 'accountsettings', 'torrentsettings', 'attachmentsettings', 'codesettings'];
        if (! in_array($action, $allowedActions, true)) {
            $action = 'showmenu';
        }

        $data = [
            'action' => $action,
            'currentUser' => $this->actor->toLegacyArray(),
            'scriptName' => '/web/settings',
        ];

        $sectionMap = [
            'basicsettings' => 'basic',
            'mainsettings' => 'main',
            'smtpsettings' => 'smtp',
            'securitysettings' => 'security',
            'authoritysettings' => 'authority',
            'tweaksettings' => 'tweak',
            'bonussettings' => 'bonus',
            'accountsettings' => 'account',
            'torrentsettings' => 'torrent',
            'attachmentsettings' => 'attachment',
            'codesettings' => 'code',
        ];

        if (isset($sectionMap[$action])) {
            $section = $sectionMap[$action];
            $data['section'] = $section;
            $data['config'] = Settings::fromDb($section);

            if ($section === 'main') {
                $data['searchboxes'] = $this->searchBoxRepository->listIdName();
                $data['stylesheets'] = $this->styleRepository->listOrderedByName();
                $allSiteLanguages = $this->languageRepository->listSiteLanguages();
                $data['allSiteLanguages'] = $allSiteLanguages;
                $data['allEnabledLangs'] = Language::listEnabled(true);
            }

            if ($section === 'bonus') {
                $data['attendance_continuous'] = (array) ($data['config']['attendance_continuous'] ?? []);
                $tagRep = $this->tagRepository;
                $data['tagRep'] = $tagRep;
            }

            if ($section === 'torrent') {
                $data['nfoViewStyles'] = Torrent::$nfoViewStyles;
                $promotionDefs = [
                    'largepro' => [2, 1],
                    'halfleechbecome' => [1, 5],
                    'freebecome' => [1, 2],
                    'twoupbecome' => [1, 3],
                    'twoupfreebecome' => [1, 4],
                    'twouphalfleechbecome' => [1, 6],
                    'thirtypercentleechbecome' => [1, 7],
                    'normalbecome' => [1, 0],
                ];
                $data['promotionSelects'] = [];
                foreach ($promotionDefs as $name => [$def, $hide]) {
                    $data['promotionSelects'][$name] = Html::promotionSelection((int) ($data['config'][$name] ?? $def), $hide);
                }
            }

            if ($section === 'security') {
                $data['staticPages'] = $this->getStaticPages();
                $data['authority'] = Settings::fromDb('authority');
            }
        }

        return view('settings.index', $data);
    }

    public function settingsSubmit(SettingsSubmitRequest $request): RedirectResponse|Response
    {
        if ($this->actor->isGuest()) {
            return redirect('/web/settings');
        }

        if (UserDisplay::currentClass() < UserClassEnum::SYSOP->value) {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        $action = (string) ($request->post('action') ?? '');
        $sectionActions = ['basicsettings', 'mainsettings', 'smtpsettings', 'securitysettings', 'authoritysettings', 'tweaksettings', 'bonussettings', 'accountsettings', 'torrentsettings', 'attachmentsettings', 'codesettings'];
        if (in_array($action, $sectionActions, true)) {
            return redirect("/web/settings?action=$action");
        }

        return $this->handleSave($request) ?? redirect('/web/settings');
    }

    private function handleSave(Request $request): RedirectResponse|Response|null
    {
        $action = (string) ($request->post('action') ?? '');
        $currentUser = $this->actor->toLegacyArray();
        $username = (string) ($this->actor->value('username', 'unknown'));
        $actiontime = date('F j, Y, g:i a');

        $saveMap = [
            'savesettings_basic' => 'basic',
            'savesettings_main' => 'main',
            'savesettings_smtp' => 'smtp',
            'savesettings_security' => 'security',
            'savesettings_authority' => 'authority',
            'savesettings_tweak' => 'tweak',
            'savesettings_bonus' => 'bonus',
            'savesettings_account' => 'account',
            'savesettings_torrent' => 'torrent',
            'savesettings_attachment' => 'attachment',
            'savesettings_code' => 'code',
        ];

        if (! isset($saveMap[$action])) {
            return null;
        }

        $section = $saveMap[$action];
        $validConfig = $this->validConfigs[$section] ?? [];

        // SMTP: conditional fields based on smtptype
        if ($section === 'smtp') {
            $smtpType = (string) ($request->post('smtptype') ?? '');
            $validConfig = ['smtptype', 'emailnotify'];
            if ($smtpType === 'advanced') {
                $validConfig = array_merge($validConfig, ['smtp_host', 'smtp_port', 'smtp_from']);
            } elseif ($smtpType === 'external') {
                $validConfig = array_merge($validConfig, ['smtpaddress', 'smtpport', 'encryption', 'accountname', 'accountpassword']);
            }
        }

        $data = [];
        foreach ($validConfig as $config) {
            $data[$config] = $request->post($config) ?? null;
        }

        // Audit2-review: the seedbonus ledger is decimal(20,1) — shop prices
        // with sub-tenth precision can never be charged exactly and would
        // fail every purchase at runtime, so they are rejected here. The
        // list covers every consumable price in the shop catalogue (traffic
        // exchanges included). Zero/negative values are exempt: they are the
        // "item disabled" sentinel and are never charged.
        if ($section === 'bonus') {
            $priceFields = [
                'cancel_hr', 'attendance_card', 'one_tmp_invite', 'rainbow_id', 'change_username_card', 'customtitle', 'vipstatus', 'oneinvite',
                'onegbupload', 'fivegbupload', 'tengbupload', 'hundredgbupload', 'tengbdownload', 'hundredgbdownload',
            ];
            foreach ($priceFields as $priceField) {
                $priceValue = $data[$priceField] ?? null;
                if ($priceValue !== null && is_numeric($priceValue) && (float) $priceValue > 0 && abs(round((float) $priceValue, 1) - (float) $priceValue) > 1e-9) {
                    return $this->abortResponse('Error', "Bonus price $priceField must have at most one decimal place (got $priceValue).", true, 422);
                }
            }
        }

        // Special: site_language_enabled is an array
        if ($section === 'main') {
            $data['site_language_enabled'] = $request->post('site_language_enabled', []);
            if (is_array($data['site_language_enabled'])) {
                $data['site_language_enabled'] = implode(',', $data['site_language_enabled']);
            }
        }

        // Special: getInvitesByPromotion is an array
        if ($section === 'account') {
            $invitesByPromotion = $request->post('getInvitesByPromotion', []);
            if (is_array($invitesByPromotion)) {
                $data['getInvitesByPromotion'] = $invitesByPromotion;
            }
        }

        // Special: attendance_continuous is day=>value pairs
        if ($section === 'bonus') {
            $days = (array) $request->post('attendance_continuous_day', []);
            $values = (array) $request->post('attendance_continuous_value', []);
            $continuous = [];
            if (count($days) === count($values)) {
                foreach ($days as $k => $day) {
                    $value = (int) ($values[$k] ?? 0);
                    if ($day > 0 && $value > 0) {
                        $continuous[(int) $day] = $value;
                    }
                }
            }
            ksort($continuous);
            $data['attendance_continuous'] = $continuous;
        }

        // Special: security login_secret regeneration
        if ($section === 'security') {
            if ($request->post('login_secret_regenerate') === 'yes') {
                $minute = (int) ($request->post('login_secret_lifetime') ?? 0);
                $timestamp = strtotime("+ {$minute} minutes");
                $data['login_secret_deadline'] = $timestamp !== false ? date('Y-m-d H:i:s', $timestamp) : date('Y-m-d H:i:s');
                $data['login_secret'] = bin2hex(random_bytes(16));
            }
            $staticPage = $data['guest_visit_value_static_page'] ?? null;
            if (is_string($staticPage) && $staticPage !== '' && ! in_array($staticPage, $this->getStaticPages(), true)) {
                return $this->abortResponse('Error', 'Invalid static page: '.$staticPage, true, 200);
            }
        }

        // Special: authority validation
        if ($section === 'authority') {
            foreach ($validConfig as $config) {
                if (in_array($config, Setting::$permissionMustHaveClass, true)) {
                    $classValue = is_string($data[$config] ?? null) || is_int($data[$config] ?? null) ? (string) ($data[$config] ?? '') : '';
                    if (! isset(User::classes()[$classValue])) {
                        return $this->abortResponse('Error', 'Invalid user class: '.$classValue, true, 200);
                    }
                }
            }
        }

        // Special: URL fields are stored in canonical
        // scheme://host[:port][/path] form so every consumer agrees.
        $urlFields = match ($section) {
            'basic' => ['BASEURL', 'announce_url'],
            'security' => ['https_announce_url'],
            default => [],
        };
        foreach ($urlFields as $urlField) {
            $value = $data[$urlField] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $normalized = is_string($value) ? Url::normalize($value) : null;
            if ($normalized === null) {
                return $this->abortResponse('Error', "Invalid URL: {$urlField}", true, 200);
            }
            $data[$urlField] = $normalized;
        }

        Settings::saveBatch($section, $data);

        // Cache clearing
        if ($section === 'main') {
            $this->indexRepository->forgetLatestNews(SiteConfig::current()->main->maxNewsNum(5));
            $this->indexRepository->forgetStats();
            Cache::forget('site_lang_lang_list');
        }
        if ($section === 'account') {
            $this->indexRepository->forgetStats();
        }

        $sectionLabel = ucfirst($section);
        Log::writeWithContext("Tracker {$sectionLabel} settings updated by {$username}. {$actiontime}", 'mod');

        return redirect('/web/settings?action='.$section.'settings');
    }

    /** @return array<int, string> */
    private function getStaticPages(): array
    {
        $pages = [];
        $dir = base_path('resources/static-pages');
        if (is_dir($dir)) {
            $matches = glob($dir.'/*');
            if ($matches !== false) {
                foreach ($matches as $page) {
                    $pages[] = basename($page);
                }
            }
        }

        return $pages;
    }
}
