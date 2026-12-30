<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\Services;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\OpenCode\DataTransferObject\CodingModel;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\Enums\CodingAccountEnum;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Connectors\OpenCode\Support\CodingModelLimits;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * Which provider and model an agent codes with: its own, or the app's.
 *
 * One resolver rather than a lookup at each site, because several exist and they must agree. The
 * session row records what was pinned and the poller kills a run whose messages come back from a
 * different model — so a config file that said one thing and a session row that said another would read
 * as the runtime silently substituting a model, and be shot for it.
 *
 * The provider block is all-or-nothing: an agent with its own provider id takes none of the app's
 * transport settings, because an OpenRouter id with OpenAI's base URL is a request to the wrong host.
 */
class CodingModelResolver
{
    /**
     * Chat completions, and anything OpenAI-shaped. `@ai-sdk/openai` is the other option and is
     * required for the codex models, which only exist behind the Responses API.
     */
    public const string DEFAULT_NPM = '@ai-sdk/openai-compatible';

    public const string DEFAULT_ENV_VAR = 'OPENAI_API_KEY';

    /** opencode's own provider: the only one that sends a ChatGPT login to the plan instead of the API. */
    public const string SUBSCRIPTION_PROVIDER = 'openai';

    public const string PAID_BACKUP_PROVIDER = 'api-backup';

    /** Never OPENAI_API_KEY: opencode's own provider would read it as a second way to pay for the same models. */
    public const string PAID_BACKUP_ENV_VAR = 'KANVAS_BACKUP_API_KEY';

    public function __construct(
        private readonly AppInterface $app,
        private readonly ?Agent $agent = null,
    ) {
    }

    public function model(): ?string
    {
        return $this->agentSetting(AgentCustomFieldEnum::MODEL)
            ?? Str::trimToNull((string) $this->app->get(ConfigurationEnum::MODEL->value));
    }

    public function usesSubscription(): bool
    {
        $account = $this->agentSetting(AgentCustomFieldEnum::ACCOUNT);

        if ($account === null) {
            return false;
        }

        if (CodingAccountEnum::tryFrom(mb_strtolower($account)) === null) {
            throw new ValidationException(
                AgentCustomFieldEnum::ACCOUNT->value . ' is "' . $account . '" on agent ' . $this->agent?->name
                . '. Use ' . implode(' or ', array_column(CodingAccountEnum::cases(), 'value'))
                . ', or remove it to code with an API key.'
            );
        }

        return true;
    }

    /**
     * The models a job may be started on by name. The paid backup is left out: it is for when the plan runs
     * out, not a choice.
     *
     * @return list<string>
     */
    public function selectableModels(): array
    {
        $backups = $this->usesSubscription()
            ? explode(',', (string) $this->agentSetting(AgentCustomFieldEnum::BACKUP_MODELS))
            : [];

        return array_values(array_unique(array_filter(
            array_map(Str::trimToNull(...), [$this->model(), ...$backups])
        )));
    }

    public function assertSelectable(string $model): void
    {
        $models = $this->selectableModels();

        if (! in_array($model, $models, true)) {
            throw new ValidationException(
                'This agent cannot code with "' . $model . '". It can use: ' . implode(', ', $models) . '.'
            );
        }
    }

    public function paidBackupModel(): ?string
    {
        return $this->usesSubscription() ? $this->agentSetting(AgentCustomFieldEnum::PAID_BACKUP_MODEL) : null;
    }

    /**
     * What a new job starts on. With every plan model used up and no paid backup it is the main one: the job
     * finds the limit on its first turn and waits for the plan to reset.
     */
    public function startingModel(?string $preferred = null): ?CodingModel
    {
        $available = $this->usesSubscription() ? $this->availableModel($preferred) : null;

        return $available ?? $this->mainModel();
    }

    /**
     * On a subscription: the first model that has not reached its plan limit, else the paid backup, else null.
     */
    public function availableModel(?string $preferred = null): ?CodingModel
    {
        $models = $this->selectableModels();

        if (in_array($preferred, $models, true)) {
            $models = [$preferred, ...$models];
        }

        $available = array_find($models, fn (string $model): bool => $this->limitedUntil($model) === null);

        return $available === null ? $this->keyModel() : new CodingModel(self::SUBSCRIPTION_PROVIDER, $available);
    }

    /**
     * When the first used-up plan model can be used again.
     */
    public function planResetsAt(): ?Carbon
    {
        return collect($this->selectableModels())->map($this->limitedUntil(...))->filter()->min();
    }

    private function limitedUntil(string $model): ?Carbon
    {
        return $this->agent === null ? null : CodingModelLimits::until($this->agent, $model);
    }

    /**
     * Company wins over app, like the key.
     */
    public function fallbackModel(): ?string
    {
        return Str::trimToNull((string) (
            $this->agent?->company?->get(ConfigurationEnum::FALLBACK_MODEL->value)
            ?? $this->app->get(ConfigurationEnum::FALLBACK_MODEL->value)
        ));
    }

    public function hasOwnProvider(): bool
    {
        return $this->agentSetting(AgentCustomFieldEnum::PROVIDER_ID) !== null;
    }

    public function provider(): ?string
    {
        return $this->usesSubscription()
            ? self::SUBSCRIPTION_PROVIDER
            : $this->transport(AgentCustomFieldEnum::PROVIDER_ID, ConfigurationEnum::PROVIDER_ID);
    }

    public function baseUrl(): ?string
    {
        return $this->transport(AgentCustomFieldEnum::PROVIDER_BASE_URL, ConfigurationEnum::PROVIDER_BASE_URL);
    }

    public function npm(): string
    {
        return $this->transport(AgentCustomFieldEnum::PROVIDER_NPM, ConfigurationEnum::PROVIDER_NPM)
            ?? self::DEFAULT_NPM;
    }

    public function envVar(): string
    {
        if ($this->usesSubscription()) {
            return self::PAID_BACKUP_ENV_VAR;
        }

        return $this->transport(AgentCustomFieldEnum::PROVIDER_ENV_VAR, ConfigurationEnum::PROVIDER_ENV_VAR)
            ?? self::DEFAULT_ENV_VAR;
    }

    /**
     * `provider/model`, the form opencode pins a session to.
     */
    public function reference(): ?string
    {
        return $this->mainModel()?->reference();
    }

    /**
     * The model served with an API key, whose provider the session config has to declare. Null for a
     * subscription with no paid backup: opencode's own provider carries the login, and declaring it would not.
     */
    public function keyModel(): ?CodingModel
    {
        if (! $this->usesSubscription()) {
            return $this->mainModel();
        }

        $paid = $this->paidBackupModel();

        return $paid === null ? null : new CodingModel(self::PAID_BACKUP_PROVIDER, $paid);
    }

    private function mainModel(): ?CodingModel
    {
        $provider = $this->provider();
        $model = $this->model();

        return $provider === null || $model === null ? null : new CodingModel($provider, $model);
    }

    /**
     * The provider key this agent's runtime starts with.
     *
     * Per agent before per tenant, for the same reason the git token and the machine are: an agent's
     * reach should be settable on the agent. One can run an expensive model while another runs a cheap
     * one, and a key's spend can be attributed to a single agent instead of pooled across the company.
     *
     * A missing named setting is an error rather than a fall-back to the tenant default. Quietly using
     * a different key than the one named would bill the wrong budget and send the tenant's code to a
     * provider account nobody chose — the same class of problem as a substituted model.
     *
     * Empty for a subscription with no paid backup, so its machine never holds a key that could be billed.
     */
    public function apiKey(): string
    {
        if ($this->usesSubscription() && $this->paidBackupModel() === null) {
            return '';
        }

        $company = $this->agent?->company;
        $own = $this->agentSetting(AgentCustomFieldEnum::PROVIDER_API_KEY);

        if ($own !== null) {
            return $own;
        }

        $named = $this->agentSetting(AgentCustomFieldEnum::PROVIDER_KEY_NAME);

        if ($named !== null) {
            $key = Str::trimToNull((string) ($company?->get($named) ?? $this->app->get($named)));

            if ($key === null) {
                throw new ValidationException(
                    'Agent ' . $this->agent?->name . ' is set to use the provider key "' . $named
                    . '", but no such setting exists on its company or app.'
                );
            }

            return $key;
        }

        // The tenant key was issued by the tenant's provider. Handing it to a different one leaks it to a
        // third party and fails authentication anyway.
        if ($this->hasOwnProvider()) {
            throw new ValidationException(
                'Agent ' . $this->agent?->name . ' has its own provider ('
                . AgentCustomFieldEnum::PROVIDER_ID->value . ') but no key of its own. Set '
                . AgentCustomFieldEnum::PROVIDER_API_KEY->value . ' or '
                . AgentCustomFieldEnum::PROVIDER_KEY_NAME->value . ' on the agent.'
            );
        }

        return Str::trimToNull((string) $company?->get(ConfigurationEnum::PROVIDER_API_KEY->value))
            ?? Str::trimToNull((string) $this->app->get(ConfigurationEnum::PROVIDER_API_KEY->value))
            ?? '';
    }

    /**
     * Identifies the key without storing or logging it — the runtime carries this as a label readable by
     * anyone who can inspect it. The variable name is part of it: an agent moved to a provider that
     * reads its key from a different variable needs a new runtime even when the key itself is unchanged.
     */
    public function keyFingerprint(): string
    {
        return mb_substr(hash('sha256', $this->envVar() . "\0" . $this->apiKey()), 0, 16);
    }

    private function transport(AgentCustomFieldEnum $onAgent, ConfigurationEnum $onApp): ?string
    {
        return $this->hasOwnProvider()
            ? $this->agentSetting($onAgent)
            : Str::trimToNull((string) $this->app->get($onApp->value));
    }

    private function agentSetting(AgentCustomFieldEnum $field): ?string
    {
        return Str::trimToNull((string) $this->agent?->get($field->value));
    }
}
