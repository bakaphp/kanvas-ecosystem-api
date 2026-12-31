<?php

declare(strict_types=1);

namespace Tests\Social\Integration;

use App\Console\Commands\Social\AddGaryForceAcuraGoogleLinkCommand;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\ContentEngine\Reviews\Models\CompanyReviewType;
use Kanvas\ContentEngine\Reviews\Models\ReviewType;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

final class AddGaryForceAcuraGoogleLinkCommandTest extends TestCase
{
    use DatabaseTransactions;

    private const LINK = 'https://search.google.com/local/writereview?placeid=ChIJWWQmhuh7ZIgR0Em-Xs0T8IM';

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'content_engine'];

    private int $companyId;
    private int $branchId;
    private int $typeId;

    protected function setUp(): void
    {
        parent::setUp();

        // These tables are absent from the test schema. Temporary tables die with the connection.
        $schema = Schema::connection('content_engine');
        $schema->create(
            'review_types',
            function (Blueprint $table): void {
                $table->temporary();
                $table->id();
                $table->string('name');
            }
        );
        $schema->create(
            'companies_review_types',
            function (Blueprint $table): void {
                $table->temporary();
                $table->id();
                $table->unsignedBigInteger('companies_id');
                $table->unsignedBigInteger('companies_branches_id');
                $table->unsignedBigInteger('review_types_id');
                $table->string('link')->nullable();
                $table->json('config')->nullable();
            }
        );

        $this->companyId = Companies::factory()->create()->getId();
        $this->branchId = CompaniesBranches::factory()->create([
            'companies_id' => $this->companyId,
            'users_id' => auth()->id(),
        ])->getId();
        $this->typeId = ReviewType::query()->insertGetId(['name' => 'Google']);
    }

    public function testCreatesGoogleLinkWithNullConfigAndReportsGeneratedId(): void
    {
        $tester = $this->commandTester();
        $this->assertSame(0, $tester->execute([]));
        $row = CompanyReviewType::query()->sole();
        $this->assertSame($this->companyId, $row->companies_id);
        $this->assertSame($this->branchId, $row->companies_branches_id);
        $this->assertSame($this->typeId, $row->review_types_id);
        $this->assertSame(self::LINK, $row->link);
        $this->assertNull($row->getRawOriginal('config'));
        $this->assertStringContainsString("id: {$row->id}", $tester->getDisplay());
    }

    public function testRepeatedRunsKeepOneRowAndAcceptMixedCaseGoogle(): void
    {
        ReviewType::query()->whereKey($this->typeId)->toBase()->update(['name' => 'gOoGlE']);
        $tester = $this->commandTester();
        $this->assertSame(0, $tester->execute([]));
        $this->assertSame(0, $tester->execute([]));
        $this->assertSame(1, CompanyReviewType::query()->count());
    }

    public function testDryRunWritesNothing(): void
    {
        $tester = $this->commandTester();
        $this->assertSame(0, $tester->execute(['--dry-run' => true]));
        $this->assertStringContainsString('Would create', $tester->getDisplay());
        $this->assertFalse(CompanyReviewType::query()->exists());
    }

    public function testRejectsAnotherCompanysBranch(): void
    {
        $this->companyId = Companies::factory()->create()->getId();
        $this->assertSame(1, $this->commandTester()->execute([]));
        $this->assertFalse(CompanyReviewType::query()->exists());
    }

    public function testRejectsNonGoogleType(): void
    {
        ReviewType::query()->whereKey($this->typeId)->toBase()->update(['name' => 'Yelp']);
        $this->assertSame(1, $this->commandTester()->execute([]));
        $this->assertFalse(CompanyReviewType::query()->exists());
    }

    public function testDifferentLinkRequiresForceAndPreservesConfig(): void
    {
        $id = CompanyReviewType::query()->insertGetId([
            'companies_id' => $this->companyId,
            'companies_branches_id' => $this->branchId,
            'review_types_id' => $this->typeId,
            'link' => 'https://example.com/old',
            'config' => '{"keep":true}',
        ]);
        $tester = $this->commandTester();
        $this->assertSame(1, $tester->execute([]));
        $this->assertStringContainsString('--force', $tester->getDisplay());
        $this->assertSame('https://example.com/old', CompanyReviewType::query()->sole()->link);
        $this->assertSame(0, $tester->execute(['--force' => true, '--dry-run' => true]));
        $this->assertSame('https://example.com/old', CompanyReviewType::query()->sole()->link);
        $this->assertSame(0, $tester->execute(['--force' => true]));
        $row = CompanyReviewType::query()->sole();
        $this->assertSame($id, $row->id);
        $this->assertSame(self::LINK, $row->link);
        $this->assertSame(['keep' => true], $row->config);
    }

    private function commandTester(): CommandTester
    {
        $command = new AddGaryForceAcuraGoogleLinkCommand($this->companyId, $this->branchId, $this->typeId);
        $command->setLaravel($this->app);

        return new CommandTester($command);
    }
}
