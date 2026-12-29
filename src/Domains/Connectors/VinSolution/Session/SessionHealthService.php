<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Session;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Notifications\SessionExpiredNotification;
use Kanvas\Exceptions\ValidationException;
use Throwable;

/**
 * Asks VinSolutions for a fresh token with the company's stored session, skipping the token cache so
 * the session itself is what gets tested. A dead session alerts the platform owners once per outage:
 * the flag is cleared only by a check that succeeds again.
 */
class SessionHealthService
{
    public function __construct(
        private readonly Companies $company,
        private readonly SessionClient $client = new SessionClient(),
    ) {
    }

    /**
     * @return bool whether the stored session still gets a token
     */
    public function check(): bool
    {
        try {
            $this->client->getToken((string) $this->company->get(ConfigurationEnum::SESSION_COOKIES->value));
        } catch (ValidationException) {
            $this->alertOnce();

            return false;
        }

        Redis::del($this->alertedKey());

        return true;
    }

    private function alertOnce(): void
    {
        $recipients = Str::emailList(config('kanvas.capability_gap.alert_emails', ''));

        if ($recipients === [] || ! Redis::setnx($this->alertedKey(), Carbon::now()->toIso8601String())) {
            return;
        }

        try {
            Notification::route('mail', $recipients)->notify(
                new SessionExpiredNotification(
                    companyName: (string) $this->company->name,
                    companyId: $this->company->getId(),
                    detectedAt: Carbon::now()->utc()->toDateTimeString(),
                )
            );
        } catch (Throwable $e) {
            // Unflag, so the next check owes the alert again instead of treating it as sent.
            Redis::del($this->alertedKey());

            throw $e;
        }
    }

    private function alertedKey(): string
    {
        return 'vinSolutionSessionAlerted-' . $this->company->getId();
    }
}
