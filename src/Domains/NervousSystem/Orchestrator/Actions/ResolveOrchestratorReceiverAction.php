<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;
use Kanvas\Workflow\Models\ReceiverWebhook;

/**
 * The company's one orchestrator receiver, which every signal source posts to; provisions the
 * orchestrator when the company has none, with `$source` as the receiver's configured source.
 */
class ResolveOrchestratorReceiverAction
{
    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
        private readonly SignalSourceEnum $source,
    ) {
    }

    public function execute(): ReceiverWebhook
    {
        $receiver = $this->find();

        if ($receiver === null) {
            new EnsureCompanyOrchestratorAgentAction($this->app, $this->company, $this->source)->execute();
            $receiver = $this->find();
        }

        return $receiver
            ?? throw new ValidationException('The company orchestrator has no receiver to send signals to.');
    }

    private function find(): ?ReceiverWebhook
    {
        return ReceiverWebhook::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->forJob(ProcessOrchestratorSignalJob::class)
            ->first();
    }
}
