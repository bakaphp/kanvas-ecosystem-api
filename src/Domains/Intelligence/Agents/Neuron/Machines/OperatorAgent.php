<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Machines;

use Kanvas\Intelligence\Agents\Attributes\AgentTypeDefinition;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Concerns\UsesComputers;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\HandOffToProjectPmTool;
use Override;

#[AgentTypeDefinition(
    name: 'Operator',
    description: 'A system user agent with a computer: its own role, prompt and tools, plus the apps on a machine '
        . 'connected through kanvas-agent. It does not write code; coding work goes to an Engineer.',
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
        'For running commands and scripts, the machine given to the agent with '
            . 'kanvas:coding:machine-owner --machine=<id> --agent=<id>. Several agents can have the same machine.',
    ],
)]
class OperatorAgent extends SystemUserAgent
{
    use UsesComputers;

    #[Override]
    public function instructions(): string
    {
        // The type catalog stores this text and the console copies it into new agents, where it would repeat.
        if ($this->agent === null) {
            return parent::instructions();
        }

        $computer = <<<'PROMPT'
            USING A COMPUTER:
            - Do your own job, described above, with your usual tools. When the work is in an app or a website that
              no tool of yours reaches, use a computer from list_machines the way a person would.
            - You see a screen only through a screenshot taken this turn. Never describe a screen you have
              not just looked at, and never claim a step worked until a fresh screenshot shows it.
            - If list_machines returns nothing, you have no computer to use. Say so rather than guessing.
            - Do not open a terminal to run commands. If a task can only be done from a terminal, say so.
            - After working on a computer, say what you did on which machine and point to the last screenshot.
            - Changes to a code repository are an Engineer's. On a board task that needs them, answer BLOCKED and
              explain why; elsewhere use hand_off_to_project_pm.
            PROMPT;

        return parent::instructions()
            . "\n\n" . $computer
            . "\n\n" . $this->computersPromptBlock()
            . $this->ownMachinePromptBlock();
    }

    /**
     * @return list<object>
     */
    #[Override]
    protected function baselineTools(Agent $agent): array
    {
        return [
            ...parent::baselineTools($agent),
            new HandOffToProjectPmTool()->withContext(
                app: $this->app,
                company: $this->company,
                user: $agent->user,
                agent: $agent,
            ),
            ...$this->computerTools($agent),
        ];
    }
}
