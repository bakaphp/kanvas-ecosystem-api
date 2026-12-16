<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Services\BedrockClientService;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Tests\Stubs\Auth\InMemorySettingsApp;
use Tests\TestCase;

/**
 * A document is read on Sonnet whatever the app runs on, because the app's model left lines out of a long PO.
 */
final class DocumentReadLlmTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.providers.bedrock.key' => 'platform-bedrock-key']);
    }

    public function testUnsetReadsOnSonnetEvenOnAGeminiApp(): void
    {
        $app = InMemorySettingsApp::withSettings([
            ConfigurationEnum::AI_PROVIDER->value => AgentLlmProviderEnum::GEMINI->value,
        ]);

        $llm = AgentProviderService::documentReadLlm($app);

        $this->assertSame(AgentLlmProviderEnum::BEDROCK, $llm->name);
        $this->assertSame(BedrockClientService::DOCUMENT_READ_MODEL, $llm->model);
    }

    public function testWithNoBedrockKeyTheAppsOwnProviderReads(): void
    {
        config(['ai.providers.bedrock.key' => null]);
        $app = InMemorySettingsApp::withSettings([
            ConfigurationEnum::AI_PROVIDER->value => AgentLlmProviderEnum::GEMINI->value,
        ]);

        $this->assertEquals(AgentProviderService::llmForApp($app), AgentProviderService::documentReadLlm($app));

        $app->set(ConfigurationEnum::BEDROCK_KEY->value, 'tenant-bedrock-key');
        $this->assertSame(
            BedrockClientService::DOCUMENT_READ_MODEL,
            AgentProviderService::documentReadLlm($app)->model,
            'The app\'s own Bedrock key is enough.'
        );
    }

    public function testWithNoBedrockKeyAnAppOnTheBedrockDefaultReadsOnGemini(): void
    {
        config(['ai.providers.bedrock.key' => null, 'ai.default' => AgentLlmProviderEnum::BEDROCK->value]);
        $app = InMemorySettingsApp::withSettings([]);

        $llm = AgentProviderService::documentReadLlm($app);

        $this->assertSame(AgentLlmProviderEnum::GEMINI, $llm->name);
        $this->assertStringStartsWith('gemini', $llm->model);
    }

    public function testWithNoBedrockKeyAnAppThatChoseBedrockStaysOnIt(): void
    {
        config(['ai.providers.bedrock.key' => null]);
        $app = InMemorySettingsApp::withSettings([
            ConfigurationEnum::AI_PROVIDER->value => AgentLlmProviderEnum::BEDROCK->value,
        ]);

        $this->assertSame(AgentLlmProviderEnum::BEDROCK, AgentProviderService::documentReadLlm($app)->name);
    }

    public function testTheAppsOwnProviderSettingNeverReadsOnABedrockDefaultWithNoKey(): void
    {
        config(['ai.providers.bedrock.key' => null, 'ai.default' => AgentLlmProviderEnum::BEDROCK->value]);
        $app = InMemorySettingsApp::withSettings([
            ConfigurationEnum::DOCUMENT_READ_PROVIDER->value => AgentProviderService::APP_PROVIDER,
        ]);

        $this->assertSame(AgentLlmProviderEnum::GEMINI, AgentProviderService::documentReadLlm($app)->name);
    }

    public function testDefaultIsTheAppsOwnProviderAndModel(): void
    {
        $app = InMemorySettingsApp::withSettings([
            ConfigurationEnum::AI_PROVIDER->value => AgentLlmProviderEnum::BEDROCK->value,
            ConfigurationEnum::DOCUMENT_READ_PROVIDER->value => AgentProviderService::APP_PROVIDER,
        ]);

        $this->assertEquals(AgentProviderService::llmForApp($app), AgentProviderService::documentReadLlm($app));
    }

    public function testANamedGeminiNeverTakesTheBedrockAppsModel(): void
    {
        $app = InMemorySettingsApp::withSettings([
            ConfigurationEnum::AI_PROVIDER->value => AgentLlmProviderEnum::BEDROCK->value,
            ConfigurationEnum::AI_PROVIDER_MODEL->value => BedrockClientService::DEFAULT_MODEL,
            ConfigurationEnum::GEMINI_MODEL->value => 'gemini-tenant-model',
            ConfigurationEnum::DOCUMENT_READ_PROVIDER->value => AgentLlmProviderEnum::GEMINI->value,
        ]);

        $llm = AgentProviderService::documentReadLlm($app);

        $this->assertSame(AgentLlmProviderEnum::GEMINI, $llm->name);
        $this->assertSame('gemini-tenant-model', $llm->model);
    }

    public function testTheModelSettingAndACallersModelChooseTheModel(): void
    {
        $app = InMemorySettingsApp::withSettings([
            ConfigurationEnum::DOCUMENT_READ_MODEL->value => BedrockClientService::DEFAULT_FALLBACK_MODEL,
        ]);

        $this->assertSame(
            BedrockClientService::DEFAULT_FALLBACK_MODEL,
            AgentProviderService::documentReadLlm($app)->model
        );
        $this->assertSame('a-callers-model', AgentProviderService::documentReadLlm($app, 'a-callers-model')->model);
    }

    public function testAModelOfAnotherProviderOnBedrockReadsOnSonnetNotTheAppsDefault(): void
    {
        $app = InMemorySettingsApp::withSettings([
            ConfigurationEnum::DOCUMENT_READ_MODEL->value => AgentProviderService::DEFAULT_GEMINI_MODEL,
        ]);

        $this->assertSame(
            BedrockClientService::DOCUMENT_READ_MODEL,
            AgentProviderService::documentReadLlm($app)->model
        );
    }
}
