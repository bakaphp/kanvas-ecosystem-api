<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Twilio;

use Baka\Support\Str;

/**
 * What a Twilio Lookup says about texting a number: the one rule every caller of the Messages API
 * shares. Texts only go to mobile numbers and to VoIP numbers on a carrier known to carry texts. An
 * allow-list on purpose: a line type Twilio adds later, or a number it could not classify, must not
 * slip through.
 */
final readonly class LineVerdict
{
    public const string NON_FIXED_VOIP_CODE = 'non_fixed_voip';

    public const string VOIP_WITHOUT_SMS_CODE = 'voip_without_sms';

    /**
     * The Lookup v2 `fields` every caller must fetch: `fromLookup()` reads both packages.
     */
    public const string LOOKUP_FIELDS = 'line_type_intelligence,line_status';

    private const string VOIP_WITHOUT_SMS = 'VOIP without SMS';

    private const string NON_FIXED_VOIP = 'Non Fixed Voip';

    private const string MOBILE_LINE_TYPE = 'mobile';

    private const string LANDLINE_LINE_TYPE = 'landline';

    private const string UNKNOWN_LINE_TYPE = 'unknown';

    private const string NONFIXED_VOIP_LINE_TYPE = 'nonfixedvoip';

    private const array VOIP_LINE_TYPES = ['fixedvoip', self::NONFIXED_VOIP_LINE_TYPE];

    /**
     * Lookup classifies a VoIP line but cannot say whether texting is enabled on it; the carrier
     * behind the number is the only hint it gives. These are the wholesale networks behind the VoIP
     * numbers people really text from (Google Voice, TextNow...), plus the "SVR" marker of a
     * messaging-enabled line.
     */
    private const array VOIP_CARRIER_KEYWORDS = [
        'svr',
        'bandwidth',
        'onvoy',
        'sinch',
        'twilio',
        'telnyx',
        'peerless',
        'level 3',
        'enflick',
    ];

    /**
     * @param string $lineType lowercased; empty when the number is invalid or Twilio named no type
     */
    private function __construct(
        public ?string $code,
        public ?string $reason,
        public string $lineType
    ) {
    }

    /**
     * @param object $line a Lookup v2 answer fetched with `LOOKUP_FIELDS`
     */
    public static function fromLookup(object $line, string $number): self
    {
        if (! $line->valid) {
            return new self('invalid_number', $number . ' is not a valid phone number.', '');
        }

        $received = trim((string) ($line->lineTypeIntelligence['type'] ?? ''));
        $lineType = strtolower($received);
        $isVoip = in_array($lineType, self::VOIP_LINE_TYPES, true);

        if ($lineType !== self::MOBILE_LINE_TYPE && ! $isVoip) {
            $lookupError = $line->lineTypeIntelligence['error_code'] ?? null;

            return new self(
                'not_mobile',
                sprintf(
                    '%s has line type %s; texts only go to mobile and VoIP numbers.',
                    $number,
                    match (true) {
                        $lineType !== '' => $received,
                        $lookupError !== null => sprintf('unknown (Twilio lookup error %s)', $lookupError),
                        default => 'unknown (Twilio returned no line type)',
                    }
                ),
                $lineType
            );
        }

        $carrier = strtolower((string) ($line->lineTypeIntelligence['carrier_name'] ?? ''));

        // The person who wrote the text reads this reason as is, so it names no number or carrier.
        if ($isVoip && ! Str::contains($carrier, self::VOIP_CARRIER_KEYWORDS)) {
            return $lineType === self::NONFIXED_VOIP_LINE_TYPE
                ? new self(self::NON_FIXED_VOIP_CODE, self::NON_FIXED_VOIP, $lineType)
                : new self(self::VOIP_WITHOUT_SMS_CODE, self::VOIP_WITHOUT_SMS, $lineType);
        }

        $lineStatus = strtolower((string) ($line->lineStatus['status'] ?? 'unknown'));

        return in_array($lineStatus, ['inactive', 'unreachable'], true)
            ? new self('line_' . $lineStatus, $number . ' is ' . $lineStatus . ' and cannot receive texts.', $lineType)
            : new self(null, null, $lineType);
    }

    /**
     * What a number already marked `is_nonfixed_voip` is refused with, without another Lookup. A
     * refused fixedVoip line carries that mark too for now, so it is answered as a nonFixedVoip.
     */
    public static function nonFixedVoip(): self
    {
        return new self(self::NON_FIXED_VOIP_CODE, self::NON_FIXED_VOIP, self::NONFIXED_VOIP_LINE_TYPE);
    }

    /**
     * A verdict as `toArray()` kept it. Null for anything else, so a value that is not a verdict is
     * looked up again instead of trusted.
     */
    public static function fromArray(mixed $kept): ?self
    {
        if (! is_array($kept) || ! is_string($kept['line_type'] ?? null)) {
            return null;
        }

        $code = $kept['code'] ?? null;
        $reason = $kept['reason'] ?? null;
        $isPass = $code === null && $reason === null;
        $isRefusal = is_string($code) && is_string($reason);

        return $isPass || $isRefusal ? new self($code, $reason, $kept['line_type']) : null;
    }

    /**
     * @return array{code: ?string, reason: ?string, line_type: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'reason' => $this->reason,
            'line_type' => $this->lineType,
        ];
    }

    public function isRefused(): bool
    {
        return $this->code !== null;
    }

    /**
     * Whether the refusal is a fact about the number (not a number, a landline, a VoIP line without
     * texting) and so worth remembering. A line that is off or out of coverage, or one Twilio could
     * not classify this time, may be answered differently on the next Lookup.
     */
    public function isPermanent(): bool
    {
        return match ($this->code) {
            'invalid_number', self::VOIP_WITHOUT_SMS_CODE, self::NON_FIXED_VOIP_CODE => true,
            'not_mobile' => ! in_array($this->lineType, ['', self::UNKNOWN_LINE_TYPE], true),
            default => false,
        };
    }

    public function isLandline(): bool
    {
        return $this->lineType === self::LANDLINE_LINE_TYPE;
    }
}
