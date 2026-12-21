<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\LeadIntent;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Enums\LeadAttemptFormatEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\CRM\LeadIntentAgent;
use Kanvas\Intelligence\Agents\Neuron\Factories\NeuronAgentFactory;
use Throwable;

/**
 * The lead's intent as the company's Lead Intent Agent reads it, for a company that turned on
 * `use_agent_lead_intent_tool`. Null means "not answered here": the setting is off, the company has
 * no such agent, or the agent failed. The caller then keeps its `adf_sources` mapping, so a lead is
 * never left without an intent because a model was down.
 */
class ClassifyLeadIntentAction
{
    public function __construct(
        protected Lead $lead,
    ) {
    }

    /**
     * @return array{lead_intent: string, intent_completion_status: string}|null
     */
    public function execute(): ?array
    {
        $company = $this->lead->company;

        if (! $company->getBool(ConfigurationEnum::USE_AGENT_LEAD_INTENT_TOOL->value)) {
            return null;
        }

        /** @var Agent|null $agent */
        $agent = Agent::query()
            ->servingCompany($this->lead->app, $company)
            ->ofHandler(LeadIntentAgent::class)
            ->orderBy('id')
            ->first();

        if ($agent === null) {
            Log::warning('Lead intent agent is turned on but the company has no active Lead Intent Agent', [
                'lead_id' => $this->lead->getId(),
                'companies_id' => $company->getId(),
            ]);

            return null;
        }

        try {
            $handler = NeuronAgentFactory::fromAgent(
                agent: $agent,
                threadId: 'lead-intent-' . Str::uuid7(),
                entity: $this->lead,
                user: $agent->user ?? $company->getAiAgentUserOrFail(),
            );

            /** @var LeadIntentAgent $handler */
            return $handler->classify($this->leadFacts());
        } catch (ValidationException $e) {
            // An answer without the two fields is the prompt's to fix, not a fault to page anyone for.
            Log::warning('Lead intent agent did not answer with an intent', [
                'lead_id' => $this->lead->getId(),
                'agent_id' => $agent->getId(),
                'error' => $e->getMessage(),
            ]);

            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function leadFacts(): array
    {
        return [
            'lead_id' => $this->lead->getId(),
            'title' => $this->lead->title,
            'description' => $this->lead->description,
            'source' => $this->lead->source?->name,
            'sub_source' => $this->lead->get('sub_source'),
            'lead_type' => $this->lead->type?->name,
            'context' => $this->lead->getAiContextInfo(),
            'lead' => $this->originalAdf(),
        ];
    }

    /**
     * The lead as its provider sent it, when the CRM pull kept it as an attempt on the lead.
     *
     * @return array<string, mixed>|null
     */
    private function originalAdf(): ?array
    {
        return $this->lead->attempts()
            ->where('format', LeadAttemptFormatEnum::ADF->value)
            ->first()
            ?->request;
    }
}
