<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\ShortIo\Enums\ConfigurationEnum as ShortIoConfigurationEnum;
use Kanvas\Intelligence\Agents\Neuron\Tools\Common\ShortenLinkTool;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

/**
 * Every test takes a fresh company: settings land in Redis and never roll back.
 */
final class ShortenLinkToolTest extends TestCase
{
    private const string LONG_URL = 'https://docs.example.com/guides/funding?ref=agent';

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Companies::factory()->create();
    }

    public function testALinkIsShortenedThroughTheCompanyService(): void
    {
        Http::fake(['api.short.io/links' => Http::response(['shortURL' => 'https://go.example.com/abc'])]);
        $this->company->setEncrypted(ShortIoConfigurationEnum::API_KEY->value, 'company-key');
        $this->company->set(ShortIoConfigurationEnum::DOMAIN->value, 'go.example.com');

        $result = $this->shorten(' ' . self::LONG_URL . ' ');

        $this->assertSame(
            ['status' => 'success', 'url' => 'https://go.example.com/abc', 'shortened' => true],
            $result
        );
        Http::assertSent(fn (Request $request): bool => $request['originalURL'] === self::LONG_URL
            && $request->hasHeader('Authorization', 'company-key'));
    }

    public function testAFailedShortenGivesBackTheOriginalLink(): void
    {
        Http::fake(['api.short.io/links' => Http::response(['error' => 'down'], 503)]);
        $this->company->setEncrypted(ShortIoConfigurationEnum::API_KEY->value, 'company-key');

        $this->assertSame(
            ['status' => 'success', 'url' => self::LONG_URL, 'shortened' => false],
            $this->shorten(self::LONG_URL)
        );
    }

    public function testAnythingButAWebLinkIsRefusedWithoutCallingTheService(): void
    {
        Http::fake();

        foreach ([null, '', 'go to our site', 'javascript:alert(1)', 'ftp://files.example.com/a', 'www.example.com'] as $url) {
            $this->assertSame('error', $this->shorten($url)['status']);
        }
        Http::assertNothingSent();
    }

    /**
     * @return array<string, mixed>
     */
    private function shorten(?string $url): array
    {
        /** @var Users $user */
        $user = auth()->user();

        return new ShortenLinkTool()
            ->withContext(app(Apps::class), $this->company, $user)
            ->__invoke(url: $url);
    }
}
