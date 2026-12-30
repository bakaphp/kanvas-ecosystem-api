<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Repositories;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Intelligence\Agents\Enums\AgentPhoneChannelEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Enums\ConfigurationEnum;

class AgentsRepository
{
    /**
     * The agents whose conversations are a customer's own. Deleted agents and deleted types included:
     * what they said in the past did not change audience.
     *
     * @param list<int>|null $among only these agents, when the caller already holds its candidates
     * @return list<int>
     */
    public static function getCustomerFacingIds(
        AppInterface $app,
        ?CompanyInterface $company = null,
        ?array $among = null
    ): array {
        if ($among === []) {
            return [];
        }

        // Ids, not models: an id names one tenant and is never widened by a bound app key.
        return Agent::withTrashed()
            ->select(['id', 'agent_type_id'])
            ->fromApp($app->getId())
            ->when($company !== null, fn (Builder $query): Builder => $query->fromCompany($company->getId()))
            ->when($among !== null, fn (Builder $query): Builder => $query->whereIn('id', $among))
            ->with(['type' => fn ($type) => $type->withTrashed()->select(['id', 'handler'])])
            ->get()
            ->filter(fn (Agent $agent): bool => $agent->conversesWithCustomer())
            ->values()
            ->modelKeys();
    }

    /**
     * The agents behind entries of a contact's history, keyed by id, with only what names them. Deleted
     * ones included: they still said it.
     *
     * @param array<int, mixed> $ids
     * @return Collection<int, Agent>
     */
    public static function getSpeakers(AppInterface $app, CompanyInterface $company, array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map(intval(...), $ids))));

        if ($ids === []) {
            return new Collection();
        }

        return Agent::withTrashed()
            ->select(['id', 'name', 'public_name'])
            ->fromApp($app->getId())
            ->whereIn('companies_id', [$company->getId(), 0])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    /**
     * Resolve a single agent by uuid for the voice runtime's spec fetch
     * (server-to-server via app key).
     *
     * By default this is app-scoped: an app's credentials can only resolve its
     * own agents. The voice runtime, however, is a single trusted service that
     * may serve agents living in DIFFERENT apps. Cross-app resolution is gated by
     * isCrossApp() — the calling app's own VOICE_RUNTIME_CROSS_APP setting, or,
     * when unset, the global default (config kanvas.voice_runtime.cross_app). It
     * stays strictly app-scoped unless that resolves true.
     *
     * Throws ModelNotFoundException when the uuid does not resolve under the
     * effective scope.
     */
    public static function getByUuidForVoiceRuntime(string $uuid, AppInterface $app): Agent
    {
        $crossApp = self::isCrossApp($app);

        $query = Agent::where('uuid', $uuid);

        if (! $crossApp) {
            $query->where('apps_id', $app->getId());
        }

        return $query->firstOrFail();
    }

    /**
     * Resolve the agent that owns a given inbound phone number (the per-agent
     * voice_config.phone_number set in the admin UI), for the voice runtime's
     * inbound routing. Returns null when no agent claims the number so the
     * caller can fall back to a default agent instead of dropping the call.
     *
     * Same cross-app trust model as getByUuidForVoiceRuntime — app-scoped unless
     * isCrossApp() resolves true (per-app setting, else the global default).
     */
    public static function getByPhoneForVoiceRuntime(string $phoneNumber, AppInterface $app): ?Agent
    {
        $normalized = self::normalizePhoneNumber($phoneNumber);
        if ($normalized === '') {
            return null;
        }

        $crossApp = self::isCrossApp($app);

        // Narrow to voice-configured agents in SQL (a small set — only agents
        // with a voice_config), then match in PHP with the SAME
        // normalizePhoneNumber on both sides. One canonical, unit-testable
        // normalizer, no raw/DB-specific SQL, and no risk of a SQL form drifting
        // from the PHP one. Fine at per-agent counts; if the voice-agent set ever
        // grows large, normalize on write and index the number instead.
        $query = Agent::query()
            ->notDeleted()
            ->whereNotNull('voice_config')
            ->orderBy('id');

        if (! $crossApp) {
            $query->where('apps_id', $app->getId());
        }

        return $query->get()->first(function (Agent $agent) use ($normalized): bool {
            $stored = $agent->voice_config['phone_number'] ?? null;

            return $stored !== null
                && self::normalizePhoneNumber((string) $stored) === $normalized;
        });
    }

    /**
     * The agent holding a number on any app, voice or SMS. A Twilio number belongs to one account, so
     * a match anywhere means it is taken. Null $channel checks both.
     */
    public static function getAgentHoldingPhoneNumber(
        string $number,
        ?AgentPhoneChannelEnum $channel = null,
        ?int $exceptAgentId = null
    ): ?Agent {
        $normalized = self::normalizePhoneNumber($number);
        if ($normalized === '') {
            return null;
        }

        $channels = $channel !== null ? [$channel] : AgentPhoneChannelEnum::cases();

        return Agent::query()
            ->notDeleted()
            ->where(function ($query) use ($channels): void {
                foreach ($channels as $candidate) {
                    $query->orWhereNotNull($candidate->configColumn());
                }
            })
            ->when($exceptAgentId !== null, fn ($query) => $query->where('id', '!=', $exceptAgentId))
            ->get(['id', 'voice_config', 'sms_config'])
            ->first(function (Agent $agent) use ($channels, $normalized): bool {
                foreach ($channels as $candidate) {
                    if (self::normalizePhoneNumber((string) $agent->phoneNumber($candidate)) === $normalized) {
                        return true;
                    }
                }

                return false;
            });
    }

    /**
     * Canonicalize a phone number for matching: digits only. Drops '+', spaces,
     * dashes, dots, parentheses, etc. so any human-entered format lines up with
     * Twilio's E.164 (e.g. "+1 (555) 123-4567" and "+15551234567" both become
     * "15551234567").
     */
    public static function normalizePhoneNumber(string $number): string
    {
        return preg_replace('/\D+/', '', $number) ?? '';
    }

    /**
     * Whether the calling app may resolve voice agents ACROSS apps.
     *
     * Per-app setting (VOICE_RUNTIME_CROSS_APP) wins; when it's unset we fall
     * back to a global default (config kanvas.voice_runtime.cross_app / env
     * VOICE_RUNTIME_CROSS_APP). This lets the single shared runtime be flagged
     * cross-app for EVERY app via one env var instead of per-app, while an app
     * can still explicitly opt out by setting its own value to false.
     *
     * SECURITY: enabling this globally turns every valid app-key into a
     * cross-tenant reader for voice-agent resolution. Intended for the shared
     * single-runtime deployment; leave the global default off for multi-key
     * deployments where app-keys must stay tenant-scoped.
     */
    private static function isCrossApp(AppInterface $app): bool
    {
        $value = $app->get(ConfigurationEnum::VOICE_RUNTIME_CROSS_APP->value);
        if ($value === null || $value === '') {
            $value = config('kanvas.voice_runtime.cross_app', false);
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Canonicalize a phone number for STORAGE: strip spaces, dashes, parens,
     * etc. but PRESERVE a leading + so it stays a valid E.164 Twilio caller id.
     * Unlike normalizePhoneNumber (digits only, for lenient matching), this keeps
     * the +. e.g. "+1 (555) 123-4567" -> "+15551234567", "5551234567" -> "5551234567".
     */
    public static function cleanPhoneNumber(string $number): string
    {
        $number = trim($number);
        $digits = preg_replace('/\D+/', '', $number) ?? '';

        if ($digits === '') {
            return '';
        }

        return str_starts_with($number, '+') ? '+' . $digits : $digits;
    }
}
