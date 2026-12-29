<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Usage\Actions;

use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;
use Kanvas\HumanResources\Meetings\Usage\Enums\MeetingUsageKindEnum;
use Kanvas\HumanResources\Meetings\Usage\Models\MeetingUsage;
use Kanvas\Intelligence\Agents\Helpers\ConversationUsageSqlHelper;
use Kanvas\Intelligence\Agents\Services\ModelPricingCalculator;
use NeuronAI\Chat\Messages\Message;
use Throwable;

class RecordMeetingUsageAction
{
    /**
     * @param Message|null $reply the model's answer, which carries the usage the provider reported
     */
    public function __construct(
        protected readonly Meeting $meeting,
        protected readonly MeetingUsageKindEnum $kind,
        protected readonly string $provider,
        protected readonly string $model,
        protected readonly ?Message $reply = null,
        protected readonly ?MeetingTranscript $transcript = null,
        protected readonly ?float $audioSeconds = null,
    ) {
    }

    /**
     * Never throws: the run is paid for and its answer is in hand, and losing the row of what it
     * cost must not lose the transcript or the note with it.
     */
    public function execute(): ?MeetingUsage
    {
        try {
            $reported = $this->reply?->getUsage();

            return MeetingUsage::query()->create([
                'apps_id' => $this->meeting->apps_id,
                'companies_id' => $this->meeting->companies_id,
                'meetings_id' => $this->meeting->getId(),
                'meeting_transcripts_id' => $this->transcript?->getId(),
                'agent_kind' => $this->kind->value,
                'provider' => mb_substr($this->provider, 0, 64),
                'model' => mb_substr($this->model, 0, 128),
                // The whole prompt as the provider counted it, cached part included.
                'input_tokens' => $reported?->inputTokens,
                'output_tokens' => $reported?->outputTokens,
                'audio_seconds' => $this->audioSeconds,
                'cost_usd' => $this->cost(),
            ]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Null without reported tokens or without a `model_pricing` row for the model: the calculator
     * answers 0.0 for a model it does not know, which would read as a free run.
     */
    protected function cost(): ?float
    {
        if ($this->reply?->getUsage() === null) {
            return null;
        }

        $calculator = new ModelPricingCalculator();
        $provider = ModelPricingCalculator::inferProvider($this->model);

        if (! $calculator->hasPricingFor($provider, $this->model)) {
            return null;
        }

        // Cached and cache-write tokens are priced on their own lines, so they come out of the input here.
        $tokens = ConversationUsageSqlHelper::neuronUsageRow($this->reply);

        return $calculator->costFor(
            provider: $provider,
            model: $this->model,
            inputTokens: $tokens['input_tokens'],
            outputTokens: $tokens['output_tokens'],
            cacheReadTokens: $tokens['cache_read'] ?? 0,
            cacheWriteTokens: $tokens['cache_write'] ?? 0,
        );
    }
}
