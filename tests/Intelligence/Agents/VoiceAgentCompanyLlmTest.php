<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentLlmConfig;
use Kanvas\Intelligence\Agents\Services\VoiceAgentSpecService;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Tests\TestCase;

/**
 * The company's backup and summary models for calls (voice_backup_llm_config_id,
 * voice_summary_llm_config_id) reach the voice runtime as models.backup_llm / models.summary_llm.
 */
final class VoiceAgentCompanyLlmTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'intelligence'];

    private Apps $testApp;
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testApp = app(Apps::class);
        $this->company = Companies::getById(auth()->user()->getCurrentCompany()->getId());
    }

    public function testUnsetSettingsSendNoBackupOrSummaryModel(): void
    {
        $models = $this->models($this->agent());

        $this->assertNull($models['backup_llm']);
        $this->assertNull($models['summary_llm']);
    }

    public function testCompanySettingsSendTheConfigsWithoutTheirKey(): void
    {
        $backup = $this->llmConfig(
            companyId: $this->company->getId(),
            model: 'gemini-2.5-flash',
            provider: AgentLlmProviderEnum::GEMINI,
        );
        $summary = $this->llmConfig(
            companyId: $this->company->getId(),
            model: 'openai/gpt-oss-120b',
            baseUri: 'https://openrouter.ai/api/v1',
        );
        $this->company->set(ConfigurationEnum::VOICE_BACKUP_LLM_CONFIG->value, $backup->getId());
        $this->company->set(ConfigurationEnum::VOICE_SUMMARY_LLM_CONFIG->value, $summary->getId());

        $models = $this->models($this->agent());

        $this->assertSame(
            [
                'provider' => AgentLlmProviderEnum::GEMINI->value,
                'model' => 'gemini-2.5-flash',
                'base_url' => null,
            ],
            $models['backup_llm']
        );
        $this->assertSame(
            [
                'provider' => AgentLlmProviderEnum::OPENAI_LIKE->value,
                'model' => 'openai/gpt-oss-120b',
                'base_url' => 'https://openrouter.ai/api/v1',
            ],
            $models['summary_llm']
        );
        $this->assertStringNotContainsString('secret-key', (string) json_encode($models));
    }

    public function testAGlobalConfigCounts(): void
    {
        $global = $this->llmConfig(companyId: 0, model: 'global-model');
        $this->company->set(ConfigurationEnum::VOICE_SUMMARY_LLM_CONFIG->value, $global->getId());

        $this->assertSame('global-model', $this->models($this->agent())['summary_llm']['model']);
    }

    public function testInactiveOrForeignConfigsAreNull(): void
    {
        $inactive = $this->llmConfig(companyId: $this->company->getId(), model: 'off', active: false);
        $foreign = $this->llmConfig(companyId: Companies::factory()->create()->getId(), model: 'theirs');
        $this->company->set(ConfigurationEnum::VOICE_BACKUP_LLM_CONFIG->value, $inactive->getId());
        $this->company->set(ConfigurationEnum::VOICE_SUMMARY_LLM_CONFIG->value, $foreign->getId());

        $models = $this->models($this->agent());

        $this->assertNull($models['backup_llm']);
        $this->assertNull($models['summary_llm']);
    }

    public function testABackupEqualToTheCallModelIsNull(): void
    {
        $config = $this->llmConfig(companyId: $this->company->getId(), model: 'openai/gpt-oss-120b');
        $this->company->set(ConfigurationEnum::VOICE_BACKUP_LLM_CONFIG->value, $config->getId());

        $models = $this->models($this->agent(voiceConfig: ['llm_config_id' => $config->getId()]));

        $this->assertSame('openai/gpt-oss-120b', $models['llm']['model']);
        $this->assertNull($models['backup_llm']);
    }

    /**
     * @return array<string, mixed>
     */
    private function models(Agent $agent): array
    {
        return new VoiceAgentSpecService($agent)->compile()['models'];
    }

    private function agent(?array $voiceConfig = null): Agent
    {
        return Agent::factory()
            ->withAppId($this->testApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['voice_config' => $voiceConfig]);
    }

    private function llmConfig(
        int $companyId,
        string $model,
        AgentLlmProviderEnum $provider = AgentLlmProviderEnum::OPENAI_LIKE,
        ?string $baseUri = null,
        bool $active = true,
    ): AgentLlmConfig {
        return AgentLlmConfig::factory()->create([
            'apps_id' => $this->testApp->getId(),
            'companies_id' => $companyId,
            'provider' => $provider->value,
            'base_uri' => $baseUri,
            'model' => $model,
            'api_key' => 'secret-key',
            'is_active' => $active,
        ]);
    }
}
