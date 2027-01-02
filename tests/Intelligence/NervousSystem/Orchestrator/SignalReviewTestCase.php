<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RequestSignalTriageAction;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingDecision;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Signals\Actions\StoreSignalFileAction;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Tests\Intelligence\NervousSystem\Orchestrator\Concerns\MakesMeetingRoutingFixtures;
use Tests\TestCase;

abstract class SignalReviewTestCase extends TestCase
{
    use DatabaseTransactions;
    use MakesMeetingRoutingFixtures {
        testUser as protected;
        freshCompany as protected;
        makeProject as protected;
        meetingSignal as protected;
        meetingPayload as protected;
        callFor as protected;
        agentOfType as protected;
    }

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social', 'workflow', 'crm'];
    protected ReceiverWebhook $receiver;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Notification::fake();
        $this->fakeFileStorage();
        $this->receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $this->testUser()->getCurrentCompany(),
            $this->testUser(),
            ['signal_source' => 'read_ai'],
        );
    }

    protected function project(string $title): Project
    {
        return $this->makeProject(
            $this->receiver->app,
            $this->receiver->company,
            $this->testUser(),
            $title,
        );
    }

    protected function provision(): Project
    {
        $inbox = $this->project('Inbox');
        $this->receiver->configuration = [
            'inbox_project_id' => $inbox->getId(),
            'orchestrator_agent_id' => $inbox->agent_id,
        ] + $this->receiver->configuration;
        $this->receiver->saveQuietly();

        return $inbox;
    }

    protected function hold(?Project $suggestion = null): SignalReview
    {
        $signal = $this->meetingSignal(['participant@example.test']);
        $held = [[$signal->segment('First', ' Exact text. ', 1), RoutingDecision::triage(0, 'unmatched')]];
        if ($suggestion) {
            $held[] = [
                $signal->segment('Second', 'Other text.', 2),
                RoutingDecision::approval($suggestion, 0.5, 'confirmation_required'),
            ];
        }
        $result = new RequestSignalTriageAction($this->receiver)->execute(
            $signal,
            $held,
            new StoreSignalFileAction($signal, $this->receiver),
        );

        return SignalReview::query()->findOrFail($result['review_id']);
    }
}
