<?php

declare(strict_types=1);

namespace App\GraphQL\Intelligence\Mutations\FollowUp;

use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\FollowUp\Actions\CreateFollowUpTemplateAction;
use Kanvas\Intelligence\FollowUp\Actions\UpdateFollowUpTemplateAction;
use Kanvas\Intelligence\FollowUp\DataTransferObject\FollowUpTemplate as FollowUpTemplateData;
use Kanvas\Intelligence\FollowUp\Models\FollowUpDay;
use Kanvas\Intelligence\FollowUp\Models\FollowUpTemplate;

/**
 * @deprecated GraphQL resolver for the legacy follow-up template CRUD. v1
 *             references the existing Templates row by name from
 *             stage.config.follow_up.channels[].template.name. Slated for
 *             deletion — see docs/intelligence/follow-up-deprecation-spec.md.
 */
class FollowUpTemplateMutation
{
    public function create(mixed $rootValue, array $request): FollowUpTemplate
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $input = $request['input'];

        $followUpDay = FollowUpDay::getByIdFromCompanyApp((int) $input['follow_up_day_id'], $company, $app);

        return new CreateFollowUpTemplateAction(
            new FollowUpTemplateData(
                followUpDay: $followUpDay,
                communication_channel: $input['communication_channel'],
                name: $input['name'],
                template: $input['template'],
            ),
        )->execute();
    }

    public function update(mixed $rootValue, array $request): FollowUpTemplate
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $input = $request['input'];

        $followUpTemplate = FollowUpTemplate::getByIdFromCompanyApp((int) $request['id'], $company, $app);
        $followUpDay = FollowUpDay::getByIdFromCompanyApp($followUpTemplate->follow_up_days_id, $company, $app);

        return new UpdateFollowUpTemplateAction(
            $followUpTemplate,
            new FollowUpTemplateData(
                followUpDay: $followUpDay,
                communication_channel: $input['communication_channel'] ?? $followUpTemplate->communication_channel,
                name: $input['name'] ?? $followUpTemplate->name,
                template: $input['template'] ?? $followUpTemplate->template,
            ),
        )->execute();
    }

    public function delete(mixed $rootValue, array $request): bool
    {
        $followUpTemplate = FollowUpTemplate::getByIdFromCompanyApp(
            (int) $request['id'],
            auth()->user()->getCurrentCompany(),
            app(Apps::class)
        );

        return (bool) $followUpTemplate->delete();
    }
}
