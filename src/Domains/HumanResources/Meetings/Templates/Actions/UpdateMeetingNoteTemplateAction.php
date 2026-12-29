<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Templates\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\HumanResources\Meetings\Templates\DataTransferObject\MeetingNoteTemplate as MeetingNoteTemplateData;
use Kanvas\HumanResources\Meetings\Templates\Models\MeetingNoteTemplate;

class UpdateMeetingNoteTemplateAction
{
    public function __construct(
        protected readonly MeetingNoteTemplate $template,
        protected readonly MeetingNoteTemplateData $data,
    ) {
    }

    /**
     * A company has one default: making this one it takes the mark off the others.
     */
    public function execute(): MeetingNoteTemplate
    {
        return DB::connection('hr')->transaction(function (): MeetingNoteTemplate {
            $this->template->users_id = $this->data->user->getId();
            $this->template->name = $this->data->name;
            $this->template->guidance = $this->data->guidance;
            $this->template->is_default = $this->data->isDefault;
            $this->template->saveOrFail();

            if ($this->data->isDefault) {
                MeetingNoteTemplate::query()
                    ->where('apps_id', $this->template->apps_id)
                    ->where('companies_id', $this->template->companies_id)
                    ->whereKeyNot($this->template->getKey())
                    ->where('is_default', true)
                    ->update(['is_default' => false, 'updated_at' => now()]);
            }

            return $this->template;
        });
    }
}
