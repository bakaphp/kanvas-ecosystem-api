<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Actions\DownloadLeadsFromSessionAction;
use Kanvas\Connectors\VinSolution\Actions\ImportLeadAction;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Exceptions\SessionExpiredException;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Connectors\VinSolution\Leads\DeskLogClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Mockery;
use Override;
use Tests\TestCase;

final class DownloadLeadsFromSessionActionTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'mysql', 'ecosystem', 'crm', 'social'];

    private Companies $company;
    private int $vinLeadId;
    /** @var list<array{row: array, startConversation: bool}> */
    private array $imported = [];
    private bool $importFails = false;
    private ImportOutcomeEnum $outcome = ImportOutcomeEnum::CREATED;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->company = auth()->user()->getCurrentCompany();
        $this->company->timezone = 'America/Chicago';
        $this->vinLeadId = random_int(100_000_000, 999_999_999);
        Carbon::setTestNow('2026-01-02 02:10:00');
    }

    #[Override]
    protected function tearDown(): void
    {
        Cache::forget("vinsolution-desk-log:{$this->company->getId()}:{$this->vinLeadId}");
        Cache::forget("vinsolution-desk-log:{$this->company->getId()}:{$this->vinLeadId}:failures");
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testANewLeadIsImportedOnceUntilItsRowChanges(): void
    {
        $this->assertSame(1, $this->download([$this->row()])['created']);
        $this->assertSame(1, $this->download([$this->row()])['skipped']);
        $this->assertCount(1, $this->imported);

        $this->download([$this->row(['salesRepFirstName' => 'Alex'])]);
        $this->assertCount(2, $this->imported);
    }

    public function testTheRowBecomesTheOneTheImportKnows(): void
    {
        $this->download([$this->row()]);

        $this->assertSame(
            ['leadId' => $this->vinLeadId, 'leadType' => 'Internet', 'createdUtc' => '2026-01-02T01:59:00Z'],
            $this->imported[0]['row']
        );
        $this->assertTrue($this->imported[0]['startConversation']);
    }

    public function testAServiceLeadKeepsTheNameItsFilterReads(): void
    {
        $this->download([$this->row(['leadTypeName' => 'Service Leads'])]);

        $this->assertSame('Service', $this->imported[0]['row']['leadType']);
    }

    public function testALeadHoursOldGetsNoFirstMessage(): void
    {
        $this->download([$this->row(['createdLocal' => '2026-01-01T09:00:00'])]);

        $this->assertFalse($this->imported[0]['startConversation']);
    }

    public function testALeadWithNoCreationTimeGetsNoFirstMessage(): void
    {
        $this->download([$this->row(['createdLocal' => null])]);

        $this->assertFalse($this->imported[0]['startConversation']);
    }

    public function testAClosedLeadWeNeverHadIsLeftOut(): void
    {
        $this->download([$this->row(['leadStatusTypeId' => 4, 'leadStatusTypeName' => 'Bad'])]);

        $this->assertSame([], $this->imported);
    }

    public function testAnOldLeadIsReadAgainOnlyWhenItsStatusDiffers(): void
    {
        $lead = Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company->getId())
            ->create();
        $lead->set(CustomFieldEnum::LEADS->value, $this->vinLeadId);
        $name = (string) $lead->fresh()->statusName();

        $this->download([], [], [$this->row(['leadStatusTypeName' => $name])]);
        $this->assertSame([], $this->imported);

        $closed = $this->row(['leadStatusTypeId' => 2, 'leadStatusTypeName' => 'Status of another name']);
        $this->download([], [], [$closed]);
        $this->assertCount(1, $this->imported);
    }

    public function testALeadThatKeepsFailingIsNotRepeatedEveryRun(): void
    {
        $this->importFails = true;

        foreach (range(1, 3) as $run) {
            $this->assertSame(1, $this->download([$this->row()])['failed'], "run {$run}");
        }

        $this->assertSame(1, $this->download([$this->row()])['skipped']);
    }

    public function testALeadThatFailedOnceStillGetsItsFirstMessage(): void
    {
        $this->importFails = true;
        $this->download([$this->row()]);

        $this->importFails = false;
        Carbon::setTestNow(Carbon::now()->addMinutes(15));

        $this->assertSame(1, $this->download([$this->row()])['created']);
        $this->assertTrue($this->imported[0]['startConversation']);
    }

    public function testALeadThatWasNotBroughtInIsReadAgainInAnHour(): void
    {
        $this->outcome = ImportOutcomeEnum::SKIPPED;
        $this->download([$this->row()]);
        $this->download([$this->row()]);
        $this->assertCount(1, $this->imported);

        Carbon::setTestNow(Carbon::now()->addMinutes(61));
        $this->download([$this->row()]);
        $this->assertCount(2, $this->imported);
    }

    public function testAnExpiredSessionIsNotAnEmptyDay(): void
    {
        $this->expectException(SessionExpiredException::class);

        $this->action([new Response(302, ['Location' => '/login'])])->execute(true);
    }

    public function testARefusedSessionIsAnExpiredOne(): void
    {
        $this->expectException(SessionExpiredException::class);

        $this->action([new Response(403)])->execute(true);
    }

    public function testBeingToldToSlowDownIsNotAnExpiredSession(): void
    {
        $this->expectException(ClientException::class);

        $this->action([new Response(429)])->execute(true);
    }

    public function testACutListIsAFailureAndTheOtherDaysAreStillRead(): void
    {
        $counts = $this->action([
            new Response(200, [], '{"entries":[],"isLimited":true}'),
            new Response(200, [], (string) json_encode(['entries' => [$this->row()]])),
        ])->execute(true);

        $this->assertSame(1, $counts['failed']);
        $this->assertSame(1, $counts['created']);
    }

    public function testAMaintenancePageIsNotAnExpiredSession(): void
    {
        $this->expectException(VinSolutionException::class);

        $this->action([new Response(200, [], '<html>Back soon</html>')])->execute(true);
    }

    public function testASignInFormIsAnExpiredSession(): void
    {
        $this->expectException(SessionExpiredException::class);

        $this->action([new Response(200, [], '<form><input type="password"></form>')])->execute(true);
    }

    private function download(array ...$days): array
    {
        $days = array_pad($days, 2, []);

        return $this->action(array_map(
            fn (array $rows): Response => new Response(200, [], (string) json_encode(['entries' => $rows])),
            $days
        ))->execute(startConversation: true, days: count($days) - 1);
    }

    private function action(array $responses): DownloadLeadsFromSessionAction
    {
        $session = Mockery::mock(SessionTokenService::class);
        $session->shouldReceive('cookies')->andReturn('ASP.NET_SessionId=x');

        $import = Mockery::mock(ImportLeadAction::class);
        $import->shouldReceive('execute')->andReturnUsing(
            function (array $row, bool $startConversation): ImportOutcomeEnum {
                if ($this->importFails) {
                    throw new VinSolutionException('Not this one');
                }

                $this->imported[] = ['row' => $row, 'startConversation' => $startConversation];

                return $this->outcome;
            }
        );

        $client = new DeskLogClient(
            new GuzzleClient(['handler' => HandlerStack::create(new MockHandler($responses))])
        );
        $action = new class (
            app(Apps::class),
            $this->company,
            auth()->user(),
            $client,
            $session
        ) extends DownloadLeadsFromSessionAction {
            public ImportLeadAction $import;

            #[Override]
            protected function importAction(): ImportLeadAction
            {
                return $this->import;
            }
        };
        $action->import = $import;

        return $action;
    }

    private function row(array $overrides = []): array
    {
        return [
            'autoLeadId' => $this->vinLeadId,
            'globalCustomerId' => 800200300,
            'fullName' => 'Pat Example',
            'leadTypeId' => 1,
            'leadTypeName' => 'Internet Lead',
            'leadStatusTypeId' => 1,
            'leadStatusTypeName' => 'Active',
            'createdLocal' => '2026-01-01T19:59:00',
            ...$overrides,
        ];
    }
}
