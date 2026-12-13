<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redis;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\NervousSystem\Ledger\Jobs\AppendToLedgerJob;
use Throwable;

/**
 * DO NOT convert this back to an Observer registered from the trait's
 * boot method — that path triggers re-entrant Model boot (static::observe
 * → new static → bootIfNotBooted). Static event closures + this stateless
 * service is the working escape.
 */
class LedgerEventDispatcher
{
    public static function recordCreated(Model $model): void
    {
        self::dispatchIfEnabled($model, 'created', payload: [
            'attributes' => $model->getAttributes(),
        ]);
    }

    public static function recordUpdated(Model $model): void
    {
        $changes = $model->getChanges();

        if (empty($changes)) {
            return;
        }

        $diff = [];
        foreach ($changes as $field => $newValue) {
            $diff[$field] = [$model->getOriginal($field), $newValue];
        }

        self::dispatchIfEnabled($model, 'updated', payload: [
            'diff' => $diff,
        ]);
    }

    public static function recordDeleted(Model $model): void
    {
        self::dispatchIfEnabled($model, 'deleted', payload: [
            'attributes' => $model->getAttributes(),
        ]);
    }

    /**
     * Blanks the given fields in a lifecycle payload: its `attributes` (created, deleted) and its
     * `diff` (updated, both sides).
     *
     * @param array<string, mixed> $payload
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    public static function redact(array $payload, array $fields): array
    {
        foreach ($fields as $field) {
            if (is_array($payload['attributes'] ?? null) && array_key_exists($field, $payload['attributes'])) {
                $payload['attributes'][$field] = '[redacted]';
            }
            if (is_array($payload['diff'] ?? null) && array_key_exists($field, $payload['diff'])) {
                $payload['diff'][$field] = ['[redacted]', '[redacted]'];
            }
        }

        return $payload;
    }

    private static function dispatchIfEnabled(Model $model, string $eventType, array $payload): void
    {
        if (! method_exists($model, 'nervousSystemEventTypes')) {
            return;
        }

        if (! in_array($eventType, $model->nervousSystemEventTypes(), true)) {
            return;
        }

        $owner = $model->nervousSystemTenantOwner();

        if ((int) ($owner?->apps_id ?? 0) === 0) {
            return;
        }

        $app = $owner->app ?? null;
        $company = $owner->company ?? null;

        if ($app === null || $company === null) {
            return;
        }

        if (method_exists($model, 'nervousSystemHiddenFields')) {
            $payload = self::redact($payload, $model->nervousSystemHiddenFields());
        }

        if (self::shouldSkipForSampling($model)) {
            return;
        }

        if (self::shouldSkipForDedupe($model, $eventType, $payload)) {
            return;
        }

        AppendToLedgerJob::dispatch(
            app: $app,
            company: $company,
            sourceDomain: $model->nervousSystemSourceDomain(),
            eventType: $eventType,
            status: EventStatusEnum::INFO,
            sourceEntityType: $model::class,
            sourceEntityId: (int) $model->getKey(),
            actorType: self::actorType(),
            actorId: self::actorId(),
            payload: $payload,
            payloadSchemaVersion: 1,
            result: null,
            error: null,
            durationMs: null,
            correlationId: self::correlationId(),
            causationId: self::causationId(),
            occurredAt: Carbon::now()->toIso8601String(),
        );
    }

    private static function actorType(): string
    {
        return Auth::user() !== null ? 'User' : 'System';
    }

    private static function actorId(): ?int
    {
        $user = Auth::user();

        return $user !== null ? (int) $user->getAuthIdentifier() : null;
    }

    private static function correlationId(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        $header = request()->header('X-Correlation-ID');

        return is_string($header) ? $header : null;
    }

    private static function causationId(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        $header = request()->header('X-Causation-ID');

        return is_string($header) ? $header : null;
    }

    private static function shouldSkipForSampling(Model $model): bool
    {
        if (! method_exists($model, 'nervousSystemSamplingRate')) {
            return false;
        }

        $rate = $model->nervousSystemSamplingRate();

        if ($rate >= 1.0) {
            return false;
        }

        if ($rate <= 0.0) {
            return true;
        }

        return mt_rand() / mt_getrandmax() > $rate;
    }

    /**
     * Redis-backed dedupe — when a model declares a dedupe window, identical
     * event fingerprints (model class + id + event_type + payload hash) within
     * the window are skipped. The first event wins; subsequent ones increment a
     * Redis counter and are dropped silently. When the window TTL expires, a
     * scheduled summary job (PR 1b cron) emits a single `*.deduped` event with
     * the suppressed count. Failures fall through to "do not skip" — losing
     * dedupe is preferable to losing the event.
     */
    private static function shouldSkipForDedupe(Model $model, string $eventType, array $payload): bool
    {
        if (! method_exists($model, 'nervousSystemDedupeWindowSeconds')) {
            return false;
        }

        $windowSeconds = $model->nervousSystemDedupeWindowSeconds();

        if ($windowSeconds <= 0) {
            return false;
        }

        $fingerprint = sprintf(
            'ns:dedupe:%s:%s:%s:%s',
            $model::class,
            (int) $model->getKey(),
            $eventType,
            md5(serialize($payload)),
        );

        try {
            $first = Redis::set($fingerprint, '1', 'EX', $windowSeconds, 'NX');

            if ($first) {
                return false;
            }

            Redis::incr($fingerprint . ':count');

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
