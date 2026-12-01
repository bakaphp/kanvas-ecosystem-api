<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Intras;

use App\Console\Commands\Analytics\ReportingRebuildCommand;
use Illuminate\Contracts\Console\Kernel;
use Kanvas\Analytics\Reporting\Contracts\RefreshableReportInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Intras\Reporting\EjecutivoDefinition;
use Kanvas\Connectors\Intras\Reporting\FacilitadorDefinition;
use RuntimeException;
use Tests\TestCase;

final class ReportingRebuildCommandTest extends TestCase
{
    public function test_a_failed_report_does_not_stop_the_ones_after_it(): void
    {
        $command = new class () extends ReportingRebuildCommand {
            /** @var list<string> */
            public array $rebuilt = [];

            protected function definitions(Apps $app): array
            {
                return [
                    'ejecutivo' => new EjecutivoDefinition(),
                    'facilitador' => new FacilitadorDefinition(),
                ];
            }

            protected function rebuild(RefreshableReportInterface $definition, Apps $app, Companies $company): array
            {
                if ($definition->model() === 'ejecutivo') {
                    throw new RuntimeException('one bad row');
                }

                $this->rebuilt[] = $definition->model();

                return [3, 0];
            }
        };

        $this->app->make(Kernel::class)->registerCommand($command);

        $exitCode = $this->artisan('kanvas:reporting-rebuild', [
            'app_id' => app(Apps::class)->getId(),
            '--company' => static::$cachedUser->getCurrentCompany()->getId(),
        ])
            ->expectsOutputToContain('ejecutivo failed: one bad row')
            ->expectsOutputToContain('1 report rebuild(s) failed')
            ->run();

        $this->assertSame(1, $exitCode, 'a run with a failed report still exits non-zero');
        $this->assertSame(['facilitador'], $command->rebuilt);
    }
}
