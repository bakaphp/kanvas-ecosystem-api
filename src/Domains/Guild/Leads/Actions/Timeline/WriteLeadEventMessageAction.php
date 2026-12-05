<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Actions\Timeline;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Enums\LeadTimelineEventEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadTimelineService;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;

/**
 * Writes the event once for the lead and files it on the conversation of each person on it. Filed with
 * a plain attach, not Channel::addMessage(): the event must not become a channel's last message,
 * fire its workflow or broadcast, and it must not gain a link to the person, which would make the
 * message's lead link unreliable.
 */
final class WriteLeadEventMessageAction
{
    public function __construct(
        private readonly Lead $lead,
        private readonly LeadTimelineEventEnum $event,
        private readonly ?Carbon $at = null,
    ) {
    }

    public function execute(): ?Message
    {
        if (! LeadTimelineService::isEnabledFor($this->lead)) {
            return null;
        }

        $timeline = new LeadTimelineService();
        $slug = $timeline->slugFor($this->lead, $this->event, $this->at);
        $message = $timeline->find($this->lead, $slug) ?? $this->create($slug);

        if ($message === null) {
            return null;
        }

        $channels = new PeopleChannelService();

        foreach ($timeline->peopleOf($this->lead) as $people) {
            $channels->placeOnPersonChannel($message, $people);
        }

        return $message;
    }

    private function create(string $slug): ?Message
    {
        $user = $this->lead->user ?? $this->lead->company->getAiAgentUser();

        if ($user === null) {
            return null;
        }

        $create = new CreateMessageAction(new MessageInput(
            app: $this->lead->app,
            company: $this->lead->company,
            user: $user,
            type: MessageTypeService::getOrCreate(
                $this->lead->app,
                LeadMessageTypeEnum::LEAD_EVENT->value,
                name: 'Lead event',
                isPublic: true,
            ),
            message: ['content' => $this->event->label(), 'event' => $this->event->value],
            slug: $slug,
        ));
        $create->runWorkflow = false;
        $message = $create->execute();

        $message->addEntity($this->lead);

        if ($this->at !== null) {
            $message->created_at = $this->at;
            $message->updated_at = $this->at;
            $message->saveQuietly();
        }

        return $message;
    }
}
