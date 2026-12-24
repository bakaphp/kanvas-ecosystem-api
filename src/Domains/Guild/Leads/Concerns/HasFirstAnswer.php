<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Concerns;

use Illuminate\Support\Facades\Cache;
use Kanvas\Guild\Leads\DataTransferObject\FirstAnswer;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;

/**
 * When we first answered the customer, the AI or a person. The other half of HasConnectedStatus,
 * which says whether the customer wrote back.
 */
trait HasFirstAnswer
{
    /**
     * A first text and a first email can leave in the same second, hence the lock.
     *
     * @return bool true only when this call is the first answer on the lead
     */
    public function markFirstAnswered(FirstAnswer $answer): bool
    {
        $field = ConfigurationEnum::FIRST_ANSWER->value;

        if ($this->get($field) !== null) {
            return false;
        }

        return (bool) Cache::lock('guild:first-answer:lead-' . $this->getId(), 10)->block(
            5,
            function () use ($field, $answer): bool {
                if ($this->get($field) !== null) {
                    return false;
                }

                $this->set($field, ['at' => now()->toIso8601String(), ...$answer->toArray()]);

                return true;
            }
        );
    }

    /**
     * `lead-first-answered` on the lead, for a CRM that times the dealer's answer. Called only when
     * markFirstAnswered() said it was the first.
     */
    public function announceFirstAnswer(FirstAnswer $answer): void
    {
        $this->fireWorkflow(
            WorkflowEnum::LEAD_FIRST_ANSWERED->value,
            true,
            [
                'app' => $this->app,
                'company' => $this->company,
                ...$answer->toArray(),
            ]
        );
    }
}
