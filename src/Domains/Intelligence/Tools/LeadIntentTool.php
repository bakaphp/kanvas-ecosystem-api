<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Tools;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\LeadIntent\ClassifyLeadIntentAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Contracts\ContextToolInterface;
use Override;

class LeadIntentTool implements ContextToolInterface
{
    protected ?Agent $agent = null;

    public function __construct(
        protected Model $entity
    ) {
    }

    #[Override]
    public function execute(array $params = []): array
    {
        $byAgent = $this->entity instanceof Lead ? new ClassifyLeadIntentAction($this->entity)->execute() : null;

        if ($byAgent !== null) {
            return $byAgent;
        }

        $sources = $this->entity->company->get('adf_sources') ?? [];

        if (empty($sources)) {
            //throw new Exception('No ADF sources found for this company');
            return [
                'lead_intent' => 'ADVANCED_REQUEST',
                'intent_completion_status' => 'Incomplete',
            ];
        }

        $sources = collect($sources);
        $leadSource = $this->entity->source?->name;
        $subSource = $this->entity->get('sub_source');

        if ($leadSource === null) {
            return [
                'lead_intent' => 'ADVANCED_REQUEST',
                'intent_completion_status' => 'Incomplete',
            ];
        }

        /**
         * @todo standardize source and subsource names to lowercase to avoid issues like this
         */
        // if ($this->entity->get('VIN_SOLUTION_LEADS')) {
        //     $leadSource = $this->entity->type->name;
        //     $subSource = $this->entity->source->name;
        // }

        $ignoreSubSource = $this->entity->company->get(ConfigurationEnum::IGNORE_SUB_SOURCE->value);

        $source = $sources->where('Source', $leadSource)
            ->when(is_null($ignoreSubSource) || ! $ignoreSubSource, function ($query) use ($subSource) {
                return $query->where('Sub_Source', $subSource);
            })
            ->first();

        if (! $source) {
            // Try to find a default source, otherwise use fallback
            $source = $sources->where('is_default', true)->first() ?? [
                'Backend' => 'ADVANCED_REQUEST',
                'Default_Completion_Status' => 'Incomplete',
            ];
        }

        return [
            'lead_intent' => $source['Backend'],
            'intent_completion_status' => $source['Default_Completion_Status'],
        ];
    }
}
