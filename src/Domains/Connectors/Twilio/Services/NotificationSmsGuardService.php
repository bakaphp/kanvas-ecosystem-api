<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Twilio\Services;

use Baka\Support\Str;
use Illuminate\Support\Facades\Cache;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Twilio\Actions\ApplyDestinationRemediationAction;
use Kanvas\Connectors\Twilio\LineVerdict;
use Twilio\Exceptions\TwilioException;
use Twilio\Rest\Client as TwilioClient;

/**
 * The send guards of a notification text. A notification goes to a user's phone, not to a `People`
 * contact, so what `SmsTransport` keeps on the person is kept here in cache instead.
 */
class NotificationSmsGuardService
{
    public const string SAME_NUMBER = 'same_number';

    public const string BLOCKED_NUMBER = 'blocked_number';

    public const string LOOKUP_FAILED = 'lookup_failed';

    /**
     * A line refused for what it is (not a number, a landline, a VoIP line without texting) is not
     * worth another Lookup for a month; a line that passed is asked again sooner, because a mobile
     * can be ported or go out of service. A refusal that may not last is not remembered at all.
     */
    public const int REFUSED_VERDICT_DAYS = 30;

    public const int PASSED_VERDICT_DAYS = 7;

    public const int BLOCKED_DAYS = 30;

    public function __construct(
        private readonly TwilioClient $client
    ) {
    }

    /**
     * The code a text to this number is refused with, or null when it may go out. Fails closed: a
     * Lookup that could not be made is a refusal, and is not remembered.
     */
    public function refusalFor(Companies $company, string $from, string $to): ?string
    {
        $number = Str::toE164($to);

        if ($number === '') {
            return 'invalid_number';
        }

        if ($number === Str::toE164($from)) {
            return self::SAME_NUMBER;
        }

        if (Cache::has(self::blockedKey($company, $number))) {
            return self::BLOCKED_NUMBER;
        }

        $verdictKey = 'twilio:sms-line-verdict:' . $number;
        $known = Cache::get($verdictKey);

        if (self::isVerdict($known)) {
            return $known['code'];
        }

        try {
            $verdict = LineVerdict::fromLookup($this->lineOf($number), $number);
        } catch (TwilioException) {
            return self::LOOKUP_FAILED;
        }

        // A phone that is off today, or a Lookup that named no line type, is asked again next time,
        // as it is for a customer's text: remembered, it would silence a salesperson for a month.
        if (! $verdict->isRefused() || $verdict->isPermanent()) {
            Cache::put(
                $verdictKey,
                ['code' => $verdict->code],
                now()->addDays($verdict->isRefused() ? self::REFUSED_VERDICT_DAYS : self::PASSED_VERDICT_DAYS)
            );
        }

        return $verdict->code;
    }

    /**
     * A carrier failure says the same about a user's phone as about a customer's, but there is no
     * contact to mark: the number is kept out of this company's notification texts instead.
     */
    public static function blockOnCarrierFailure(Companies $company, string $to, string $errorCode): bool
    {
        $number = Str::toE164($to);

        if ($number === '' || ! in_array($errorCode, ApplyDestinationRemediationAction::REMEDIATED_CODES, true)) {
            return false;
        }

        Cache::put(self::blockedKey($company, $number), $errorCode, now()->addDays(self::BLOCKED_DAYS));

        return true;
    }

    protected function lineOf(string $number): object
    {
        return $this->client
            ->lookups
            ->v2
            ->phoneNumbers($number)
            ->fetch(['fields' => LineVerdict::LOOKUP_FIELDS]);
    }

    /**
     * Anything else under the key is not a verdict, and is asked again.
     */
    private static function isVerdict(mixed $cached): bool
    {
        return is_array($cached)
            && array_key_exists('code', $cached)
            && ($cached['code'] === null || is_string($cached['code']));
    }

    private static function blockedKey(Companies $company, string $number): string
    {
        return 'twilio:sms-blocked:' . $company->getId() . ':' . $number;
    }
}
