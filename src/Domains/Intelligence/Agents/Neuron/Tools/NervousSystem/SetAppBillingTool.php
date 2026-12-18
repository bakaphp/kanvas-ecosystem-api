<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryBillingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\StartsFactoryStage;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesProjectForTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * An app starts without choosing how it sells and chooses the day it starts charging, at its kickoff or halfway
 * through. The choice is for good, so it is saved only as the person typed it in their chat, never because the
 * model passed it; once saved, the other one is refused.
 */
#[AgentTool(name: 'Set App Billing', category: 'nervous_system')]
class SetAppBillingTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesProjectForTool;
    use StartsFactoryStage;

    protected string $name = 'set_app_billing';

    protected ?string $description = 'Save how an app sells in the stores, once the person has chosen: "kanvas_iap" '
        . '(expo-iap, with Kanvas validating every purchase and holding the subscription) or "revenuecat". An app '
        . 'can start without it; it is chosen when the app starts charging, at Gate 0 or any time later. It can '
        . 'never change once saved, so ask the person "Kanvas IAP or RevenueCat? It cannot change later." and '
        . 'call this with their answer; it is refused unless they named it themselves in their last messages.';

    public function __construct(
        private readonly ?Session $session = null,
    ) {
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'project_id',
                type: PropertyType::INTEGER,
                description: 'The app\'s factory project.',
                required: true,
            ),
            new ToolProperty(
                name: 'billing',
                type: PropertyType::STRING,
                description: 'The person\'s choice: "kanvas_iap" or "revenuecat".',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $project_id, string $billing): array
    {
        $project = $this->resolveProjectOrError($project_id);

        if (is_array($project)) {
            return $this->notFound($project);
        }

        $chosen = FactoryBillingEnum::fromArgument($billing);

        if ($chosen === null) {
            return $this->invalidArgs(
                '"' . $billing . '" is not a choice: it is "kanvas_iap" or "revenuecat".',
                guidance: 'Nothing was saved.'
            );
        }

        $current = FactoryProjectSettingEnum::billingFor($project);

        if ($current === $chosen) {
            return $this->noop(
                ['billing' => $current->value],
                'The app already sells through ' . $current->label() . '.'
            );
        }

        if ($current !== null) {
            return $this->denied(
                'This app already sells through ' . $current->label() . ', and that cannot change: what its users '
                . 'bought lives in the stores under it.',
                guidance: 'Nothing was saved. Tell the person it stays ' . $current->label() . ' and why.'
            );
        }

        if ($this->personsChat() === null || $this->billingThePersonNamed() !== $chosen) {
            return $this->invalidArgs(
                'The person has not chosen ' . $chosen->label() . ' in their last messages here, and only they '
                . 'decide this, for good.',
                guidance: 'Nothing was saved. Ask them in their chat: "Kanvas IAP or RevenueCat? It cannot change '
                    . 'later." Then call this again with their answer.'
            );
        }

        FactoryProjectSettingEnum::rememberBilling($project, $chosen);

        return $this->ok(
            ['billing' => $chosen->value, 'label' => $chosen->label()],
            'Saved for good: every logic step started from now on says it. Tell the person in one line. A step '
                . 'that is BLOCKED waiting for this choice does not move by itself: send it back to its agent now.'
        );
    }
}
