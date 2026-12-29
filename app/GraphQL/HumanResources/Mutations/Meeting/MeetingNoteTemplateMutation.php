<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Mutations\Meeting;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\HumanResources\Meetings\Templates\Actions\CreateMeetingNoteTemplateAction;
use Kanvas\HumanResources\Meetings\Templates\Actions\UpdateMeetingNoteTemplateAction;
use Kanvas\HumanResources\Meetings\Templates\DataTransferObject\MeetingNoteTemplate as MeetingNoteTemplateData;
use Kanvas\HumanResources\Meetings\Templates\Models\MeetingNoteTemplate;
use Kanvas\HumanResources\Meetings\Templates\Services\MeetingNoteTemplateService;
use Kanvas\HumanResources\Meetings\Templates\Support\ResolvedMeetingNoteTemplate;

class MeetingNoteTemplateMutation
{
    use ResolvesActingContext;

    public function create(mixed $rootValue, array $request): ResolvedMeetingNoteTemplate
    {
        $ctx = $this->actingContext();

        return $this->asListed(
            new CreateMeetingNoteTemplateAction(
                MeetingNoteTemplateData::from($ctx->app, $ctx->user, $ctx->company, $request['input']),
            )->execute()
        );
    }

    public function update(mixed $rootValue, array $request): ResolvedMeetingNoteTemplate
    {
        $template = $this->companyTemplate($request['id']);

        return $this->asListed(
            new UpdateMeetingNoteTemplateAction(
                $template,
                MeetingNoteTemplateData::forUpdate($template, $this->actingContext()->user, $request['input']),
            )->execute()
        );
    }

    public function delete(mixed $rootValue, array $request): bool
    {
        return (bool) $this->companyTemplate($request['id'])->delete();
    }

    protected function companyTemplate(mixed $id): MeetingNoteTemplate
    {
        $ctx = $this->actingContext();

        return MeetingNoteTemplate::getByIdInCompany((int) $id, $ctx->company, $ctx->app);
    }

    /**
     * As the list shows it: a row on a built-in slug with no text of its own answers with the built-in's.
     */
    protected function asListed(MeetingNoteTemplate $template): ResolvedMeetingNoteTemplate
    {
        return new MeetingNoteTemplateService()->listFor($template->app, $template->company)[$template->slug];
    }
}
