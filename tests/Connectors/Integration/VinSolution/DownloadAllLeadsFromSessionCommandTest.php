<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use App\Console\Commands\Connectors\VinSolution\DownloadAllLeadsCommand;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Actions\DownloadLeadsFromSessionAction;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Exceptions\SessionExpiredException;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Users\Models\Users;
use Mockery;
use Override;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;
use Throwable;

final class DownloadAllLeadsFromSessionCommandTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'mysql', 'ecosystem'];

    private Companies $company;
    /** @var list<int> */
    private array $days = [];
    private ?Throwable $failure = null;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-01-02 12:00:00');
        $this->company = auth()->user()->getCurrentCompany();
        $this->company->set(ConfigurationEnum::SESSION_COOKIES->value, 'ASP.NET_SessionId=x');
        $this->forgetRuns();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->company->del(ConfigurationEnum::SESSION_COOKIES->value);
        $this->forgetRuns();
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testTheMonthIsReadOnceADayAndTheRestOfTheRunsAreShort(): void
    {
        $this->download();
        $this->download();
        $this->assertSame([30], $this->days, 'a run minutes later does not read again');

        $this->travelAQuarterHour();
        $this->download();
        $this->assertSame([30, 1], $this->days);
    }

    public function testAMonthThatFailedIsReadAgainByTheNextRun(): void
    {
        $this->failure = new VinSolutionException('VinSolutions is down');

        try {
            $this->download();
            $this->fail('A failure that is not the sign-in has to reach the caller');
        } catch (VinSolutionException) {
        }

        $this->failure = new SessionExpiredException();
        $this->travelAQuarterHour();
        $this->download();

        $this->failure = null;
        $this->travelAQuarterHour();
        $this->download();

        $this->assertSame([30, 30, 30], $this->days);
    }

    public function testACompanyWithNoSessionIsNotRead(): void
    {
        $this->company->del(ConfigurationEnum::SESSION_COOKIES->value);

        $this->download();

        $this->assertSame([], $this->days);
    }

    private function travelAQuarterHour(): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes(15));
        // The lock lives in the cache's own clock, which the test clock may not move.
        Cache::forget($this->key());
    }

    private function forgetRuns(): void
    {
        Cache::forget($this->key());
        Cache::forget($this->key() . ':2026-01-02');
    }

    private function key(): string
    {
        return "vinsolution-session-download:{$this->company->getId()}";
    }

    private function download(): void
    {
        $action = Mockery::mock(DownloadLeadsFromSessionAction::class);
        $action->shouldReceive('execute')->andReturnUsing(function (bool $startConversation, int $days): array {
            $this->days[] = $days;

            if ($this->failure !== null) {
                throw $this->failure;
            }

            return ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        });

        $command = new class () extends DownloadAllLeadsCommand {
            public DownloadLeadsFromSessionAction $action;

            public function readCompany(Apps $app, Companies $company, Users $user): void
            {
                $this->downloadFromSession($app, $company, $user);
            }

            #[Override]
            public function option($key = null)
            {
                return '1';
            }

            #[Override]
            protected function sessionDownload(
                Apps $app,
                Companies $company,
                Users $user
            ): DownloadLeadsFromSessionAction {
                return $this->action;
            }
        };
        $command->action = $action;
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput()));
        $command->readCompany(app(Apps::class), $this->company, auth()->user());
    }
}
