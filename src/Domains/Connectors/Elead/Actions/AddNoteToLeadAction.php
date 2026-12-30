<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Elead\Actions;

use Kanvas\Connectors\Elead\Entities\Lead as ELeadEntity;
use Kanvas\Connectors\SalesAssist\Services\MessageNoteService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;

class AddNoteToLeadAction
{
    public function __construct(
        protected Lead $lead,
        protected Message $message,
    ) {
    }

    public function execute(ELeadEntity $eLeadOpportunity): string
    {
        $note = new MessageNoteService($this->message)->crmNote($this->lead);

        if ($note !== null) {
            $eLeadOpportunity->addComment($note);
        }

        return $note ?? '';
    }
}
