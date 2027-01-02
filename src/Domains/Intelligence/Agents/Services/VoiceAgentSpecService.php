<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Baka\Support\Str;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum as TwilioConfigurationEnum;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentLlmConfig;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\NervousSystem\Capability\Models\Tool as CatalogTool;
use Kanvas\NervousSystem\Capability\Services\CapabilityProvider;
use NeuronAI\Tools\Tool as NeuronTool;
use ReflectionClass;
use stdClass;
use Throwable;

/**
 * Compiles an Agent into the "voice agent spec" the external voice runtime
 * (Pipecat / Cloud Run) fetches at the start of each call.
 *
 * This is the read-only config-plane compilation: it assembles the agent's
 * persona prompt (Agent::personaPrompt(), the legacy structured `role` as the
 * fallback), the resolved model name, the per-agent voice_config, and the agent's telephony
 * number (per-agent, falling back to the company). It never returns credentials
 * — Twilio secrets stay out of this payload.
 */
class VoiceAgentSpecService
{
    public function __construct(private readonly Agent $agent)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function compile(): array
    {
        $voice = $this->agent->voice_config ?? [];
        $tts = $voice['tts'] ?? [];
        $stt = $voice['stt'] ?? [];
        $language = Str::trimToNull((string) ($voice['language'] ?? '')) ?? 'en';
        $llm = $this->llm();

        return [
            'agent_id' => $this->agent->uuid,
            // Changes whenever the agent is edited, so the runtime can cache by
            // agent_id:version and pick up updates on the next call.
            'version' => (string) ($this->agent->updated_at?->getTimestamp() ?? $this->agent->id),
            'name' => $this->agent->spokenName(),
            'language' => $language,
            'prompts' => [
                'system_instruction' => $this->systemInstruction(),
                'greeting' => $voice['greeting'] ?? null,
                'voicemail_message' => $voice['voicemail_message'] ?? null,
            ],
            'models' => [
                'stt' => [
                    'provider' => $stt['provider'] ?? 'deepgram',
                    'model' => $stt['model'] ?? null,
                    'language' => $stt['language'] ?? $language,
                ],
                'llm' => $llm,
                'backup_llm' => $this->backupLlm($llm),
                'summary_llm' => $this->companyLlm(ConfigurationEnum::VOICE_SUMMARY_LLM_CONFIG),
                'tts' => [
                    'provider' => $tts['provider'] ?? 'elevenlabs',
                    'voice_id' => self::ownVoiceId($voice) ?? VoiceRuntimeConfig::defaultVoiceId(),
                    'model' => $tts['model'] ?? null,
                    'stability' => $this->floatOrNull($tts['stability'] ?? null),
                    'similarity' => $this->floatOrNull($tts['similarity'] ?? null),
                    'style' => $this->floatOrNull($tts['style'] ?? null),
                    'speed' => $this->floatOrNull($tts['speed'] ?? null),
                    'use_speaker_boost' => $tts['use_speaker_boost'] ?? null,
                ],
            ],
            'telephony' => $this->telephony(),
            'context_schema' => array_values($voice['context_schema'] ?? []),
            'tools' => $this->tools(),
        ];
    }

    /**
     * The voice the agent itself picked (voice_config.tts.voice_id, or the older top-level
     * voice_id), or null when it picked none.
     *
     * @param array<string, mixed> $voice
     */
    public static function ownVoiceId(array $voice): ?string
    {
        return Str::trimToNull((string) ($voice['tts']['voice_id'] ?? $voice['voice_id'] ?? ''));
    }

    /**
     * A handler that can't be built is skipped, never fatal. RunVoiceAgentToolAction builds through
     * here too, so the tools a call can run are the ones this spec advertised.
     */
    public static function buildHandler(string $handlerClass): ?NeuronTool
    {
        try {
            $handler = app($handlerClass);
        } catch (Throwable) {
            return null;
        }

        return $handler instanceof NeuronTool ? $handler : null;
    }

    /**
     * The agent's NEURON tools, for the voice runtime to register as function-calling tools.
     *
     * @return array<int, array<string, mixed>>
     */
    private function tools(): array
    {
        $handlers = [];
        $catalogTools = new CapabilityProvider()
            ->getActiveTools($this->agent, CapabilityFrameworkEnum::NEURON->value);

        foreach ($catalogTools as $catalogTool) {
            $handlerClass = $catalogTool->handlerClass();
            $handler = $handlerClass !== null ? self::buildHandler($handlerClass) : null;
            if ($handler !== null) {
                $handlers[] = $handler;
            }
        }

        $activeNames = array_map(static fn (NeuronTool $handler): string => $handler->getName(), $handlers);
        $inactiveNames = array_values(array_diff(self::catalogToolNames(), $activeNames));

        $tools = [];
        foreach ($handlers as $handler) {
            $properties = [];
            foreach ($handler->getProperties() as $property) {
                $properties[$property->getName()] = $property->getJsonSchema();
            }

            $tools[] = [
                'name' => $handler->getName(),
                'description' => self::withoutMentionsOf((string) $handler->getDescription(), $inactiveNames),
                'parameters' => [
                    'type' => 'object',
                    // stdClass so an empty set serializes as JSON {}, not [].
                    'properties' => $properties === [] ? new stdClass() : $properties,
                    'required' => $handler->getRequiredProperties(),
                ],
                'read_only' => AgentTool::isReadOnly($handler),
            ];
        }

        return $tools;
    }

    /**
     * The description without its sentences that name one of `$toolNames`. Descriptions point at
     * sibling tools ("check get_user_availability first") and the model obeys them: a voice agent
     * without the sibling calls it anyway, and the caller hears that the action failed.
     *
     * @param string[] $toolNames
     */
    public static function withoutMentionsOf(string $description, array $toolNames): string
    {
        if ($toolNames === []) {
            return $description;
        }

        $pattern = '/(?<![A-Za-z0-9_])(?:' . implode('|', array_map(
            static fn (string $name): string => preg_quote($name, '/'),
            $toolNames,
        )) . ')(?![A-Za-z0-9_])/';

        $sentences = preg_split('/(?<=[.!?])\s+/', trim($description)) ?: [];
        $kept = array_filter(
            $sentences,
            static fn (string $sentence): bool => preg_match($pattern, $sentence) !== 1,
        );

        return implode(' ', $kept);
    }

    /**
     * The function name of every active NEURON tool in the catalog, read from the handler class
     * without building it. A handler whose name is set at runtime has none here and is skipped.
     *
     * @return string[]
     */
    private static function catalogToolNames(): array
    {
        $names = [];
        $handlerClasses = CatalogTool::query()
            ->active()
            ->whereNotNull('handler')
            ->distinct()
            ->pluck('handler');

        foreach ($handlerClasses as $handlerClass) {
            $isNeuronTool = is_string($handlerClass)
                && class_exists($handlerClass)
                && is_subclass_of($handlerClass, NeuronTool::class);
            if (! $isNeuronTool) {
                continue;
            }
            $name = new ReflectionClass($handlerClass)->getDefaultProperties()['name'] ?? null;
            if (is_string($name) && $name !== '') {
                $names[$name] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * The agent's persona prompt, then the legacy structured `role` for records that predate it.
     */
    public function systemInstruction(): string
    {
        $persona = $this->agent->personaPrompt();

        if ($persona !== '') {
            return $persona;
        }

        $role = $this->agent->role;
        if (is_array($role) && isset($role['background'])) {
            return trim(implode("\n", array_merge(
                (array) $role['background'],
                (array) ($role['steps'] ?? []),
                (array) ($role['output'] ?? []),
            )));
        }

        return '';
    }

    /**
     * The call's LLM: the agent's voice LLM config when one is set — provider, model and base URL,
     * never its API key (the runtime holds its own provider keys) — otherwise Gemini as before.
     * The chat config (agent_llm_config_id) deliberately doesn't apply to calls.
     *
     * @return array{provider: string, model: string, base_url: string|null}
     */
    private function llm(): array
    {
        return self::runtimeLlm(AgentProviderService::voiceConfig($this->agent))
            ?? ['provider' => 'google', 'model' => $this->resolvedModelName(), 'base_url' => null];
    }

    /**
     * What the runtime needs to run a config: provider, model and base URL, never its key. Null for no
     * config or one without a model.
     *
     * @return array{provider: string, model: string, base_url: string|null}|null
     */
    private static function runtimeLlm(?AgentLlmConfig $config): ?array
    {
        if ($config === null || empty($config->model)) {
            return null;
        }

        return [
            'provider' => (string) $config->provider,
            'model' => (string) $config->model,
            'base_url' => $config->base_uri ?: null,
        ];
    }

    /**
     * The company's backup model for calls (VOICE_BACKUP_LLM_CONFIG), or null when it is the call's own
     * model: switching to the same model is no backup.
     *
     * @param array{provider: string, model: string, base_url: string|null} $llm
     *
     * @return array{provider: string, model: string, base_url: string|null}|null
     */
    private function backupLlm(array $llm): ?array
    {
        $backup = $this->companyLlm(ConfigurationEnum::VOICE_BACKUP_LLM_CONFIG);

        if ($backup !== null && $backup['provider'] === $llm['provider'] && $backup['model'] === $llm['model']) {
            return null;
        }

        return $backup;
    }

    /**
     * One of the admin's LLM configs named by a company setting. Null when unset, or when the config is
     * inactive, deleted, another company's or has no model: a stale setting must not fail the spec
     * fetch of every call.
     *
     * @return array{provider: string, model: string, base_url: string|null}|null
     */
    private function companyLlm(ConfigurationEnum $setting): ?array
    {
        $company = $this->agent->company;
        $configId = (int) ($company?->get($setting->value) ?? 0);

        if ($company === null || $configId <= 0) {
            return null;
        }

        return self::runtimeLlm(AgentProviderService::tenantConfig($this->agent->app, $company, $configId));
    }

    /**
     * Gemini model for agents without a voice LLM config: per-agent override → app default →
     * hardcoded default.
     */
    private function resolvedModelName(): string
    {
        $config = $this->agent->config ?? [];

        if (! empty($config['model'])) {
            return (string) $config['model'];
        }

        $appModel = $this->agent->app->get(ConfigurationEnum::GEMINI_MODEL->value);

        return $appModel !== null && $appModel !== '' ? (string) $appModel : AgentProviderService::LIGHT_GEMINI_MODEL;
    }

    /**
     * The outbound caller-id number for this agent. Preference order:
     *   1. the per-agent number set in voice_config.phone_number (admin UI)
     *   2. the owning company's Twilio from-number setting
     *   3. the company's `phone` column
     * Credentials (account sid / auth token) are deliberately NOT included here.
     *
     * @return array<string, mixed>
     */
    private function telephony(): array
    {
        // A number configured on the agent itself wins over the company default,
        // so each agent can have its own caller id. Blank/unset falls through.
        $voice = $this->agent->voice_config ?? [];
        $agentNumber = $voice['phone_number'] ?? null;

        // Null for an agent with no company, so a telephony gap never fails the whole spec fetch.
        $company = $this->agent->company;

        $fromNumber = ($agentNumber !== null && $agentNumber !== '')
            ? $agentNumber
            : ($company?->get(TwilioConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value)
                ?? $company?->phone);

        return [
            'from_number' => $fromNumber,
        ];
    }

    private function floatOrNull(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
