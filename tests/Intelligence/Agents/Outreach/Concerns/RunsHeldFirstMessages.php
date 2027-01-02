<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Outreach\Concerns;

use App\Console\Commands\Intelligence\Messaging\SendDelayMessageCommand;
use Illuminate\Console\OutputStyle;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Social\Messages\Models\Message;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Stubs\Intelligence\SalesEmailEnvelopeNeuronAgentStub;

trait RunsHeldFirstMessages
{
    /**
     * An agent that writes an email without a model behind it.
     */
    private function emailAgent(Lead $lead): Agent
    {
        $agentType = AgentType::factory()
            ->withAppId($lead->app->getId())
            ->create([
                'name' => 'Held First Message (Neuron Test)',
                'provider' => 'neuron',
                'handler' => SalesEmailEnvelopeNeuronAgentStub::class,
            ]);

        return Agent::factory()
            ->withAppId($lead->app->getId())
            ->withCompanyId($lead->company->getId())
            ->create([
                'name' => 'Held First Message Agent',
                'agent_type_id' => $agentType->getId(),
                'soul' => 'Test',
                'instructions' => 'Return the structured email envelope',
                'output_format' => 'json',
            ]);
    }

    private function runDueMessage(
        Lead $lead,
        Message $held,
        SendDelayMessageCommand $command = new SendDelayMessageCommand()
    ): void {
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));
        new ReflectionMethod(SendDelayMessageCommand::class, 'processMessage')->invoke(
            $command,
            $lead->company,
            $held->refresh(),
            60
        );
    }

    private function runCommandStep(string $step, mixed ...$arguments): mixed
    {
        $command = new SendDelayMessageCommand();
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));

        return new ReflectionMethod($command, $step)->invoke($command, ...$arguments);
    }
}
