<?php

declare(strict_types=1);

namespace Kanvas\Apps\Actions;

use Baka\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Kanvas\Apps\Enums\AppKeyOperationResultEnum;
use Kanvas\Apps\Enums\AppKeyOperationsModeEnum;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\AppKeyOperation;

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

    public function execute(): AppKeyOperationResultEnum
    {
        if ($this->appKey->hasOpenOperations()) {
            return AppKeyOperationResultEnum::ALLOWED;
        }

        $result = $this->result();
        rescue(fn () => $this->record($result));

        return $result;
    }

    /**
     * While the key only records, everything may run.
     */
    private function result(): AppKeyOperationResultEnum
    {
        return match (true) {
            $this->appKey->operations_mode === AppKeyOperationsModeEnum::RECORD,
            $this->appKey->allowsOperation($this->operation, $this->signedIn) => AppKeyOperationResultEnum::ALLOWED,
            $this->signedIn => AppKeyOperationResultEnum::WITHOUT_KEY,
            default => AppKeyOperationResultEnum::REFUSED,
        };
    }

    private function record(AppKeyOperationResultEnum $result): void
    {
        $seen = implode(':', [
            'app-key-operation',
            $this->appKey->client_id,
            $this->operation,
            (int) $this->signedIn,
            sha1($this->client),
        ]);

        // A new result is written at once: it is how a change to the list shows.
        if (Cache::get($seen) === $result->value) {
            return;
        }

        Cache::put($seen, $result->value, self::SEEN_TTL_SECONDS);

        $saved = false;

        // The user agent is the caller's to choose, so without a ceiling it could fill the table.
        try {
            $saved = RateLimiter::attempt(
                'app-key-operations:' . $this->appKey->client_id,
                self::MAX_WRITES_PER_HOUR,
                fn () => $this->save($result),
                self::SEEN_TTL_SECONDS
            );
        } finally {
            if (! $saved) {
                Cache::forget($seen);
            }
        }
    }

    private function save(AppKeyOperationResultEnum $result): void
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
                'result' => $result,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ]
        );

        if (! $operation->wasRecentlyCreated) {
            $operation->update(['ip' => $this->ip, 'result' => $result, 'last_seen_at' => $now]);
        }
    }
}
