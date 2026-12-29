<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Concerns;

use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\AttachMachineFileTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\ComputerClickTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\ComputerKeysTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\ComputerScreenshotTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\ComputerScrollTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\ComputerTypeTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\ListMachinesTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\OpenOnMachineTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\RunOnMachineTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\TakeMachineScreenshotTool;

trait UsesComputers
{
    /**
     * personAtKeyboard: a turn nobody is present for (a schedule, a webhook run as the person who set it up)
     * must not reach a person's own computer.
     *
     * @return list<object>
     */
    protected function computerTools(Agent $agent): array
    {
        $person = $this->personAtKeyboard();

        return [
            new ListMachinesTool($agent, $person),
            new OpenOnMachineTool($agent, $person),
            new TakeMachineScreenshotTool($agent, $person),
            new ComputerScreenshotTool($agent, $person),
            new ComputerClickTool($agent, $person),
            new ComputerTypeTool($agent, $person),
            new ComputerKeysTool($agent, $person),
            new ComputerScrollTool($agent, $person),
            ...(AgentMachine::ownedBy($agent) !== null
                ? [new RunOnMachineTool($agent), new AttachMachineFileTool($agent)]
                : []),
        ];
    }

    protected function ownMachinePromptBlock(): string
    {
        $machine = $this->agent !== null ? AgentMachine::ownedBy($this->agent) : null;

        if ($machine === null) {
            return '';
        }

        return "\n\n" . <<<PROMPT
            YOUR OWN COMPUTER:
            - {$machine->name} is yours, the way a work computer is a person's. run_on_machine runs any command or script
              on it, also when nobody is in the conversation. This replaces anything above that says you cannot run
              commands or use a terminal; repository changes still go through a coding job.
            - Other agents may work on it too: leave their files, windows and running programs alone.
            - When no tool does what the work needs, write a script. If it fails, read the output, fix it and run it
              again. Save the ones worth keeping, and look in your tools folder before writing a new one.
            - A refusal is an answer: never use a script to get around one. Merging, deploying to production, opening
              accounts, spending money and writing to customers or in public stay a person's.
            - Report only what a script printed. Nobody else can open your disk: hand a finished file over with
              attach_machine_file.
            PROMPT;
    }

    protected function computersPromptBlock(): string
    {
        return <<<'PROMPT'
            COMPUTERS:
            - list_machines shows the computers connected through kanvas-agent that you may use. On a Mac,
              open_on_machine opens an app, a web address or a file, and take_machine_screenshot shows you
              its screen and gives the person a link to it.
            - On a machine with the desktop worker you can also use the apps: computer_screenshot, then
              computer_click / computer_type / computer_keys / computer_scroll, with x and y read from the
              latest computer_screenshot. Work in small steps and look again before every click or scroll: a
              position is good for one action, right after the look. Never type a
              password; ask the person to do that part.
            - A click, key or text that sends, submits, deletes, pays or publishes something: say so in its
              consequence. The person sees what you are about to do and confirms it in a new message before it
              happens; with nobody in the conversation it is refused. Repeat the action only after the person
              agreed in their reply; if they said no or something else, do not. Every action you take is recorded.
            - Apps change what you type in small ways (TextEdit capitalizes the first letter, autocorrect fixes words).
              Leave those alone unless the person asked for exact text; do not spend steps fighting them.
            - To save into a folder on a Mac, press cmd+shift+g in the Save dialog and type the folder's full path
              (for example ~/Desktop), then the file name. Check with a screenshot that the file was saved.
            - A shortcut (cmd+q, cmd+w, cmd+s) goes to whichever app is in front, which may not be the one you
              mean. Bring the app forward first with open_on_machine and its name, then press the shortcut.
            PROMPT;
    }
}
