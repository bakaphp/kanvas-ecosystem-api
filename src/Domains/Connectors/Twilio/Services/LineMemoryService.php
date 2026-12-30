<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Twilio\Services;

use Baka\Support\Str;
use Illuminate\Support\Facades\Cache;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Twilio\Actions\ApplyDestinationRemediationAction;
use Kanvas\Connectors\Twilio\LineVerdict;

/**
 * What is known about a number that is on no person's contacts. A customer's number keeps its marks
 * on the `People` contact; a colleague's phone, which a notification texts, has no contact, so the
 * same knowledge is kept in cache.
 */
final class LineMemoryService
{
    public const string BLOCKED_NUMBER = 'blocked_number';

    /**
     * A line refused for what it is (not a number, a landline, a VoIP line without texting) is not
     * worth another Lookup for a month; a line that passed is asked again sooner, because a mobile
     * can be ported or go out of service.
     */
    public const int REFUSED_VERDICT_DAYS = 30;

    public const int PASSED_VERDICT_DAYS = 7;

    public const int BLOCKED_DAYS = 30;

    /**
     * A fact about the number, not about a company: every company's text to it reads the same one.
     */
    public static function verdictOf(string $number): ?LineVerdict
    {
        return LineVerdict::fromArray(Cache::get(self::verdictKey($number)));
    }

    /**
     * A phone that is off today, or a Lookup that named no line type, is asked again next time, as
     * it is for a customer's text: remembered, it would silence a salesperson for a month.
     */
    public static function remember(string $number, LineVerdict $verdict): void
    {
        if ($verdict->isRefused() && ! $verdict->isPermanent()) {
            return;
        }

        Cache::put(
            self::verdictKey($number),
            $verdict->toArray(),
            now()->addDays($verdict->isRefused() ? self::REFUSED_VERDICT_DAYS : self::PASSED_VERDICT_DAYS)
        );
    }

    public static function isBlocked(Companies $company, string $number): bool
    {
        return Cache::has(self::blockedKey($company, $number));
    }

    /**
     * A carrier failure says the same about a colleague's phone as about a customer's, but there is
     * no contact to mark: the number is kept out of this company's texts instead. One company's
     * failure says nothing about another company's route to the number.
     */
    public static function blockOnCarrierFailure(Companies $company, string $number, string $errorCode): void
    {
        $isCarrierFailure = in_array($errorCode, ApplyDestinationRemediationAction::REMEDIATED_CODES, true);

        if (Str::toE164($number) === '' || ! $isCarrierFailure) {
            return;
        }

        Cache::put(self::blockedKey($company, $number), $errorCode, now()->addDays(self::BLOCKED_DAYS));
    }

    private static function verdictKey(string $number): string
    {
        return 'twilio:sms-line-verdict:' . Str::toE164($number);
    }

    private static function blockedKey(Companies $company, string $number): string
    {
        return 'twilio:sms-blocked:' . $company->getId() . ':' . Str::toE164($number);
    }
}
