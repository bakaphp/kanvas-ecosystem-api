<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\Companies;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Tavily\Enums\ConfigurationEnum as TavilyConfigurationEnum;
use Kanvas\Intelligence\Knowledge\Enums\KnowledgeUrlScopeEnum;
use Kanvas\Intelligence\Knowledge\Jobs\IndexCompanyKnowledgeUrlJob;
use Kanvas\Intelligence\Knowledge\Jobs\PruneCompanyKnowledgeJob;
use Kanvas\Intelligence\Knowledge\Services\CompanyKnowledgeService;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\ManagesAppSettings;
use Tests\Traits\ReadsOnboardingGraphQL;

/**
 * Serial: writes a company setting and the app's Tavily key, shared Redis state across paratest processes.
 */
#[Group('serial')]
final class CompanyKnowledgeUrlsTest extends TestCase
{
    use DatabaseTransactions;
    use ManagesAppSettings {
        tearDown as restoreAppSettings;
    }
    use ReadsOnboardingGraphQL;

    protected $connectionsToTransact = [null, 'ecosystem'];

    private const string ADD = 'mutation($url: String!) { addCompanyKnowledgeUrl(url: $url) { url scope status chunks error } }';
    private const string ADD_SITE = 'mutation($url: String!, $max: Int) {
        addCompanyKnowledgeUrl(url: $url, scope: SITE, max_pages: $max) { url scope status pages }
    }';
    private const string LIST = 'query { companyKnowledgeUrls { url status } }';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->rememberAppSettings(TavilyConfigurationEnum::TAVILY_API_KEY->value);
    }

    protected function tearDown(): void
    {
        $this->currentCompany()->del(CompanyKnowledgeService::URLS_SETTING);

        $this->restoreAppSettings();
    }

    public function testAddingAUrlRecordsItPendingAndQueuesIndexing(): void
    {
        $added = $this->graphQLData($this->graphQL(self::ADD, ['url' => 'example.com/catalog']), 'addCompanyKnowledgeUrl');

        $this->assertSame('https://example.com/catalog', $added['url']);
        $this->assertSame('PENDING', $added['status']);
        $this->assertSame('PAGE', $added['scope']);

        $listed = $this->graphQLData($this->graphQL(self::LIST), 'companyKnowledgeUrls');
        $this->assertSame(['https://example.com/catalog'], array_column($listed, 'url'));

        Queue::assertPushed(IndexCompanyKnowledgeUrlJob::class, fn (IndexCompanyKnowledgeUrlJob $job): bool => $job->queue === 'onboarding'
            && $job->url === 'https://example.com/catalog'
            && $job->scope === KnowledgeUrlScopeEnum::PAGE
            && $job->company->getId() === $this->currentCompany()->getId());
    }

    public function testAPrivateUrlIsRefused(): void
    {
        $response = $this->graphQL(self::ADD, ['url' => 'http://10.0.0.8/admin']);

        $this->assertNull($response->json('data.addCompanyKnowledgeUrl'));
        $this->assertNotEmpty($response->json('errors'));
        Queue::assertNotPushed(IndexCompanyKnowledgeUrlJob::class);
    }

    public function testRemovingAUrlDropsItAndQueuesThePrune(): void
    {
        $this->graphQL(self::ADD, ['url' => 'https://example.com/pricing'])->assertSuccessful();

        $response = $this->graphQL('mutation($url: String!) { removeCompanyKnowledgeUrl(url: $url) }', ['url' => 'https://example.com/pricing']);
        $this->assertTrue($response->json('data.removeCompanyKnowledgeUrl'), json_encode($response->json()));

        $this->assertSame([], $this->graphQLData($this->graphQL(self::LIST), 'companyKnowledgeUrls'));
        Queue::assertPushed(PruneCompanyKnowledgeJob::class, fn (PruneCompanyKnowledgeJob $job): bool => $job->sourceType === CompanyKnowledgeService::SOURCE_TYPE_URL
            && $job->sourceNames === ['https://example.com/pricing']);
    }

    public function testASiteIsQueuedWithItsPageCapClamped(): void
    {
        app(Apps::class)->set(TavilyConfigurationEnum::TAVILY_API_KEY->value, 'tvly-test-key');

        $added = $this->graphQLData(
            $this->graphQL(self::ADD_SITE, ['url' => 'https://example.com/normativas', 'max' => 5000]),
            'addCompanyKnowledgeUrl'
        );

        $this->assertSame('SITE', $added['scope']);
        $this->assertSame('PENDING', $added['status']);
        $this->assertSame(0, $added['pages']);
        Queue::assertPushed(IndexCompanyKnowledgeUrlJob::class, fn (IndexCompanyKnowledgeUrlJob $job): bool => $job->scope === KnowledgeUrlScopeEnum::SITE
            && $job->maxPages === CompanyKnowledgeService::SITE_MAX_PAGES
            && $job->url === 'https://example.com/normativas');
    }

    public function testASiteWithoutATavilyKeyIsRefused(): void
    {
        app(Apps::class)->del(TavilyConfigurationEnum::TAVILY_API_KEY->value);

        $response = $this->graphQL(self::ADD_SITE, ['url' => 'https://example.com/normativas']);

        $this->assertNull($response->json('data.addCompanyKnowledgeUrl'));
        $this->assertStringContainsString('Tavily', (string) $response->json('errors.0.message'));
        Queue::assertNotPushed(IndexCompanyKnowledgeUrlJob::class);
    }

    public function testRemovingASitePrunesEveryIndexedPage(): void
    {
        $url = 'https://example.com/normativas';
        new CompanyKnowledgeService()->recordUrl($this->currentCompany(), $url, [
            'scope' => KnowledgeUrlScopeEnum::SITE->value,
            'status' => 'indexed',
            'page_urls' => [$url, $url . '/ley-64-00', $url . '/ruido'],
        ]);

        $response = $this->graphQL('mutation($url: String!) { removeCompanyKnowledgeUrl(url: $url) }', ['url' => $url]);
        $this->assertTrue($response->json('data.removeCompanyKnowledgeUrl'), json_encode($response->json()));

        Queue::assertPushed(PruneCompanyKnowledgeJob::class, fn (PruneCompanyKnowledgeJob $job): bool => $job->sourceNames === [
            $url,
            $url . '/ley-64-00',
            $url . '/ruido',
        ]);
    }
}
