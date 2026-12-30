<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions;

use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Connectors\SalesAssist\Actions\CreateSocialChannelForContactAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Intelligence\Agents\Actions\CreateAIAssistChannelAction;
use Kanvas\Intelligence\Agents\Services\CompanySalesAgentLocatorService;
use Throwable;

/**
 * Opens the person's contact channels outside of a lead pull. Without a lead it targets the
 * person's active lead, or their latest one when none is active.
 */
class CreatePeopleSocialChannelsAction
{
    public function __construct(
        protected readonly People $people,
        protected readonly ?Lead $lead = null,
    ) {
    }

    public function execute(): void
    {
        // Runs from model observers, so it must never block the save that triggered it.
        try {
            if ($this->people->company === null || ! $this->isEnabled()) {
                return;
            }

            // Without one the contact channels stay closed; AI Assist has an agent of its own.
            $defaultAgentId = new CompanySalesAgentLocatorService($this->people->app, $this->people->company)
                ->conversationAgent()
                ?->getId();

            $opensAiAssist = CreateAIAssistChannelAction::isEnabled($this->people, $this->people->app);

            if ($defaultAgentId === null && ! $opensAiAssist) {
                return;
            }

            $lead = $this->lead ?? LeadsRepository::getPeopleCurrentLead($this->people);

            // The lead's channels need a lead; the person's WhatsApp conversation and their AI
            // Assist channel do not.
            if ($lead === null) {
                foreach ($defaultAgentId !== null ? $this->people->contacts : [] as $contact) {
                    new CreateSocialChannelForContactAction(
                        $contact,
                        $this->people->app,
                        ['agent_id' => $defaultAgentId]
                    )->execute();
                }

                CreateAIAssistChannelAction::ifEnabled(
                    $this->people,
                    $this->people->app,
                    [],
                    $defaultAgentId
                )?->execute();

                return;
            }

            new CreateLeadSocialChannelsAction(
                $lead,
                $this->people->app,
                [],
                $lead->conversationAgentId() ?? $defaultAgentId,
            )->execute();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * On by default; the setting only exists to switch it off, for the whole app or one company.
     */
    private function isEnabled(): bool
    {
        $setting = ConfigurationEnum::CREATE_SOCIAL_CHANNELS_ON_CONTACT_SAVE->value;

        foreach ([$this->people->app->get($setting), $this->people->company->get($setting)] as $value) {
            if ($value !== null && ! filter_var($value, FILTER_VALIDATE_BOOL)) {
                return false;
            }
        }

        return true;
    }
}
