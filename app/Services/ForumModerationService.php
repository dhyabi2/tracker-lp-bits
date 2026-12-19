<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\ForumModerationServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\BusinessType;
use App\Models\User;
use App\Policies\PostPolicy;
use App\Policies\TopicPolicy;
use App\Repositories\TopicModerationRepository;
use App\Support\Cache\NexusCache;
use App\Support\Config\SiteConfig;
use App\Support\Http\SafeReturnUrl;
use App\Support\PageResponses;
use App\Support\Palette;
use App\Support\UserDisplay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Forum moderation mutation actions (move, delete, lock, sticky,
 * highlight). Extracted from ForumService to keep both classes under
 * the 400-line ratchet.
 */
final class ForumModerationService implements ForumModerationServiceInterface
{
    public function __construct(
        private readonly ForumCollaborators $data,
        private readonly NexusCache $cache,
        private readonly TopicPolicy $topicPolicy,
        private readonly PostPolicy $postPolicy,
        private readonly TopicModerationRepository $topicModerationRepository,
    ) {}

    private function cacheDelete(string $key): void
    {
        $this->cache->forget($key);
    }

    private function cacheGet(string $key): mixed
    {
        return $this->cache->get($key);
    }

    private function redirectTo(string $path): RedirectResponse
    {
        if (str_starts_with($path, '?')) {
            return redirect('/forums'.$path);
        }

        return redirect(SafeReturnUrl::filter($path, '/forums'));
    }

    public function moveTopic(Request $request): RedirectResponse
    {
        $forumid = (int) $request->input('forumid');
        $topicid = (int) $request->query('topicid');

        $topic = $this->data->topics->getTopic((int) $topicid);
        if ($topic === null) {
            PageResponses::abort(__('forums.std_error'), __('forums.std_topic_not_found'));
        }

        // W1-04: Use TopicPolicy for authorization
        $user = ActorContext::current()->user;
        if (! $user instanceof User || ! $this->topicPolicy->move($user, $topic)) {
            PageResponses::permissionDenied();
        }

        $minclasswrite = $this->data->forums->getForumMinclasswrite($forumid);
        if ($minclasswrite === null) {
            PageResponses::abort(__('forums.std_error'), __('forums.std_forum_not_found'));
        }

        if (UserDisplay::currentClass() < $minclasswrite) {
            PageResponses::permissionDenied();
        }

        $oldForumid = $this->data->topics->getTopicForumId($topicid);
        if ($oldForumid === null) {
            PageResponses::abort(__('forums.std_error'), __('forums.std_topic_not_found'));
        }

        $this->topicModerationRepository->moveTopic($topicid, $forumid);

        if ($oldForumid !== $forumid) {
            $todayDate = date('Y-m-d');
            $this->cacheDelete('forum_'.$oldForumid.'_post_'.$todayDate.'_count');
            $this->cacheDelete('forum_'.$oldForumid.'_last_replied_topic_content');
            $this->cacheDelete('forum_'.$forumid.'_post_'.$todayDate.'_count');
            $this->cacheDelete('forum_'.$forumid.'_last_replied_topic_content');
        }

        return $this->redirectTo('?action=viewforum&forumid='.$forumid);
    }

    public function deleteTopic(Request $request): RedirectResponse
    {
        $topicid = (int) $request->input('topicid');
        $topic = $this->data->topics->getTopic((int) $topicid);

        if ($topic === null) {
            return $this->redirectTo('/forums');
        }

        $forumid = (int) $topic->forumid;
        $targetUserid = (int) $topic->userid;

        // W1-04: Use TopicPolicy for authorization
        $user = ActorContext::current()->user;
        if (! $user instanceof User || ! $this->topicPolicy->delete($user, $topic)) {
            PageResponses::permissionDenied();
        }

        $sure = (int) $request->input('sure', 0);
        if ($sure !== 1 || ! $request->isMethod('POST')) {
            PageResponses::abort(__('forums.std_delete_topic'), (__('forums.std_delete_topic_note')).view('components.forums.confirm-form', ['action' => 'deletetopic', 'name' => 'topicid', 'value' => $topicid, 'text' => __('forums.std_here')])->render().__('forums.std_if_sure'), false);
        }

        // Audit F7: the bonus reversal is tied to winning the delete —
        // a repeat request finds the topic gone and must not charge the
        // author a second time.
        $deleted = $this->topicModerationRepository->deleteTopic($topicid);
        if (! $deleted) {
            return $this->redirectTo('/forums');
        }

        $todayDate = date('Y-m-d');
        $this->cacheDelete('forum_'.$forumid.'_post_'.$todayDate.'_count');
        // Audit2-3: the daily and per-entity counters are written on post
        // creation — every deletion path must drop them too, otherwise the
        // forum index shows inflated numbers for up to 30 minutes.
        $this->cacheDelete('today_'.$todayDate.'_posts_count');
        $this->cacheDelete('topic_'.$topicid.'_post_count');
        $this->cacheDelete('user_'.$targetUserid.'_post_count');
        $this->cacheDelete('total_posts_count');
        $this->cacheDelete('total_topics_count');
        $cached = $this->cacheGet('forum_'.$forumid.'_last_replied_topic_content');
        if (is_array($cached) && ($cached['id'] ?? null) == $topicid) {
            $this->cacheDelete('forum_'.$forumid.'_last_replied_topic_content');
        }

        $starttopicBonus = SiteConfig::current()->bonus->startTopic();
        $this->data->ledger->revoke((int) $targetUserid, (float) $starttopicBonus, BusinessType::BONUS_REVERSAL, 'Start topic bonus revoked');

        return $this->redirectTo('?action=viewforum&forumid='.$forumid);
    }

    public function deletePost(Request $request): RedirectResponse
    {
        $postid = (int) $request->input('postid');
        $sure = (int) $request->input('sure', 0);

        $post = $this->data->postLookup->getPost((int) $postid);
        if ($post === null) {
            PageResponses::abort(__('forums.std_error'), __('forums.std_post_not_found'));
        }

        // W1-04: Use PostPolicy for authorization
        $user = ActorContext::current()->user;
        if (! $user instanceof User || ! $this->postPolicy->delete($user, $post)) {
            PageResponses::permissionDenied();
        }

        $topicid = (int) $post->topicid;
        $targetUserid = (int) $post->userid;
        $prevPostId = $this->data->postLookup->getPreviousPostId($topicid, $postid);

        if ($prevPostId === null || $prevPostId === 0) {
            PageResponses::abort(__('forums.std_error'), (__('forums.std_cannot_delete_post')).view('components.altlink', ['class' => 'altlink', 'url' => "?action=deletetopic&topicid={$topicid}&sure=1", 'text' => __('forums.std_delete_topic_link')])->render().__('forums.std_instead'), false);
        }

        if ($sure !== 1 || ! $request->isMethod('POST')) {
            PageResponses::abort(__('forums.std_delete_post'), (__('forums.std_delete_post_note')).view('components.forums.confirm-form', ['action' => 'deletepost', 'name' => 'postid', 'value' => $postid, 'text' => __('forums.std_here')])->render().__('forums.std_if_sure'), false);
        }

        $redirtopost = '&page=p'.$prevPostId.'#pid'.$prevPostId;
        $forumid = $this->data->topics->getTopicForumId($topicid) ?? 0;
        if ($forumid === 0) {
            return $this->redirectTo('/forums');
        }

        // Audit F7: same guard as deleteTopic — the reversal must follow
        // the delete actually winning, not the attempt.
        $deleted = $this->data->posts->deletePost($postid, $topicid, $forumid);
        if (! $deleted) {
            return $this->redirectTo('?action=viewtopic&topicid='.$topicid);
        }
        $this->cacheDelete('user_'.$targetUserid.'_post_count');
        $this->cacheDelete('topic_'.$topicid.'_post_count');
        $this->cacheDelete('total_posts_count');
        // Audit2-3: same daily counters as deleteTopic — post creation
        // clears both, so post deletion must too.
        $todayDate = date('Y-m-d');
        $this->cacheDelete('forum_'.$forumid.'_post_'.$todayDate.'_count');
        $this->cacheDelete('today_'.$todayDate.'_posts_count');
        $cached = $this->cacheGet('forum_'.$forumid.'_last_replied_topic_content');
        if (is_array($cached) && ($cached['lastpost'] ?? null) == $postid) {
            $this->cacheDelete('forum_'.$forumid.'_last_replied_topic_content');
        }
        $this->data->topics->updateTopicLastPost($topicid);

        $makepostBonus = SiteConfig::current()->bonus->makePost();
        $this->data->ledger->revoke((int) $targetUserid, (float) $makepostBonus, BusinessType::BONUS_REVERSAL, 'Make post bonus revoked');

        return $this->redirectTo('?action=viewtopic&topicid='.$topicid.$redirtopost);
    }

    public function setLocked(Request $request): RedirectResponse
    {
        $topicid = (int) $request->input('topicid');
        $topic = $this->data->topics->getTopic((int) $topicid);

        if ($topic === null) {
            PageResponses::permissionDenied();
        }

        // W1-04: Use TopicPolicy for authorization
        $user = ActorContext::current()->user;
        if (! $user instanceof User || ! $this->topicPolicy->lock($user, $topic)) {
            PageResponses::permissionDenied();
        }

        $locked = (bool) $request->input('locked');
        $this->topicModerationRepository->updateTopicLocked($topicid, $locked);

        return $this->redirectTo((string) $request->input('returnto', '?action=viewforum'));
    }

    public function highlightTopic(Request $request): RedirectResponse
    {
        $topicid = (int) $request->input('topicid');
        $topic = $this->data->topics->getTopic((int) $topicid);

        if ($topic === null) {
            PageResponses::permissionDenied();
        }

        // W1-04: Use TopicPolicy for authorization
        $user = ActorContext::current()->user;
        if (! $user instanceof User || ! $this->topicPolicy->highlight($user, $topic)) {
            PageResponses::permissionDenied();
        }

        $color = (int) $request->input('color');
        if ($color === 0 || Palette::forumHighlight($color)) {
            $this->topicModerationRepository->updateTopicHighlight($topicid, $color);
        }

        $forumid = $this->data->topics->getTopicForumId($topicid) ?? 0;
        if ($forumid > 0) {
            $cached = $this->cacheGet('forum_'.$forumid.'_last_replied_topic_content');
            if (is_array($cached) && ($cached['id'] ?? null) == $topicid) {
                $this->cacheDelete('forum_'.$forumid.'_last_replied_topic_content');
            }
        }

        return $this->redirectTo((string) $request->input('returnto', '?action=viewforum'));
    }

    public function setSticky(Request $request): RedirectResponse
    {
        $topicid = (int) $request->input('topicid');
        $topic = $this->data->topics->getTopic((int) $topicid);

        if ($topic === null) {
            PageResponses::permissionDenied();
        }

        // W1-04: Use TopicPolicy for authorization
        $user = ActorContext::current()->user;
        if (! $user instanceof User || ! $this->topicPolicy->sticky($user, $topic)) {
            PageResponses::permissionDenied();
        }

        $sticky = $request->input('sticky');
        $this->topicModerationRepository->updateTopicSticky($topicid, $sticky === 'yes' || $sticky === '1' || $sticky === 1 || $sticky === true);

        return $this->redirectTo((string) $request->input('returnto', '?action=viewforum'));
    }
}
