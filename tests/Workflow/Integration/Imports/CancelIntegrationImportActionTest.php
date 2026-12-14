<?php

declare(strict_types=1);

namespace Tests\Workflow\Integration\Imports;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Integrations\Imports\Actions\CancelIntegrationImportAction;
use Kanvas\Workflow\Integrations\Imports\Actions\StartIntegrationImportAction;
use Kanvas\Workflow\Integrations\Imports\Enums\IntegrationImportStatusEnum;
use Kanvas\Workflow\Integrations\Imports\Models\IntegrationImport;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Tests\Connectors\Traits\HasThrowawayCompany;
use Tests\TestCase;
use Tests\Workflow\Integration\Imports\Fakes\FakeImportRegistry;

final class CancelIntegrationImportActionTest extends TestCase
{
    use DatabaseTransactions;
    use HasThrowawayCompany;
    use ImportsTestSetup;

    protected $connectionsToTransact = [null, 'ecosystem', 'workflow'];

    private IntegrationsCompany $row;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        FakeImportRegistry::reset();
        $this->row = $this->createIntegrationRows();
    }

    public function testCancelsTheQueuedRunAndANewStartIsAccepted(): void
    {
        $run = $this->start();

        $cancelled = $this->cancel('plain');

        $this->assertSame($run->getId(), $cancelled->getId());
        $this->assertSame(IntegrationImportStatusEnum::CANCELLED, $run->fresh()->status);
        $this->assertNotNull($run->fresh()->finished_at);
        $this->assertSame(IntegrationImportStatusEnum::QUEUED, $this->start()->status);
    }

    public function testCancelsAStaleRunningRun(): void
    {
        $run = $this->start();
        $run->markRunning(10);
        IntegrationImport::query()
            ->whereKey($run->getId())
            ->update(['updated_at' => Carbon::now()->subHours(IntegrationImport::STALE_AFTER_HOURS + 1)]);

        $this->cancel('plain');

        $this->assertSame(IntegrationImportStatusEnum::CANCELLED, $run->fresh()->status);
    }

    public function testCancelsWhenTheIntegrationWasDisconnected(): void
    {
        $run = $this->start();
        $this->row->is_active = false;
        $this->row->save();

        $this->cancel('plain');

        $this->assertSame(IntegrationImportStatusEnum::CANCELLED, $run->fresh()->status);
    }

    public function testRefusesWhenNothingWasImported(): void
    {
        $this->assertRefused('There is no plain import in progress.', 'plain');
    }

    public function testRefusesWhenTheLastRunIsFinished(): void
    {
        $this->start()->complete();

        $this->assertRefused('There is no plain import in progress.', 'plain');
    }

    public function testRefusesWhileAStartHoldsTheLock(): void
    {
        $lock = IntegrationImport::lockFor($this->row, 'plain');
        $this->assertTrue($lock->get());

        try {
            $this->assertRefused('The plain import is still starting. Try again in a moment.', 'plain');
        } finally {
            $lock->release();
        }
    }

    public function testOnlyTheGivenEntityIsCancelled(): void
    {
        $plain = $this->start();
        $whole = $this->start('whole');

        $this->cancel('plain');

        $this->assertSame(IntegrationImportStatusEnum::CANCELLED, $plain->fresh()->status);
        $this->assertSame(IntegrationImportStatusEnum::QUEUED, $whole->fresh()->status);
    }

    private function start(string $entity = 'plain'): IntegrationImport
    {
        return new StartIntegrationImportAction($this->row, Users::getById(auth()->id()), $entity)->execute();
    }

    private function cancel(string $entity): IntegrationImport
    {
        return new CancelIntegrationImportAction($this->row, $entity)->execute();
    }

    private function assertRefused(string $message, string $entity): void
    {
        try {
            $this->cancel($entity);
            $this->fail('Expected a refusal: ' . $message);
        } catch (ValidationException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }
}
