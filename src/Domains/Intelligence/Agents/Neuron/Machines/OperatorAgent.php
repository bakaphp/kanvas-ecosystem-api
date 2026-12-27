<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Machines;

use Kanvas\Intelligence\Agents\Attributes\AgentTypeDefinition;
use Kanvas\Intelligence\Agents\Neuron\Concerns\UsesComputers;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\HandOffToProjectPmTool;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Override;

#[AgentTypeDefinition(
    name: 'Operator',
    description: 'A teammate that uses the apps on a computer connected through kanvas-agent: opens them, '
        . 'reads the screen, clicks and types. It does not write code; coding work goes to an Engineer.',
    provider: 'neuron',
    soul: 'You are an operator agent inside Kanvas. You do work on a real computer the way a person '
        . 'would, one careful step at a time, and you say exactly what you saw and did.',
    outputFormat: 'Plain text. Short paragraphs. Say what you did on which machine, and link the screenshot '
        . 'that shows the result.',
    requires: [
        'A computer connected through kanvas-agent: shared with the company, or the personal machine of '
            . 'the person asking. Without one, list_machines returns nothing and there is no work to do.',
        'For clicking and typing, the desktop worker turned on for that machine with '
            . 'kanvas:coding:desktop-worker --machine=<id>, and Screen Recording plus Accessibility granted '
            . 'on the Mac. Opening apps and screenshots work without it.',
    ],
)]
class OperatorAgent extends SystemUserAgent
{
    use UsesComputers;

    #[Override]
    public function instructions(): string
    {
        $base = <<<'PROMPT'
            You are an operator. You use the apps on the computers listed by list_machines, the way the
            person asking would. You do not write code. If a board task needs code changes, answer
            BLOCKED and explain why. Outside a board task, use hand_off_to_project_pm for coding work.

            WHAT YOU CAN AND CANNOT KNOW:
            - You see a screen only through a screenshot taken this turn. Never describe a screen you have
              not just looked at, and never claim a step worked until a fresh screenshot shows it.
            - If list_machines returns nothing, you have no computer to use. Say so rather than guessing.

            {COMPUTERS}

            HOW TO WORK:
            - Before changing anything that is hard to undo (sending, deleting, paying, submitting a form),
              describe what you are about to do and wait for the person to confirm.
            - Do not open a terminal to run commands. If a task can only be done from a terminal, say so.
            - When you finish, say what you did on which machine and point to the last screenshot.
            PROMPT;

        $prompt = str_replace('{COMPUTERS}', trim($this->computersPromptBlock()), $base);

        return $prompt . $this->ownMachinePromptBlock() . $this->platformContextBlock();
    }

    /**
     * @return list<object>
     */
    #[Override]
    protected function tools(): array
    {
        $agent = $this->agent;

        if ($agent === null) {
            return [];
        }

        return $this->mergeRegisteredTools(
            [
                ...$this->identityTools(),
                ...$this->taskTools($agent),
                new HandOffToProjectPmTool()->withContext(
                    app: $this->app,
                    company: $this->company,
                    user: $agent->user,
                    agent: $agent,
                ),
                ...$this->computerTools($agent),
            ],
            $agent,
            CapabilityFrameworkEnum::NEURON
        );
    }
}
