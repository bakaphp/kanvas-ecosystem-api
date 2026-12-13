<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Onboarding;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Onboarding\Actions\SelectOnboardingAreasAction;
use Kanvas\Companies\Onboarding\Models\OnboardingSection;
use Kanvas\Companies\Onboarding\Services\OnboardingStateService;
use Kanvas\Intelligence\Agents\Neuron\Accounting\AccountsPayableAgent;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
final class SeedOnboardingSectionsCommandTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem'];

    private const array CARDS = ['accounts_payable', 'accounts_receivable', 'sales', 'marketing', 'crm', 'inventory'];

    public function testSeedsGlobalJsonIdempotently(): void
    {
        $this->artisan('kanvas:onboarding:seed-sections', ['app' => 0])->run();

        $rows = OnboardingSection::query()->where('apps_id', 0)->whereIn('slug', self::CARDS)->get();
        $this->assertCount(6, $rows);
        $this->assertTrue($rows->firstWhere('slug', 'crm')->is_available);
        $this->assertFalse($rows->firstWhere('slug', 'marketing')->is_available);
        $this->assertSame('Polly', $rows->firstWhere('slug', 'crm')->config()->agents[0]['source_agent']);
        $this->assertSame('Pay my suppliers\' bills on time', $rows->firstWhere('slug', 'accounts_payable')->title);

        $this->artisan('kanvas:onboarding:seed-sections', ['app' => 0])->run();

        $this->assertSame(6, OnboardingSection::query()->where('apps_id', 0)->whereIn('slug', self::CARDS)->count());
    }

    public function testTheBlankCardComesFirstAndBringsOnlyGinny(): void
    {
        $this->artisan('kanvas:onboarding:seed-sections', ['app' => 0])->run();

        $blank = OnboardingSection::query()->where('apps_id', 0)->where('slug', 'blank')->firstOrFail();
        $this->assertTrue($blank->is_available);
        $this->assertSame([], $blank->config()->items(), 'the card has no assistant of its own');
        $this->assertNotSame([], $blank->config()->setupSteps, 'or completing it falls back to a one-task plan');
        $this->assertSame(
            (int) OnboardingSection::query()->where('apps_id', 0)->notDeleted()->min('display_order'),
            (int) $blank->display_order,
        );

        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $states = new OnboardingStateService();
        $row = $states->forCompany($app, $company, auth()->user());

        $card = collect($states->state($row)->areas)->firstWhere('slug', 'blank');
        $this->assertSame(['ginny'], array_column($card['items'], 'slug'));

        new SelectOnboardingAreasAction(
            $row,
            auth()->user(),
            ['blank'],
            'blank',
        )->execute();

        $state = $states->state($row->refresh());
        $this->assertSame('blank', $state->first_area);
        $this->assertSame(['ginny'], array_column(array_column($state->items, 'template'), 'slug'));
    }

    public function testCatalogAgentsNameTheirTypeHandlers(): void
    {
        $this->artisan('kanvas:onboarding:seed-sections', ['app' => 0])->run();

        $ap = OnboardingSection::query()->where('apps_id', 0)->where('slug', 'accounts_payable')->firstOrFail();
        $this->assertSame(AccountsPayableAgent::class, $ap->config()->agents[0]['agent_type']);
    }

    public function testSalesCardListsTheCompanyDefaultAgentsByTheirCodeNames(): void
    {
        $this->artisan('kanvas:onboarding:seed-sections', ['app' => 0])->run();

        $sales = OnboardingSection::query()->where('apps_id', 0)->where('slug', 'sales')->firstOrFail();
        $sources = array_column($sales->config()->agents, 'source_agent');

        $this->assertEqualsCanonicalizing(
            ['Sally', 'firstMessageEngagerAgent', 'FollowUpEngagerAgent', 'voiceOutreachAgent', 'Polly'],
            $sources,
        );
    }
}
