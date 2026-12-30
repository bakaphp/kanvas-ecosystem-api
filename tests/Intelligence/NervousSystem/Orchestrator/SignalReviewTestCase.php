<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RequestSignalTriageAction;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingDecision;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Tests\Intelligence\NervousSystem\Orchestrator\Concerns\MakesMeetingRoutingFixtures;
use Tests\TestCase;

abstract class SignalReviewTestCase extends TestCase
{
    use DatabaseTransactions;
    use MakesMeetingRoutingFixtures {
        callFor as protected;
    }

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social', 'workflow', 'crm', 'hr'];
    protected ReceiverWebhook $receiver;
    protected InboundSignal $signal;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Notification::fake();
        $this->fakeFileStorage();
        $user = $this->testUser();
        $this->receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            ['signal_source' => 'read_ai', 'destinations' => ['project']],
        );
        $this->signal = $this->meetingSignal(['test@example.test']);
    }

    protected function project(string $name, bool $otherCompany = false): Project
    {
        return $this->makeProject(
            $this->receiver->app,
            $otherCompany ? $this->freshCompany() : $this->receiver->company,
            $this->testUser(),
            $name,
        );
    }

    protected function attachInbox(): Project
    {
        $inbox = $this->project('Inbox');
        $this->receiver->configuration = [
            'inbox_project_id' => $inbox->getId(),
            'orchestrator_agent_id' => $inbox->agent_id,
        ] + $this->receiver->configuration;
        $this->receiver->saveOrFail();

        return $inbox;
    }

    protected function hold(): SignalReview
    {
        $result = new RequestSignalTriageAction($this->receiver)->execute($this->signal, [
            [$this->signal->segment('First', 'First held text', 1), RoutingDecision::triage(0.1, 'private explanation')],
            [$this->signal->segment('Second', 'Second held text', 2), RoutingDecision::triage(0, 'no_selection')],
        ]);

        return SignalReview::query()->findOrFail($result['results'][0]['review_id']);
    }
}
