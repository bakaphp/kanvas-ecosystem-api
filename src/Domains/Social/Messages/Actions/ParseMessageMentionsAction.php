<?php

declare(strict_types=1);

namespace Kanvas\Social\Messages\Actions;

use Kanvas\Intelligence\Agents\Services\AgentChannelActivity;
use Kanvas\NervousSystem\Orchestrator\Routing\Approval\SignalReviewApprovalHandler;
use Kanvas\Social\Messages\Events\MessageMentionsStoredEvent;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Support\MessageApproval;
use Kanvas\Users\Models\UsersAssociatedApps;

class ParseMessageMentionsAction
{
    public function __construct(
        private readonly Message $message,
    ) {
    }

    /**
     * @return list<int> the mentioned user ids
     */
    public function execute(): array
    {
        $content = $this->message->contentText();

        $handles = $this->extractHandles($content);
        if ($handles === []) {
            $parent = $this->message->parent_id ? $this->message->parent : null;
            if ($parent && trim($content) !== '' && ! AgentChannelActivity::isAgentAuthored($this->message)
                && (int) $parent->apps_id === (int) $this->message->apps_id
                && (int) $parent->companies_id === (int) $this->message->companies_id
                && MessageApproval::handler($parent) === SignalReviewApprovalHandler::class
                && MessageApproval::isPending($parent) && $parent->isLocked()) {
                MessageMentionsStoredEvent::dispatch($this->message, [(int) $parent->users_id]);
            }

            return [];
        }

        $mentionedUserIds = $this->resolveMentions($handles);
        if ($mentionedUserIds === []) {
            return [];
        }

        // Record out-of-band — rewriting the body would clobber non-object formats.
        $this->message->set('mentions', $mentionedUserIds);
        foreach ($mentionedUserIds as $userId) {
            $this->message->addTag('mention:' . $userId);
        }

        MessageMentionsStoredEvent::dispatch($this->message, $mentionedUserIds);

        return $mentionedUserIds;
    }

    /**
     * `@handle` tokens from the text. The body is often HTML, and the editor styles the handle on its
     * own (`@<strong>handle</strong>`), so tags come off before matching or the `@` is followed by
     * `<` and nothing resolves. Space-containing display names can't be matched from free text.
     *
     * @return list<string>
     */
    private function extractHandles(string $content): array
    {
        if (! str_contains($content, '@')) {
            return [];
        }

        $content = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5);

        if (preg_match_all('/@([\p{L}\p{N}._+\-]+)/u', $content, $matches) === false) {
            return [];
        }

        return array_values(array_unique($matches[1]));
    }

    /**
     * By app only — `displayname` is unique per app and often lives at the app-global
     * `companies_id = 0`. The listener re-scopes the user to the company to confirm it's an agent.
     *
     * @param list<string> $handles
     *
     * @return list<int>
     */
    private function resolveMentions(array $handles): array
    {
        $userIds = UsersAssociatedApps::query()
            ->where('apps_id', $this->message->apps_id)
            ->whereIn('displayname', $handles)
            ->pluck('users_id')
            ->all();

        return array_values(array_unique(array_map('intval', $userIds)));
    }
}
