<?php

declare(strict_types=1);

namespace App\GraphQL\Intelligence\Mutations;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Kanvas\ActionEngine\Tasks\Models\TaskList;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Connections\Actions\RefreshAgentConnectionsAction;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Actions\CreateAgentAction;
use Kanvas\Intelligence\Agents\Actions\Phone\ConfigureAgentInboundWebhookAction;
use Kanvas\Intelligence\Agents\Actions\Phone\ReleaseInboundWebhookForNumberAction;
use Kanvas\Intelligence\Agents\Actions\Phone\ReportAgentTextConnectionAction;
use Kanvas\Intelligence\Agents\Actions\Phone\SetAgentPhoneNumberAction;
use Kanvas\Intelligence\Agents\Actions\RebuildAgentToolInstructionsAction;
use Kanvas\Intelligence\Agents\Actions\UpdateAgentAction;
use Kanvas\Intelligence\Agents\DataTransferObject\Agent as AgentDTO;
use Kanvas\Intelligence\Agents\Enums\AgentPhoneChannelEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentLlmConfig;
use Kanvas\Intelligence\Agents\Models\AgentModel;
use Kanvas\Intelligence\Agents\Models\AgentSwarm;
use Kanvas\Intelligence\Agents\Models\AgentType as AgentTypeModel;
use Kanvas\Intelligence\Agents\Repositories\AgentsRepository;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\Users\Repositories\UsersRepository;

class AgentManagementMutation
{
    public function create(mixed $root, array $req): Agent
    {
        $input = $req['input'] ?? [];
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $agentType = AgentTypeModel::getById($input['agent_type_id'], app: $app);
        $agentModel = isset($input['agent_model_id']) ? AgentModel::getById($input['agent_model_id'], app: $app) : null;
        $task = isset($input['company_task_list_id']) ? TaskList::getById($input['company_task_list_id'], app: $app) : null;
        $parentAgent = isset($input['parent_agent_id'])
            ? Agent::getByIdFromCompanyApp((int) $input['parent_agent_id'], $company, $app)
            : null;
        $llmConfig = $this->resolveLlmConfig($input['agent_llm_config_id'] ?? null, $company, $app);
        $tools = isset($input['tool_ids']) ? $this->resolveTools($input['tool_ids'], $company, $app) : null;

        $input = $this->mapRoleToFields($input);

        $voiceConfig = $this->keepAdminOnlyVoiceFlags(
            $this->normalizeConfigPhone($input['voice_config'] ?? null),
            null
        );
        $smsConfig = $this->normalizeConfigPhone($input['sms_config'] ?? null);
        $whatsappConfig = $this->normalizeConfigPhone($input['whatsapp_config'] ?? null);
        $reachOutConfig = $this->normalizeReachOutConfig($input['reach_out_config'] ?? null);
        $this->assertPhoneNumbersAvailable($voiceConfig, $smsConfig);
        $this->resolveLlmConfig($voiceConfig['llm_config_id'] ?? null, $company, $app);

        $personaUser = isset($input['user_id'])
            ? UsersRepository::getUserOfAppById((int) $input['user_id'], $app)
            : auth()->user();

        $agentDTO = new AgentDTO(
            app: $app,
            company: $company,
            user: $personaUser,
            agentModel: $agentModel,
            agentType: $agentType,
            name: $input['name'],
            role: $input['role'],
            is_active: $input['is_active'],
            description: $input['description'] ?? null,
            config: $this->withSharedThreads(
                config: $input['config'],
                input: $input,
                agent: null,
                company: $company,
                app: $app,
            ),
            task: $task,
            communicationChannel: $input['communication_channels'] ?? [],
            soul: $input['soul'] ?? null,
            instructions: $input['instructions'] ?? null,
            outputFormat: $input['output_format'] ?? null,
            identity: $input['identity'] ?? null,
            userContext: $input['user_context'] ?? null,
            toolsConfig: $input['tools_config'] ?? null,
            voiceConfig: $voiceConfig,
            smsConfig: $smsConfig,
            whatsappConfig: $whatsappConfig,
            reachOutConfig: $reachOutConfig,
            tools: $tools,
            parentAgent: $parentAgent,
            createdBy: auth()->user(),
            isSubAgent: (bool) ($input['is_sub_agent'] ?? false),
            agentLlmConfig: $llmConfig,
            publicName: self::publicName($input['public_name'] ?? null),
        );

        $agent = new CreateAgentAction($agentDTO)->execute();

        if (! empty($input['swarm_ids'])) {
            $this->syncSwarms($agent, $input['swarm_ids'], $company, $app);
        }

        if ($tools !== null) {
            $this->syncTools($agent, $tools);
        }

        new RebuildAgentToolInstructionsAction($agent, $app)->execute();

        // Best-effort: point the agent's Twilio voice number at the inbound webhook.
        // Never throws — inbound wiring must not block creating the agent.
        new ConfigureAgentInboundWebhookAction($agent)->execute();
        // Whichever number or mailbox the agent now owns, the company's connections follow it,
        // and the text number's status is read from the connection it became.
        new RefreshAgentConnectionsAction($agent)->execute();
        new ReportAgentTextConnectionAction($agent)->execute();

        return $agent;
    }

    /**
     * @return array{phone_number: string|null, status: string, message: string, url: string|null, warnings: list<string>}
     */
    public function setPhoneNumber(mixed $root, array $req): array
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $agent = Agent::getByIdFromCompanyApp((int) $req['id'], $company, $app);

        return new SetAgentPhoneNumberAction(
            agent: $agent,
            channel: AgentPhoneChannelEnum::from($req['channel']),
            number: $req['phone_number'] ?? null,
            overwrite: (bool) ($req['overwrite'] ?? false),
            clearPreviousWebhook: (bool) ($req['clear_previous_webhook'] ?? false),
        )->execute();
    }

    public function update(mixed $root, array $req): Agent
    {
        $input = $req['input'] ?? [];
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $agent = Agent::getByIdFromCompanyApp((int) $req['id'], $company, $app);
        // Capture the agent's number BEFORE the update overwrites voice_config, so
        // we can release the OLD number's inbound webhook if it changes below.
        $previousNumber = (string) $agent->phoneNumber(AgentPhoneChannelEnum::VOICE);
        $agentType = AgentTypeModel::getById($input['agent_type_id'], app: $app);
        $agentModel = isset($input['agent_model_id']) ? AgentModel::getById($input['agent_model_id'], app: $app) : null;
        $task = isset($input['company_task_list_id']) ? TaskList::getById($input['company_task_list_id'], app: $app) : null;
        $parentAgent = isset($input['parent_agent_id'])
            ? Agent::getByIdFromCompanyApp((int) $input['parent_agent_id'], $company, $app)
            : null;
        $llmConfig = $this->resolveLlmConfig($input['agent_llm_config_id'] ?? null, $company, $app);
        $tools = isset($input['tool_ids']) ? $this->resolveTools($input['tool_ids'], $company, $app) : null;

        $input = $this->mapRoleToFields($input);

        $voiceConfig = $this->keepAdminOnlyVoiceFlags(
            $this->normalizeConfigPhone($input['voice_config'] ?? null),
            $agent
        );
        $smsConfig = array_key_exists('sms_config', $input)
            ? $this->normalizeConfigPhone($input['sms_config'])
            : $agent->sms_config;
        $whatsappConfig = array_key_exists('whatsapp_config', $input)
            ? $this->normalizeConfigPhone($input['whatsapp_config'])
            : $agent->whatsapp_config;
        // An edit that does not mention the reach-out must never switch it off.
        $reachOutConfig = array_key_exists('reach_out_config', $input)
            ? $this->normalizeReachOutConfig($input['reach_out_config'])
            : $agent->reach_out_config;
        $this->assertPhoneNumbersAvailable($voiceConfig, $smsConfig, $agent);
        $this->resolveLlmConfig($voiceConfig['llm_config_id'] ?? null, $company, $app);

        $personaUser = isset($input['user_id'])
            ? UsersRepository::getUserOfAppById((int) $input['user_id'], $app)
            : ($agent->user ?? auth()->user());

        $agentDTO = new AgentDTO(
            app: $app,
            company: $company,
            user: $personaUser,
            agentType: $agentType,
            agentModel: $agentModel,
            name: $input['name'],
            role: $input['role'],
            is_active: $input['is_active'],
            description: $input['description'] ?? null,
            config: $this->withSharedThreads(
                config: $input['config'],
                input: $input,
                agent: $agent,
                company: $company,
                app: $app,
            ),
            task: $task,
            communicationChannel: $input['communication_channels'] ?? [],
            soul: $input['soul'] ?? null,
            instructions: array_key_exists('instructions', $input) ? $input['instructions'] : $agent->instructions,
            outputFormat: $input['output_format'] ?? null,
            identity: $input['identity'] ?? null,
            userContext: $input['user_context'] ?? null,
            toolsConfig: $input['tools_config'] ?? null,
            voiceConfig: $voiceConfig,
            smsConfig: $smsConfig,
            whatsappConfig: $whatsappConfig,
            reachOutConfig: $reachOutConfig,
            parentAgent: $parentAgent,
            isSubAgent: (bool) ($input['is_sub_agent'] ?? false),
            agentLlmConfig: $llmConfig,
            // An admin that doesn't send the field keeps the stored name.
            publicName: array_key_exists('public_name', $input)
                ? self::publicName($input['public_name'])
                : $agent->public_name,
        );

        $agent = new UpdateAgentAction($agentDTO, $agent)->execute();

        if (isset($input['swarm_ids'])) {
            $this->syncSwarms($agent, $input['swarm_ids'], $company, $app);
        }

        if ($tools !== null) {
            $this->syncTools($agent, $tools);
        }

        new RebuildAgentToolInstructionsAction($agent, $app)->execute();

        // Best-effort: (re)point the agent's Twilio voice number at the inbound webhook
        // when its number changes. Never throws — must not block the update.
        new ConfigureAgentInboundWebhookAction($agent)->execute();
        // Whichever number or mailbox the agent now owns, the company's connections follow it,
        // and the text number's status is read from the connection it became.
        new RefreshAgentConnectionsAction($agent)->execute();
        new ReportAgentTextConnectionAction($agent)->execute();

        // If the number actually changed (or was cleared), release the OLD number's
        // webhook — but only when no agent anywhere still owns it (account-wide, in
        // the action). Compare on digits so a mere format change isn't treated as a
        // move (which would wrongly clear the number this agent still uses).
        $newNumber = (string) $agent->phoneNumber(AgentPhoneChannelEnum::VOICE);
        if (
            $previousNumber !== ''
            && AgentsRepository::normalizePhoneNumber($previousNumber)
                !== AgentsRepository::normalizePhoneNumber($newNumber)
        ) {
            new ReleaseInboundWebhookForNumberAction(
                number: $previousNumber,
                company: $company,
                exceptAgentId: $agent->getId(),
            )->execute();
        }

        return $agent->refresh();
    }

    public function delete(mixed $root, array $req): bool
    {
        $agent = Agent::getByIdFromCompanyApp(
            id: $req['id'],
            app: app(Apps::class),
            company: auth()->user()->getCurrentCompany()
        );

        return (bool) $agent->delete();
    }

    /**
     * One of the company's LLM configs, for chat (agent_llm_config_id) or calls
     * (voice_config.llm_config_id); empty — null, '' or 0 — means none. Throws for another
     * company's config.
     */
    private function resolveLlmConfig(mixed $configId, CompanyInterface $company, AppInterface $app): ?AgentLlmConfig
    {
        if (empty($configId)) {
            return null;
        }

        return AgentLlmConfig::getByIdFromCompanyApp((int) $configId, $company, $app);
    }

    /**
     * @return array{new_leads: bool, lead_source_allowlist: list<string>}|null
     */
    private function normalizeReachOutConfig(mixed $config): ?array
    {
        $decoded = Str::jsonToArray($config);
        if ($decoded === null) {
            return null;
        }

        if (! is_array($decoded)) {
            throw new ValidationException('reach_out_config must be an object.');
        }

        return [
            'new_leads' => (bool) ($decoded['new_leads'] ?? false),
            'lead_source_allowlist' => array_values(array_filter(
                (array) ($decoded['lead_source_allowlist'] ?? []),
                is_string(...)
            )),
        ];
    }

    /**
     * Decode JSON strings as the model cast does so they cannot bypass number validation.
     */
    /**
     * The switches in Agent::ADMIN_ONLY_VOICE_FLAGS change only when an admin saves: for anyone else
     * they keep the agent's stored value (absent on a new agent), whatever the input says.
     *
     * @param array<string, mixed>|null $voiceConfig
     * @return array<string, mixed>|null
     */
    private function keepAdminOnlyVoiceFlags(?array $voiceConfig, ?Agent $agent): ?array
    {
        if ($voiceConfig === null || auth()->user()->isAdmin()) {
            return $voiceConfig;
        }

        $stored = is_array($agent?->voice_config) ? $agent->voice_config : [];
        foreach (Agent::ADMIN_ONLY_VOICE_FLAGS as $flag) {
            unset($voiceConfig[$flag]);
            if (array_key_exists($flag, $stored)) {
                $voiceConfig[$flag] = $stored[$flag];
            }
        }

        return $voiceConfig;
    }

    private function normalizeConfigPhone(mixed $config): ?array
    {
        $decoded = Str::jsonToArray($config);
        if ($decoded === null) {
            return null;
        }

        // The input is Mixed and these are JSON columns, so anything else fails as a SQL error.
        if (! is_array($decoded)) {
            throw new ValidationException('voice_config, sms_config and whatsapp_config must be objects.');
        }

        $number = $decoded['phone_number'] ?? null;
        if (is_string($number) || is_int($number)) {
            $decoded['phone_number'] = AgentsRepository::cleanPhoneNumber((string) $number);
        }

        return $decoded;
    }

    private function assertPhoneNumbersAvailable(?array $voiceConfig, ?array $smsConfig, ?Agent $agent = null): void
    {
        foreach ([$voiceConfig, $smsConfig] as $config) {
            $number = trim((string) ($config['phone_number'] ?? ''));
            if ($number !== '') {
                SetAgentPhoneNumberAction::assertNumberAvailable($number, $agent);
            }
        }
    }

    /**
     * When role is provided and soul/instructions are not explicitly set,
     * auto-populate them from role['background'] and role['steps'] for backward compatibility.
     */
    private function mapRoleToFields(array $input): array
    {
        $role = $input['role'] ?? null;

        if (! is_array($role)) {
            return $input;
        }

        if (empty($input['soul']) && ! empty($role['background'])) {
            $background = $role['background'];
            $input['soul'] = is_array($background) ? implode("\n", $background) : (string) $background;
        }

        if (empty($input['instructions']) && ! empty($role['steps'])) {
            $steps = $role['steps'];
            $input['instructions'] = is_array($steps) ? implode("\n", $steps) : (string) $steps;
        }

        return $input;
    }

    /**
     * @param array<int, string> $toolIds
     *
     * @return array<int, Tool>
     */
    private function resolveTools(array $toolIds, CompanyInterface $company, AppInterface $app): array
    {
        $tools = [];
        foreach ($toolIds as $toolId) {
            $tools[] = Tool::query()
                ->where('id', (int) $toolId)
                ->fromAppOrGlobal($app)
                ->availableToCompany($company->getId())
                ->first()
                ?? throw new ValidationException(sprintf('Tool #%d is not available to this company.', (int) $toolId));
        }

        return $tools;
    }

    /**
     * @param array<int, Tool> $tools
     */
    private function syncTools(Agent $agent, array $tools): void
    {
        $agent->selectedTools()->sync(array_map(fn (Tool $tool): int => $tool->getId(), $tools));
    }

    /**
     * @param array<int, string> $swarmIds
     */
    private function syncSwarms(
        Agent $agent,
        array $swarmIds,
        CompanyInterface $company,
        AppInterface $app
    ): void {
        $agent->swarms()->detach();

        foreach ($swarmIds as $swarmId) {
            AgentSwarm::getByIdFromCompanyApp(
                (int) $swarmId,
                $company,
                $app
            );

            $agent->swarms()->attach((int) $swarmId);
        }
    }

    /**
     * The agent's config with Agent::SHARED_THREADS_CONFIG_KEY set from `shared_thread_agent_ids`:
     * other live agents of this company only, never the agent itself, and the key dropped when the
     * list is empty. An update that doesn't send the field keeps the stored list, even when the
     * config it sends was read before the list was set.
     *
     * @param array<string, mixed> $input
     */
    private function withSharedThreads(
        mixed $config,
        array $input,
        ?Agent $agent,
        CompanyInterface $company,
        AppInterface $app,
    ): mixed {
        $decoded = $config === null ? [] : Str::jsonToArray($config);
        if (! is_array($decoded)) {
            return $config;
        }

        if (array_key_exists('shared_thread_agent_ids', $input)) {
            $ids = array_values(array_unique(array_map('intval', $input['shared_thread_agent_ids'] ?? [])));
            $ids = array_values(array_filter($ids, fn (int $id): bool => $id !== $agent?->getId()));
            foreach ($ids as $id) {
                Agent::getByIdFromCompanyApp($id, $company, $app);
            }
        } else {
            $ids = $agent?->sharedThreadAgentIds() ?? [];
        }

        unset($decoded[Agent::SHARED_THREADS_CONFIG_KEY]);
        if ($ids !== []) {
            $decoded[Agent::SHARED_THREADS_CONFIG_KEY] = $ids;
        }

        return $decoded;
    }

    /**
     * The public name as stored: trimmed and capped, null when blank (then the agent goes by its name).
     */
    private static function publicName(mixed $value): ?string
    {
        $name = trim((string) ($value ?? ''));

        return $name === '' ? null : mb_substr($name, 0, 255);
    }
}
