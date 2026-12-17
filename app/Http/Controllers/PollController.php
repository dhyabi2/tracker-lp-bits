<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\BonusLedgerServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\BusinessType;
use App\Http\Requests\MakePollRequest;
use App\Http\Requests\PolloverviewRequest;
use App\Http\Requests\PollStoreRequest;
use App\Http\Requests\PollUpdateRequest;
use App\Http\Requests\PollVoteRequest;
use App\Http\Resources\PollResource;
use App\Models\Poll;
use App\Repositories\IndexRepository;
use App\Repositories\PollRepository;
use App\Support\Cache\NexusCache;
use App\Support\Config\SiteConfig;
use App\Support\Html\SafeHtml;
use App\Support\Pagination;
use App\Support\Strings;
use App\Support\Time;
use App\Support\UserDisplay;
use App\ViewModels\MakepollPageViewModel;
use App\ViewModels\PolloverviewPageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class PollController extends BasePageController
{
    private PollRepository $pollRepository;

    private IndexRepository $indexRepository;

    private ActorContext $actor;

    private ?NexusCache $cache;

    public function __construct(
        PollRepository $pollRepository,
        IndexRepository $indexRepository,
        ActorContext $actor,
        ?NexusCache $cache,
        private readonly BonusLedgerServiceInterface $ledger,
    ) {
        $this->pollRepository = $pollRepository;
        $this->indexRepository = $indexRepository;
        $this->actor = $actor;
        $this->cache = $cache;
    }

    public function makepoll(Request $request): Response|RedirectResponse|View
    {
        $administratorClass = defined('UC_ADMINISTRATOR') ? \constant('UC_ADMINISTRATOR') : 0;
        if (UserDisplay::currentClass() < $administratorClass) {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        $action = (string) $request->input('action', '');
        $pollid = (int) $request->input('pollid', 0);
        $poll = [];

        if ($action === 'edit') {
            if ($pollid <= 0) {
                return $this->abortResponse('Error', 'Invalid poll id.');
            }
            $poll = $this->pollRepository->findForEdit($pollid);
            if (! $poll) {
                return $this->abortResponse('Error', 'No poll with that ID.');
            }
        }

        $pollAge = null;
        if ($pollid <= 0) {
            $lastPoll = $this->pollRepository->lastPoll();
            if (! empty($lastPoll)) {
                $hours = (int) floor((time() - strtotime((string) $lastPoll['added'])) / 3600);
                $days = (int) floor($hours / 24);
                if ($days >= 1) {
                    $t = $days.(__('makepoll.text_day')).Strings::addS($days);
                } else {
                    $t = $hours.(__('makepoll.text_hour')).Strings::addS($hours);
                }
                $pollAge = ['question' => (string) $lastPoll['question'], 'age' => $t];
            }
        }

        $pollid = (int) ($poll['id'] ?? $pollid);

        return $this->renderPage($request, 'makepoll', true, [
            'vm' => new MakepollPageViewModel(
                poll: $poll,
                pollid: $pollid,
                returnto: htmlspecialchars((string) ($request->input('returnto') ?? $request->headers->get('referer') ?? '')),
                pollAge: $pollAge,
                title: $pollid > 0
                    ? (__('makepoll.head_edit_poll'))
                    : (__('makepoll.head_new_poll')),
            ),
        ]);
    }

    public function makepollSubmit(MakePollRequest $request): Response|RedirectResponse|View
    {
        $administratorClass = defined('UC_ADMINISTRATOR') ? \constant('UC_ADMINISTRATOR') : 0;
        if (UserDisplay::currentClass() < $administratorClass) {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        $pollid = (int) $request->input('pollid', 0);
        // Audit P4: store the raw text — output is escaped by Blade at
        // render time. Pre-encoding here double-encoded entities into the
        // column and inflated length past the 40-char limit, unlike the
        // API channel which never pre-encodes.
        $question = (string) $request->input('question', '');
        $returnto = (string) $request->input('returnto', '');

        $options = [];
        for ($i = 0; $i <= 19; $i++) {
            $options["option{$i}"] = (string) $request->input("option{$i}", '');
        }

        if ($question === '' || $options['option0'] === '' || $options['option1'] === '') {
            return $this->abortResponse('Error', 'Missing form data.');
        }

        $data = array_merge(['question' => $question], $options);
        $newId = $this->pollRepository->createOrUpdate($data, $pollid > 0 ? $pollid : null);

        if ($returnto === 'main') {
            return redirect(url('/'));
        } elseif ($pollid > 0) {
            return redirect('/web/log?action=poll#'.$newId);
        }

        return redirect('/');
    }

    public function polloverviewSubmit(PolloverviewRequest $request): View|RedirectResponse|Response
    {
        return $this->polloverview($request);
    }

    public function polloverview(Request $request): View|RedirectResponse|Response
    {
        $pollid = (int) $request->input('id', 0);

        if ($pollid > 0) {
            $poll = $this->pollRepository->findWithOptions($pollid);
            if (! $poll) {
                return $this->abortResponse(__('polloverview.std_error'), __('polloverview.text_no_poll_id'));
            }

            $count = $this->pollRepository->countAnswers($pollid);
            $answers = [];
            $pagertop = SafeHtml::fromPlainText('');
            $pagerbottom = SafeHtml::fromPlainText('');
            $pager = [];

            if ($count > 0) {
                $perpage = 100;
                [$pagertop, $pagerbottom, , $offset, $perpage, , $pager] = Pagination::pager($perpage, $count, "?id={$pollid}&");
                $answers = $this->pollRepository->answers($pollid, $offset, $perpage);
            }
            $userDisplayMap = $this->pollRepository->userDisplayMap($answers);

            $answerRows = array_map(static function ($answerRow) use ($userDisplayMap) {
                $row = (array) $answerRow;
                $uid = (int) ($row['userid'] ?? 0);
                $row['usernameHtml'] = $userDisplayMap[$uid] ?? UserDisplay::username($uid);

                return $row;
            }, $answers);

            $pollOptions = [];
            for ($i = 0; $i < 20; $i++) {
                $option = (string) ($poll["option{$i}"] ?? '');
                if ($option !== '') {
                    $pollOptions[] = ['index' => $i, 'text' => $option];
                }
            }

            return $this->renderPage($request, 'polloverview', true, [
                'vm' => new PolloverviewPageViewModel(
                    mode: 'detail',
                    poll: $poll,
                    pollAdded: Time::formatHtml($poll['added'] ?? ''),
                    pollOptions: $pollOptions,
                    count: $count,
                    answers: $answerRows,
                    pager: $pager,
                ),
            ]);
        }

        $polls = $this->pollRepository->listAll();
        if (empty($polls)) {
            return $this->abortResponse(__('polloverview.std_error'), __('polloverview.text_no_users_voted'));
        }

        $pollRows = array_map(static function ($pollRow) {
            $row = (array) $pollRow;
            $row['addedHtml'] = Time::formatHtml($row['added'] ?? '');

            return $row;
        }, $polls);

        return $this->renderPage($request, 'polloverview', true, [
            'vm' => new PolloverviewPageViewModel(mode: 'list', polls: $pollRows),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function index(Request $request): array
    {
        $perPage = (int) $request->input('limit', 20);

        $polls = $this->pollRepository->paginateWithAnswers($perPage);

        return $this->success(PollResource::collection($polls));
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Poll $poll): array
    {
        $poll->loadCount('answers');

        return $this->success(new PollResource($poll));
    }

    /**
     * @return array<string, mixed>
     */
    public function store(PollStoreRequest $request): array
    {
        $data = $request->validated();

        $data['added'] = now()->toDateTimeString();

        $poll = $this->pollRepository->createPoll($data);

        return $this->success(new PollResource($poll), 'Poll created');
    }

    /**
     * @return array<string, mixed>
     */
    public function update(PollUpdateRequest $request, Poll $poll): array
    {
        $data = $request->validated();

        $poll->update($data);

        $fresh = $poll->fresh();
        $fresh?->loadCount('answers');

        return $this->success($fresh ? new PollResource($fresh) : null, 'Poll updated');
    }

    /**
     * @return array<string, mixed>
     */
    public function destroy(Poll $poll): array
    {
        $this->pollRepository->deletePoll((int) $poll->id);

        return $this->success(['success' => true], 'Poll deleted');
    }

    /**
     * @return array<string, mixed>
     */
    public function latest(): array
    {
        $pollArr = $this->indexRepository->getCurrentPoll();

        if ($pollArr === null) {
            return $this->success([], 'No poll');
        }

        $poll = $this->pollRepository->findWithAnswers((int) $pollArr['id']);

        return $this->success($poll ? new PollResource($poll) : null);
    }

    /**
     * @return array<string, mixed>
     */
    public function vote(PollVoteRequest $request): array
    {
        $currentUser = (array) ($this->actor->toLegacyArray());
        $userId = (int) ($this->actor->id);

        $data = $request->validated();

        $pollId = (int) $data['poll_id'];
        $choice = (int) $data['choice'];

        $poll = $this->pollRepository->findPoll($pollId);
        if (! $poll) {
            return $this->fail([], 'Poll not found');
        }

        // Audit P2: empty() rejects the legitimate option text "0" —
        // the presence criterion is strict null/empty-string everywhere.
        $optionValue = $poll->getAttribute("option{$choice}");
        if ($choice !== 255 && ($optionValue === null || $optionValue === '')) {
            return $this->fail([], 'Invalid poll choice');
        }

        if ($this->indexRepository->hasVoted($pollId, $userId)) {
            return $this->fail([], 'Already voted');
        }

        // recordPollVote returns false when the (pollid, userid) unique
        // key rejects a concurrent duplicate — surface it as Already voted.
        if (! $this->indexRepository->recordPollVote($pollId, $userId, $choice)) {
            return $this->fail([], 'Already voted');
        }

        // Invalidate legacy poll cache so the index page shows fresh results
        // after an API vote — mirrors IndexController::handlePollVote().
        if ($this->cache !== null) {
            $this->cache->forget('current_poll_content');
            $this->cache->forget('current_poll_result', true);
        }

        // Audit P5: the API channel awards the vote bonus exactly like the
        // web one — the unique key in recordPollVote already guards
        // against double-award on retries.
        $pollvoteBonus = SiteConfig::current()->bonus->pollVote();
        $this->ledger->award($userId, (float) $pollvoteBonus, BusinessType::POLL_VOTE, 'Poll vote');

        return $this->success(['success' => true], 'Vote recorded');
    }
}
