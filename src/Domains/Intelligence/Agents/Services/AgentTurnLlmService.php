<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Baka\Support\Str;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentLlmConfig;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * The model one turn answers on, per person, from the agent's `llm_routing` config:
 *
 *   {"tiers": [
 *     {"user_field": "max_entitlement", "llm_config_id": 21, "media_llm_config_id": 21,
 *      "choices": {"carbon": 21, "astra": 22, "helium": 23, "sol": 24}},
 *     {"user_field": "pro_entitlement", "llm_config_id": 23}
 *   ]}
 *
 * The first tier whose user field the person holds applies; a turn with attachments takes its media
 * config, else the message's `chat_model` picks among its choices, else its own config. No tier
 * applies: the agent's own model. The agent row is never written, so one person's model never reaches
 * another's turn. List each user_field in the app's `blocked_user_custom_fields`: users can write their
 * own custom fields, and an unblocked field is a plan they can grant themselves.
 */
final class AgentTurnLlmService
{
    public const string CONFIG_KEY = 'llm_routing';

    public const string MESSAGE_CHOICE_KEY = 'chat_model';

    /** Above this an expiry is in milliseconds (RevenueCat's `expires_date_ms`), below it in seconds. */
    private const int MILLISECOND_TIMESTAMP_FLOOR = 100_000_000_000;

    public static function forTurn(Agent $agent, Users $user, ?Message $message, bool $hasMedia): ?AgentLlmConfig
    {
        $tiers = $agent->config[self::CONFIG_KEY]['tiers'] ?? null;

        if (! is_array($tiers)) {
            return null;
        }

        foreach ($tiers as $tier) {
            if (is_array($tier) && self::holds($user, $tier['user_field'] ?? null)) {
                return self::configFor($agent, $tier, $hasMedia ? null : self::choice($message), $hasMedia);
            }
        }

        return null;
    }

    private static function choice(?Message $message): ?string
    {
        $choice = $message?->getMessage()[self::MESSAGE_CHOICE_KEY] ?? null;

        return is_string($choice) ? Str::trimToNull($choice) : null;
    }

    /** A plain flag, or an entitlement shaped like `{active, expires_at}`. */
    private static function holds(Users $user, mixed $field): bool
    {
        if (! is_string($field) || Str::trimToNull($field) === null) {
            return false;
        }

        $value = $user->get($field);

        if (! is_array($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOL);
        }

        if (! filter_var($value['active'] ?? false, FILTER_VALIDATE_BOOL)) {
            return false;
        }

        return self::notExpired($value['expires_at'] ?? null);
    }

    private static function notExpired(mixed $expiresAt): bool
    {
        if ($expiresAt === null || $expiresAt === '') {
            return true;
        }

        try {
            if (is_numeric($expiresAt)) {
                $timestamp = (int) $expiresAt;

                return ($timestamp >= self::MILLISECOND_TIMESTAMP_FLOOR
                    ? Carbon::createFromTimestampMs($timestamp)
                    : Carbon::createFromTimestamp($timestamp))->isFuture();
            }

            return Carbon::parse((string) $expiresAt)->isFuture();
        } catch (Throwable) {
            return false;
        }
    }

    private static function configFor(Agent $agent, array $tier, ?string $choice, bool $hasMedia): ?AgentLlmConfig
    {
        $choices = is_array($tier['choices'] ?? null) ? $tier['choices'] : [];

        $candidates = [
            $hasMedia ? ($tier['media_llm_config_id'] ?? null) : null,
            $choice !== null ? ($choices[$choice] ?? null) : null,
            $tier['llm_config_id'] ?? null,
        ];

        foreach ($candidates as $configId) {
            $config = is_numeric($configId) ? AgentProviderService::chatConfig($agent, (int) $configId) : null;

            if ($config !== null) {
                return $config;
            }
        }

        Log::warning('LLM routing tier names no active LLM config; the agent answers on its own', [
            'agent_id' => $agent->getId(),
            'user_field' => $tier['user_field'] ?? null,
            'choice' => $choice,
        ]);

        return null;
    }
}
