<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Templates\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Templates\DataTransferObject\MeetingNoteTemplate as MeetingNoteTemplateData;
use Kanvas\HumanResources\Meetings\Templates\Models\MeetingNoteTemplate;

class CreateMeetingNoteTemplateAction
{
    public function __construct(
        protected readonly MeetingNoteTemplateData $data,
    ) {
    }

    public function execute(): MeetingNoteTemplate
    {
        try {
            return DB::connection('hr')->transaction(function (): MeetingNoteTemplate {
                $template = new MeetingNoteTemplate();
                $template->apps_id = $this->data->app->getId();
                $template->companies_id = $this->data->company->getId();
                $template->slug = $this->data->slug;

                return new UpdateMeetingNoteTemplateAction($template, $this->data)->execute();
            });
        } catch (UniqueConstraintViolationException) {
            throw new ValidationException('The company already has a template with the slug ' . $this->data->slug);
        }
    }
}
