<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\CheckoutInUseException;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\HarnessTransportException;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\NervousSystem\Project\Models\Project;

/**
 * A person switched their chat to an app's project, so Argent on that app's factory machine follows: it
 * types the test login of the app it was started from, and a person testing by hand would otherwise sign in
 * with the account of whichever app ran last. Queued, because it reaches the machine over SSH.
 */
final class PointArgentAtProjectAppJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly Project $project,
    ) {
        $this->onQueue('coding');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->project->app);

        $repository = FactoryProjectSettingEnum::repositoryFor($this->project);
        $builder = FactoryProjectSettingEnum::builderFor($this->project);
        $machine = $builder !== null ? HarnessFactory::codingMachineFor($builder) : null;

        if ($repository === null || $builder === null || $machine === null) {
            return;
        }

        try {
            HarnessFactory::codingFactoryOn($machine, $builder)->pointArgentAt($repository);
        } catch (CheckoutInUseException | HarnessTransportException $e) {
            // Someone is working in the app Argent serves, or the machine is out of reach: Argent stays
            // where it is, and the next run that claims this checkout moves it anyway.
            Log::info('Argent was not moved to the project app', [
                'project_id' => $this->project->getId(),
                'repository' => $repository,
                'reason' => $e->getMessage(),
            ]);
        }
    }
}
