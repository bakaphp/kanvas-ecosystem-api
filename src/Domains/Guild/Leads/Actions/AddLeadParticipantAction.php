<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Actions;

use Kanvas\Guild\Leads\Actions\Timeline\AttachLeadEventsToPersonAction;
use Kanvas\Guild\Leads\DataTransferObject\LeadsParticipant;
use Kanvas\Guild\Leads\Models\LeadParticipant;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Throwable;

class AddLeadParticipantAction
{
    public bool $runWorkflow = true;

    public function __construct(
        protected readonly LeadsParticipant $leadParticipant
    ) {
    }

    /**
     * execute.
     * @psalm-suppress MixedReturnStatement
     */
    public function execute(): LeadParticipant
    {
        $participant = LeadParticipant::firstOrCreate([
            'leads_id' => $this->leadParticipant->lead->getId(),
            'peoples_id' => $this->leadParticipant->people->getId(),
        ], [
            'participants_types_id' => $this->leadParticipant->relationship ? $this->leadParticipant->relationship->id : 0,
        ]);

        if ($participant->wasRecentlyCreated) {
            try {
                new AttachLeadEventsToPersonAction(
                    $this->leadParticipant->lead,
                    $this->leadParticipant->people
                )->execute();
            } catch (Throwable $e) {
                report($e);
            }
        }

        if ($this->runWorkflow) {
            $participant->fireWorkflow(
                WorkflowEnum::CREATED->value,
                true,
                [
                    'app' => $this->leadParticipant->lead->app,
                    'company' => $this->leadParticipant->lead->company,
                ]
            );
        }

        return $participant;
    }
}
