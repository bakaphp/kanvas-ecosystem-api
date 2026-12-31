<?php

declare(strict_types=1);

namespace Kanvas\Apps\Actions;

use Baka\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Kanvas\Apps\Enums\AppKeyOperationsModeEnum;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\AppKeyOperation;
use Throwable;

class CheckAppKeyOperationAction
{
    private const int SEEN_TTL_SECONDS = 3600;
    private const int MAX_WRITES_PER_HOUR = 1000;

    private readonly string $client;

    public function __construct(
        private readonly AppKey $appKey,
        private readonly string $operation,
        private readonly bool $signedIn,
        private readonly string $ip,
        ?string $userAgent = null,
    ) {
        $this->client = mb_substr(Str::before(trim((string) $userAgent), ' '), 0, 60);
    }

    /**
     * Whether the key may run the operation. While it only records, everything may.
     */
    public function execute(): bool
    {
        if ($this->appKey->hasOpenOperations()) {
            return true;
        }

        rescue(fn () => $this->record());

        return $this->appKey->operations_mode === AppKeyOperationsModeEnum::RECORD
            || $this->appKey->allowsOperation($this->operation, $this->signedIn);
    }

    private function record(): void
    {
        $seen = implode(':', [
            'app-key-operation',
            $this->appKey->client_id,
            $this->operation,
            (int) $this->signedIn,
            sha1($this->client),
        ]);

        if (! Cache::add($seen, true, self::SEEN_TTL_SECONDS)) {
            return;
        }

        // The user agent is the caller's to choose, so without a ceiling it could fill the table.
        try {
            RateLimiter::attempt(
                'app-key-operations:' . $this->appKey->client_id,
                self::MAX_WRITES_PER_HOUR,
                $this->save(...),
                self::SEEN_TTL_SECONDS
            );
        } catch (Throwable $e) {
            Cache::forget($seen);

            throw $e;
        }
    }

    private function save(): void
    {
        $now = now();
        $operation = AppKeyOperation::firstOrCreate(
            [
                'client_id' => $this->appKey->client_id,
                'operation' => $this->operation,
                'signed_in' => $this->signedIn,
                'client' => $this->client,
            ],
            [
                'apps_id' => $this->appKey->apps_id,
                'ip' => $this->ip,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ]
        );

        if (! $operation->wasRecentlyCreated) {
            $operation->update(['ip' => $this->ip, 'last_seen_at' => $now]);
        }
    }
}
