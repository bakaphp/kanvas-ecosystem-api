<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Internal\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Connectors\Internal\Jobs\OAuthCallbackJob;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Workflow\Actions\CreateReceiverWebhookAction;
use Kanvas\Workflow\DataTransferObject\ReceiverWebhook as ReceiverWebhookData;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\WorkflowAction;

/**
 * The receiver an OAuth consent starts from, found or created. A receiver already carrying the
 * provider and the connection's identity is reused, so a connect URL already handed out keeps working.
 */
final class EnsureOAuthReceiverAction
{
    /**
     * @param array<string, int|string|null> $identity configuration keys that tell this connection apart
     *                                                  from the provider's others in the company; null means
     *                                                  the key is absent
     * @param array<string, mixed> $refresh written on every call; null removes the key
     */
    public function __construct(
        private readonly AppInterface $app,
        private readonly CompanyInterface $company,
        private readonly UserInterface $user,
        private readonly string $provider,
        private readonly string $name,
        private readonly string $description,
        private readonly array $identity = [],
        private readonly array $refresh = [],
    ) {
    }

    public function execute(): ReceiverWebhook
    {
        $action = OAuthCallbackJob::workflowAction();

        $existing = $this->existing($action);

        if ($existing !== null) {
            $existing->configuration = $this->refreshed(
                is_array($existing->configuration) ? $existing->configuration : []
            );
            $existing->saveOrFail();

            return $existing;
        }

        return new CreateReceiverWebhookAction(
            new ReceiverWebhookData(
                app: $this->app,
                company: $this->company,
                user: $this->user,
                action: $action,
                name: $this->name,
                description: $this->description,
                configuration: $this->refreshed([
                    'oauth_provider' => $this->provider,
                    ...array_filter($this->identity, fn (int|string|null $value): bool => $value !== null),
                ]),
                run_async: false,
            )
        )->execute();
    }

    /**
     * Where the browser goes back to after consent: the frontend's screen, which must be http(s).
     */
    public static function returnUrl(mixed $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        $scheme = is_string($url) ? parse_url($url, PHP_URL_SCHEME) : null;

        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array($scheme, ['http', 'https'], true)) {
            throw new ValidationException('redirect_url must be an http or https URL.');
        }

        return $url;
    }

    /**
     * @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    private function refreshed(array $configuration): array
    {
        foreach ($this->refresh as $key => $value) {
            if ($value === null) {
                unset($configuration[$key]);

                continue;
            }

            $configuration[$key] = $value;
        }

        return $configuration;
    }

    /**
     * Matched in PHP rather than by JSON path in SQL, so a receiver whose configuration is not valid
     * JSON cannot fail the lookup for every other receiver in the company.
     */
    private function existing(WorkflowAction $action): ?ReceiverWebhook
    {
        return ReceiverWebhook::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->where('action_id', $action->getId())
            ->where('is_deleted', 0)
            ->get()
            ->first(fn (ReceiverWebhook $receiver): bool => $this->matches(
                is_array($receiver->configuration) ? $receiver->configuration : []
            ));
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function matches(array $configuration): bool
    {
        if (($configuration['oauth_provider'] ?? null) !== $this->provider) {
            return false;
        }

        foreach ($this->identity as $key => $value) {
            $stored = $configuration[$key] ?? null;
            $same = $value === null ? $stored === null : (string) $stored === (string) $value;

            if (! $same) {
                return false;
            }
        }

        return true;
    }
}
