<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Sentry\Handlers;

use Baka\Contracts\BaseIntegration;
use Baka\Support\Str;
use Kanvas\Connectors\Sentry\Enums\ConfigurationEnum;
use Kanvas\Connectors\Sentry\Enums\IssueLevelEnum;
use Kanvas\Connectors\Sentry\SentrySignalAdapter;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Orchestrator\Actions\ResolveOrchestratorReceiverAction;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Override;

/**
 * The admin creates an Internal Integration in Sentry, pastes the orchestrator receiver URL there and the
 * Client Secret here. Registering it through Sentry's API would need an org-admin token we would then
 * hold for nothing else. The URL is kept on the integration row so the admin can read it back.
 */
class SentryHandler extends BaseIntegration
{
    private ?string $webhookUrl = null;

    #[Override]
    public function setup(): bool
    {
        $secret = $this->setting('client_secret');

        if ($secret === null) {
            throw new ValidationException('The Sentry Client Secret is required.');
        }

        $minLevel = $this->minLevel();
        $dailyCap = $this->dailyCap();

        $receiver = new ResolveOrchestratorReceiverAction(
            $this->app,
            $this->company,
            SignalSourceEnum::SENTRY
        )->execute();

        if (! $receiver->is_active) {
            throw new ValidationException('Activate the company orchestrator receiver before connecting Sentry.');
        }

        $this->webhookUrl = $receiver->getUrl();

        $this->company->setEncrypted(ConfigurationEnum::CLIENT_SECRET->value, $secret);
        $this->company->set(ConfigurationEnum::MIN_LEVEL->value, $minLevel->value);
        $this->company->set(ConfigurationEnum::DAILY_SIGNAL_CAP->value, $dailyCap);

        return true;
    }

    #[Override]
    public function persistedConfig(): array
    {
        return $this->webhookUrl !== null ? ['webhook_url' => $this->webhookUrl] : [];
    }

    #[Override]
    protected function companySettingKeys(): array
    {
        return [
            ConfigurationEnum::CLIENT_SECRET->value,
            ConfigurationEnum::MIN_LEVEL->value,
            ConfigurationEnum::DAILY_SIGNAL_CAP->value,
        ];
    }

    private function setting(string $key): ?string
    {
        $value = $this->data[$key] ?? '';
        if (! is_string($value) && ! ($key === 'daily_signal_cap' && is_int($value))) {
            throw new ValidationException("Invalid Sentry setting: {$key}.");
        }

        return Str::trimToNull((string) $value);
    }

    private function minLevel(): IssueLevelEnum
    {
        $value = $this->setting('min_level');

        if ($value === null) {
            return IssueLevelEnum::DEFAULT_MINIMUM;
        }

        return IssueLevelEnum::tryFrom(strtolower($value))
            ?? throw new ValidationException(sprintf(
                'The minimum level must be one of: %s.',
                implode(', ', array_column(IssueLevelEnum::cases(), 'value'))
            ));
    }

    private function dailyCap(): int
    {
        $value = $this->setting('daily_signal_cap');

        if ($value === null) {
            return SentrySignalAdapter::DEFAULT_DAILY_CAP;
        }

        if (! ctype_digit($value)) {
            throw new ValidationException('The daily signal cap must be a whole number, 0 or more.');
        }

        return (int) $value;
    }
}
