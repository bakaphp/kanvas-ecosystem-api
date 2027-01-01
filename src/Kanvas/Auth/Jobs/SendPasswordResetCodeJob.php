<?php

declare(strict_types=1);

namespace Kanvas\Auth\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Services\PasswordResetCode;
use Throwable;

/**
 * The account is looked up here and not in the request, so the request takes as long for an unknown one.
 */
final class SendPasswordResetCodeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    // A retry could text a second code.
    public int $tries = 1;

    public function __construct(
        public readonly Apps $app,
        public readonly string $identifier,
        public readonly string $optionId
    ) {
        $this->onQueue('notifications');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        try {
            app(PasswordResetCode::class, ['app' => $this->app])->send($this->identifier, $this->optionId);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
