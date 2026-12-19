<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Contracts\Repositories\UserModerationRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\InviteValid;
use App\Enums\Permission\PermissionEnum;
use App\Enums\UserClass as UserClassEnum;
use App\Enums\UserStatus;
use App\Http\Requests\InviteActionRequest;
use App\Models\Invite;
use App\Models\Setting;
use App\Repositories\InviteRepository;
use App\Support\AssetAppender;
use App\Support\Config\SiteConfig;
use App\Support\Html\SafeHtml;
use App\Support\Locale;
use App\Support\Pagination;
use App\Support\Ratio;
use App\Support\SafeExceptionMessage;
use App\Support\UserDisplay;
use App\Support\Validators;
use App\ViewModels\InvitePageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class InviteController extends BasePageController
{
    public function __construct(private readonly UserRepositoryInterface $userRepository,
        private readonly UserModerationRepositoryInterface $userModerationRepository,
        private readonly ActorContext $actor,
        private readonly InviteRepository $inviteRepository,
    ) {}

    public function inviteSubmit(InviteActionRequest $request): View|RedirectResponse|Response
    {
        return $this->invite($request);
    }

    /**
     * Confirm selected pending invitees (legacy /takeconfirm).
     *
     * The inviter confirms their own invitees; staff can confirm anyone's.
     * Only rows that are both invited_by the given owner and still pending
     * are touched — the selection cannot cross account boundaries.
     */
    public function takeConfirm(Request $request): RedirectResponse
    {
        $id = (int) $request->input('id', $request->query('id', 0));
        $currentUserId = (int) $this->actor->id;
        // Matches the view-side canConfirm gate: the inviter confirms their own
        // invitees, anyone else's requires sysop or above — same ceiling the
        // Filament staff confirmation action applies.
        $isStaff = $this->actor->class->value >= UserClassEnum::SYSOP->value;

        if ($id > 0 && ($currentUserId === $id || $isStaff)) {
            $ids = array_values(array_filter(array_map(
                'intval',
                (array) $request->input('conusr', [])
            )));
            if ($ids !== []) {
                DB::table('users')
                    ->whereIn('id', $ids)
                    ->where('invited_by', $id)
                    ->where('status', UserStatus::PENDING->value)
                    ->update(['status' => UserStatus::CONFIRMED->value]);
            }
        }

        return redirect('/web/invite?id='.$id.'&menu=invitee');
    }

    public function invite(Request $request): View|RedirectResponse|Response
    {
        $currentUser = $this->actor->toLegacyArray();
        $currentUserId = (int) ($this->actor->id);
        $id = $request->input('id') !== null ? (int) $request->input('id') : $currentUserId;

        if (! Validators::isId($id) || ($currentUserId !== $id && ! Permission::can(PermissionEnum::VIEW_INVITE))) {
            return $this->abortResponse(__('invite.std_sorry'), __('invite.std_permission_denied'));
        }

        $user = $this->userRepository->findById($id);
        if (! $user) {
            return $this->abortResponse(__('invite.std_sorry'), 'Invalid id');
        }

        $type = htmlspecialchars((string) ($request->input('type') ?? ''));
        $menuSelected = (string) ($request->input('menu', 'invitee'));
        $enabled = (string) $request->input('enabled', '');
        $status = (string) $request->input('status', '');
        $sent = (string) $request->input('sent', '');
        $SITENAME = Setting::getSiteName();
        $invitesystem = SiteConfig::current()->main->inviteSystem() ? 'yes' : 'no';

        $userData = $user->toArray();

        $data = [
            'id' => $id,
            'type' => $type,
            'menuSelected' => $menuSelected,
            'user' => $userData,
            'inviteTitle' => (($userData['username'] ?? '').__('invite.text_invite_system')),
            'inviteTabs' => $this->inviteTabs($request, $id),
            'CURUSER' => $currentUser,
            'SITENAME' => $SITENAME,
            'invitesystem' => $invitesystem,
            '__server_REQUEST_URI' => $request->getRequestUri(),
            'enabled' => $enabled,
            'status' => $status,
            'sent' => $sent,
            'UC_SYSOP' => (int) UserClassEnum::SYSOP->value,
        ];

        if ($type === 'new') {
            if ($currentUserId !== $id) {
                return $this->abortResponse(__('invite.std_sorry'), __('invite.std_permission_denied'));
            }

            try {
                $sendBtnText = $this->userModerationRepository->getInviteBtnText($currentUserId);
                $disabled = '';
            } catch (\Exception $exception) {
                return $this->abortResponse(
                    __('invite.std_sorry'),
                    view('components.invite.back_message', [
                        'message' => SafeExceptionMessage::message($exception),
                        'backUrl' => '/web/invite?id='.(string) $currentUserId,
                        'backText' => (string) __('invite.std_here'),
                        'backSuffix' => (string) __('invite.std_to_go_back'),
                    ])->render(),
                    false
                );
            }

            $inv = $user->toArray();
            $temporaryInvites = $this->inviteRepository->listPendingForInviter($currentUserId);

            $inviteOptions = [];
            if ((int) ($inv['invites'] ?? 0) > 0) {
                $inviteOptions[] = ['value' => 'permanent', 'text' => (string) __('invite.text_permanent')];
            }
            foreach ($temporaryInvites as $tmp) {
                $inviteOptions[] = [
                    'value' => (string) $tmp->hash,
                    'text' => sprintf('%s (%s: %s)', $tmp->hash, __('invite.text_expired_at'), $tmp->expired_at),
                ];
            }

            $invitation_body = sprintf(__('invite.text_invitation_body'), $SITENAME).$this->actor->username;
            $showPreUsername = SiteConfig::current()->system->isInvitePreEmailAndUsername();
            $_s = ((int) ($inv['invites'] ?? 0) !== 1) ? (__('invite.text_s')) : '';

            $data = array_merge($data, [
                'inv' => $inv,
                'sendBtnText' => $sendBtnText,
                'disabled' => $disabled,
                'temporaryInvites' => $temporaryInvites,
                'inviteOptions' => $inviteOptions,
                'invitation_body' => $invitation_body,
                'showPreUsername' => $showPreUsername,
                'preUsernameLabel' => $showPreUsername ? Locale::trans('invite.pre_register_username', [], null) : '',
                'preUsernameHelp' => $showPreUsername ? Locale::trans('invite.pre_register_username_help', [], null) : '',
                '_s' => $_s,
            ]);
        } else {
            // invitee / sent / tmp modes — fetch data in the controller
            $data = array_merge($data, $this->inviteMenuData($id, $menuSelected, $currentUserId));

            if ($menuSelected === 'invitee') {
                $data = array_merge($data, $this->inviteeData($id, $enabled, $status, $currentUserId, $request->getRequestUri()));
            } elseif (in_array($menuSelected, ['sent', 'tmp'], true)) {
                $data = array_merge($data, $this->sentTmpData($id, $menuSelected));
            }
        }

        return $this->renderPage($request, 'invite', true, ['vm' => InvitePageViewModel::fromPageData($data)]);
    }

    /**
     * @return list<array{id: string, label: string, url: string}>
     */
    private function inviteTabs(Request $request, int $id): array
    {
        $path = $request->getPathInfo();
        $tabs = [];
        foreach (['invitee' => __('invite.text_invite_status'), 'sent' => __('invite.text_sent_invites_status'), 'tmp' => __('invite.text_tmp_status')] as $menu => $label) {
            $tabs[] = ['id' => $menu, 'label' => $label, 'url' => $path.'?id='.$id.'&menu='.$menu];
        }

        return $tabs;
    }

    /**
     * Build the invite menu button data (send button text / disabled state).
     *
     * @return array<string, mixed>
     */
    private function inviteMenuData(int $id, string $menuSelected, int $currentUserId): array
    {
        $sendBtnText = '';
        $sendBtnDisabled = '';
        if ($currentUserId === $id) {
            try {
                $sendBtnText = $this->userModerationRepository->getInviteBtnText($currentUserId);
            } catch (\Exception $exception) {
                $sendBtnText = SafeExceptionMessage::message($exception);
                $sendBtnDisabled = ' disabled';
            }
        }

        return [
            'sendBtnText' => $sendBtnText,
            'sendBtnDisabled' => $sendBtnDisabled,
        ];
    }

    /**
     * Fetch invitee list data for the "invitee" menu tab.
     *
     * @return array<string, mixed>
     */
    private function inviteeData(int $id, string $enabled, string $status, int $currentUserId, string $requestUri): array
    {
        $filters = ['status' => $status, 'enabled' => $enabled];
        $number = $this->inviteRepository->countInvitees($id, $filters);
        $pageSize = 50;

        $enabledOptions = [];
        foreach (['yes', 'no'] as $item) {
            $enabledOptions[] = ['value' => $item, 'text' => strtoupper($item), 'selected' => $enabled !== '' && $enabled == $item];
        }
        $statusOptions = [];
        foreach (['pending' => __('invite.text_pending'), 'confirmed' => __('invite.text_confirmed')] as $name => $text) {
            $statusOptions[] = ['value' => $name, 'text' => (string) $text, 'selected' => $status !== '' && $status == $name];
        }

        $inviteRows = [];
        $pagertop = SafeHtml::fromPlainText('');
        $pagerbottom = SafeHtml::fromPlainText('');
        $pager = [];
        $haremAdditionFactor = SiteConfig::current()->bonus->haremAddition();
        $pendingCount = 0;

        if ($number > 0) {
            [$pagertop, $pagerbottom, , $offset, , , $pager] = Pagination::pager($pageSize, $number, "?id=$id&menu=invitee&");
            $inviteRows = $this->inviteRepository->getInvitees($id, $filters, (int) $offset, $pageSize);
        }

        $canConfirm = $currentUserId === $id || UserDisplay::currentClass() >= (int) UserClassEnum::SYSOP->value;
        if ($canConfirm) {
            $pendingCount = $this->inviteRepository->countPendingInvitees($id);
        }

        UserDisplay::preload(array_values(array_map(fn ($r) => (int) ($r['id'] ?? 0), $inviteRows)));
        foreach ($inviteRows as &$row) {
            $row['usernameHtml'] = UserDisplay::username((int) $row['id']);
            // Audit3-review: the column is tinyint since the enum conversion,
            // while the template compares against the legacy text values.
            $row['status'] = UserStatus::tryFrom((int) ($row['status'] ?? 0))?->stringValue() ?? 'pending';
            if ((float) $row['downloaded'] > 0) {
                $ratio = number_format($row['uploaded'] / $row['downloaded'], 3);
                $row['ratioText'] = $ratio;
                $row['ratioClass'] = Ratio::colorClass($ratio);
            } else {
                $row['ratioText'] = $row['uploaded'] > 0 ? 'Inf.' : '---';
                $row['ratioClass'] = '';
            }
        }
        unset($row);

        // Register reset JS
        $resetJs = <<<'JS'
document.getElementById("reset").addEventListener('click', function () {
    var status = document.querySelector("select[name=status]")
    var enabled = document.querySelector("select[name=enabled]")
    if (status) status.value = ''
    if (enabled) enabled.value = ''
})
JS;
        AssetAppender::js($resetJs, 'footer', false);

        return [
            'inviteeCount' => $number,
            'inviteeRows' => $inviteRows,
            'inviteePagertop' => $pagertop,
            'inviteePagerbottom' => $pagerbottom,
            'inviteePager' => $pager,
            'inviteeEnabledOptions' => $enabledOptions,
            'inviteeStatusOptions' => $statusOptions,
            'haremAdditionFactor' => $haremAdditionFactor,
            'pendingCount' => $pendingCount,
            'canConfirm' => $canConfirm,
            'inviteeColSpan' => $haremAdditionFactor > 0 ? 13 : 12,
            'textSelectOnePlease' => Locale::trans('nexus.select_one_please', [], null),
            'resetText' => Locale::trans('label.reset', [], null),
            'submitText' => Locale::trans('label.submit', [], null),
        ];
    }

    /**
     * Fetch sent/tmp invite data.
     *
     * @return array<string, mixed>
     */
    private function sentTmpData(int $id, string $menuSelected): array
    {
        $number = $this->inviteRepository->countInvites($id, $menuSelected);
        $pageSize = 50;
        $inviteRows = [];
        $pagertop = SafeHtml::fromPlainText('');
        $pagerbottom = SafeHtml::fromPlainText('');
        $pager = [];

        if ($number > 0) {
            [$pagertop, $pagerbottom, , $offset, , , $pager] = Pagination::pager($pageSize, $number, "?id=$id&menu=$menuSelected&");
            $inviteRows = $this->inviteRepository->getInvites($id, $menuSelected, (int) $offset, $pageSize);
        }

        foreach ($inviteRows as &$row) {
            $row['hashValid'] = (int) $row['valid'] === InviteValid::YES->value;
            $row['validText'] = Invite::$validInfo[$row['valid']]['text'] ?? '';
        }
        unset($row);

        return [
            'sentTmpCount' => $number,
            'sentTmpRows' => $inviteRows,
            'sentTmpPagertop' => $pagertop,
            'sentTmpPagerbottom' => $pagerbottom,
            'sentTmpPager' => $pager,
        ];
    }
}
