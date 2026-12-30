<?php

declare(strict_types=1);

namespace Kanvas\Social\Messages\Actions;

use Kanvas\Intelligence\Agents\Services\AgentChannelActivity;
use Kanvas\Social\Messages\Contracts\WakesAuthorOnReply;
use Kanvas\Social\Messages\Events\MessageMentionsStoredEvent;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Support\MessageApproval;
use Kanvas\Users\Models\UsersAssociatedApps;

class ParseMessageMentionsAction
{
    private const int MAX_REPLY_DEPTH = 16;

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
        $mentionedUserIds = $handles === [] ? [] : $this->resolveMentions($handles);
        if ($mentionedUserIds === []) {
            if ($this->message->parent_id && trim($content) !== ''
                && ! AgentChannelActivity::isAgentAuthored($this->message)) {
                $this->wakeApprovalAuthor();
            }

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

    private function wakeApprovalAuthor(): void
    {
        $id = $this->message->parent_id;
        for ($depth = 0; $id && $depth < self::MAX_REPLY_DEPTH; $depth++) {
            $parent = Message::query()
                ->fromApp($this->message->apps_id)->fromCompany($this->message->companies_id)
                ->notDeleted()->find($id);
            if (! $parent) {
                return;
            }
            $handler = MessageApproval::handler($parent);
            if ($handler && is_a($handler, WakesAuthorOnReply::class, true)) {
                if (MessageApproval::isPending($parent) && $parent->isLocked()) {
                    MessageMentionsStoredEvent::dispatch($this->message, [(int) $parent->users_id]);
                }

                return;
            }
            $id = $parent->parent_id;
        }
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
     * Handles can live on an app-global profile, but must belong to a member of this company.
     *
     * @param list<string> $handles
     *
     * @return list<int>
     */
    private function resolveMentions(array $handles): array
    {
        $members = UsersAssociatedApps::query()->select('users_id')
            ->fromApp($this->message->apps_id)->fromCompany($this->message->companies_id)->notDeleted();
        $userIds = UsersAssociatedApps::query()->fromApp($this->message->apps_id)->notDeleted()
            ->whereIn('companies_id', [0, $this->message->companies_id])
            ->whereIn('users_id', $members)
            ->whereIn('displayname', $handles)
            ->pluck('users_id')
            ->all();

        return array_values(array_unique(array_map('intval', $userIds)));
    }
}
