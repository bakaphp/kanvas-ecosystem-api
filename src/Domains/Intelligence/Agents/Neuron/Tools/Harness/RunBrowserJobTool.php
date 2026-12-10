<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Harness;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\HarnessTransportException;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresAgentBrowser;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;
use Throwable;

/**
 * Hands web work to the agent's own logged-in browser: opencode with Playwright on its machine. The
 * conversation it is started from watches it, answers its questions and can stop it, and gets its files.
 */
#[AgentTool(name: 'Run Browser Job', category: 'productivity')]
class RunBrowserJobTool extends Tool implements RequiresSystemAgent, RequiresAgentBrowser
{
    use ReportsToolOutcome;

    protected string $name = 'run_browser_job';

    protected ?string $description = 'Do work on the web in a real, logged-in browser on your own computer: search '
        . 'and filter sites the company has accounts on (CoStar, Crexi, LoopNet, portals), export lists, read '
        . 'records and contact details, and return the result as files (CSV, Excel). It runs in the background '
        . 'and reports in this conversation as it goes; it can ask the person questions (a verification code) '
        . 'and they can answer, redirect or stop it by replying here. Use it when the person wants something '
        . 'found, pulled or exported from a website. Write the task as the person asked it, with every detail '
        . 'they gave (sites, places, dates, columns they want). Only one browser job runs in a conversation.';

    public function __construct(
        private readonly Agent $agent,
        private readonly ?Session $session = null,
        private readonly ?Users $requestedBy = null,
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
                name: 'task',
                type: PropertyType::STRING,
                description: 'The whole job: what to find, on which site, the filters (place, radius, dates, '
                    . 'property type), and what the file should contain. The browser agent sees only this.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(string $task): array
    {
        if ($this->session === null) {
            return $this->failed(
                'A browser job reports to the conversation it is started from, and this turn has none.',
                guidance: 'Nothing was started. Tell the person to ask for it from a chat with you.'
            );
        }

        $live = AgentTaskSession::liveAttendedBy($this->agent, $this->session);

        if ($live !== null) {
            return $this->noop(
                [
                    'job_id' => $live->task_id,
                    'message' => 'A browser job is already running in this conversation; the person\'s '
                        . 'messages go to it.',
                ],
                guidance: 'Do not start another. Tell the person it is still running and that they can reply '
                    . 'here to change it or say "stop".'
            );
        }

        try {
            $record = new DispatchHarnessTaskAction(
                agent: $this->agent,
                task: $task,
                requestedBy: $this->requestedBy,
                session: $this->session,
                expectsChanges: false,
                attended: true,
            )->execute();
        } catch (ValidationException $e) {
            return $this->failed($e->getMessage(), guidance: 'Nothing was started. Tell the person why.');
        } catch (HarnessTransportException $e) {
            report($e);

            return $this->failed(
                'The computer that runs the browser could not be reached.',
                guidance: 'Nothing was started. Tell the person the browser computer is not answering right now.'
            );
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'The browser job could not be started because of an internal error on our side.',
                guidance: 'Nothing was started. Tell the person it failed to start and that the team has been '
                    . 'notified. Do not quote any error text and do not retry in this turn.'
            );
        }

        return $this->ok(
            ['job_id' => $record->getId()],
            guidance: 'The job is running. Tell the person in one short line that you started it and that its '
                . 'progress, any question it has and the files will appear here, then end your turn. Do not '
                . 'check on it or describe results you do not have yet.'
        );
    }
}
