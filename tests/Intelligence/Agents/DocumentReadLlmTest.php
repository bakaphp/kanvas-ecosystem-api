<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Closure;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Services\BedrockClientService;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * A document is read on Sonnet whatever the app runs on, because the app's model left lines out of a long PO.
 */
#[Group('serial')]
final class DocumentReadLlmTest extends TestCase
{
    public function testUnsetReadsOnSonnetEvenOnAGeminiApp(): void
    {
        $settings = [ConfigurationEnum::AI_PROVIDER->value => AgentLlmProviderEnum::GEMINI->value];

        $this->withSettings($settings, function (Apps $app): void {
            $llm = AgentProviderService::documentReadLlm($app);

            $this->assertSame(AgentLlmProviderEnum::BEDROCK, $llm->name);
            $this->assertSame(BedrockClientService::DOCUMENT_READ_MODEL, $llm->model);
        });
    }

    public function testDefaultIsTheAppsOwnProviderAndModel(): void
    {
        $this->withSettings([
            ConfigurationEnum::AI_PROVIDER->value => AgentLlmProviderEnum::BEDROCK->value,
            ConfigurationEnum::DOCUMENT_READ_PROVIDER->value => AgentProviderService::APP_PROVIDER,
        ], function (Apps $app): void {
            $this->assertEquals(AgentProviderService::llmForApp($app), AgentProviderService::documentReadLlm($app));
        });
    }

    public function testANamedGeminiNeverTakesTheBedrockAppsModel(): void
    {
        $this->withSettings([
            ConfigurationEnum::AI_PROVIDER->value => AgentLlmProviderEnum::BEDROCK->value,
            ConfigurationEnum::AI_PROVIDER_MODEL->value => 'global.anthropic.claude-haiku-5-5',
            ConfigurationEnum::GEMINI_MODEL->value => 'gemini-tenant-model',
            ConfigurationEnum::DOCUMENT_READ_PROVIDER->value => AgentLlmProviderEnum::GEMINI->value,
        ], function (Apps $app): void {
            $llm = AgentProviderService::documentReadLlm($app);

            $this->assertSame(AgentLlmProviderEnum::GEMINI, $llm->name);
            $this->assertSame('gemini-tenant-model', $llm->model);
        });
    }

    public function testTheModelSettingAndACallersModelChooseTheModel(): void
    {
        $this->withSettings([
            ConfigurationEnum::DOCUMENT_READ_PROVIDER->value => AgentLlmProviderEnum::BEDROCK->value,
            ConfigurationEnum::DOCUMENT_READ_MODEL->value => 'global.amazon.nova-2-lite-v1:0',
        ], function (Apps $app): void {
            $this->assertSame('global.amazon.nova-2-lite-v1:0', AgentProviderService::documentReadLlm($app)->model);
            $this->assertSame('a-callers-model', AgentProviderService::documentReadLlm($app, 'a-callers-model')->model);
        });
    }

    /**
     * App settings live in Redis and on a connection no test rolls back, so they are put back by hand.
     *
     * @param array<string, string> $settings
     */
    private function withSettings(array $settings, Closure $test): void
    {
        $app = app(Apps::class);
        $keys = [
            ConfigurationEnum::AI_PROVIDER->value,
            ConfigurationEnum::AI_PROVIDER_MODEL->value,
            ConfigurationEnum::GEMINI_MODEL->value,
            ConfigurationEnum::DOCUMENT_READ_PROVIDER->value,
            ConfigurationEnum::DOCUMENT_READ_MODEL->value,
        ];
        $original = [];

        foreach ($keys as $key) {
            $original[$key] = $app->get($key);
            $app->del($key);
        }

        try {
            foreach ($settings as $key => $value) {
                $app->set($key, $value);
            }

            $test($app);
        } finally {
            foreach ($original as $key => $value) {
                $value === null || $value === '' ? $app->del($key) : $app->set($key, $value);
            }
        }
    }
}
