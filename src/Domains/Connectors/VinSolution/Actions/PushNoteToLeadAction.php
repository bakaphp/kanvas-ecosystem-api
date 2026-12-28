<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Baka\Support\Str;
use Kanvas\Connectors\SalesAssist\Services\MessageNoteService;
use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Connectors\VinSolution\Leads\Lead;
use Kanvas\Connectors\VinSolution\Services\LeadUserService;
use Kanvas\Guild\Leads\Models\Lead as ModelsLead;
use Kanvas\Social\Messages\Models\Message;

class PushNoteToLeadAction
{
    public function __construct(
        protected ModelsLead $lead,
        protected Message $message,
    ) {
    }

    public function execute(?string $note = null): array
    {
        $note = Str::trimToNull($note ?? new MessageNoteService($this->message)->crmNote($this->lead));

        // A message with no engagement has no card text to push; that's a skip, not a fault.
        if ($note === null) {
            return [];
        }

        $vinCompany = Dealer::getById($this->lead->company->get(ConfigurationEnum::COMPANY->value), $this->lead->app);

        $vinUser = LeadUserService::resolve($this->lead);
        $vinUserId = $vinUser?->get(ConfigurationEnum::getUserKey($this->lead->company, $vinUser));

        if (! $vinUserId) {
            throw new VinSolutionException(
                'User not found in VinSolution',
            );
        }

        $user = Dealer::getUser(
            $vinCompany,
            $vinUserId,
            $this->lead->app,
        );

        $vinLeadId = $this->lead->get(CustomFieldEnum::LEADS->value);

        if (! $vinLeadId) {
            throw new VinSolutionException(
                'Lead not found in VinSolution',
            );
        }

        $vinLead = Lead::getById(
            $vinCompany,
            $user,
            $vinLeadId
        );

        $vinLead->addNotes(
            $vinCompany,
            $user,
            $note
        );

        return [
            $note,
        ];
    }
}
