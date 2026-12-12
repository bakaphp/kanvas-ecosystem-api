<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Twilio;

use Baka\Support\Str;
use Illuminate\Support\Arr;
use Kanvas\Connectors\Twilio\LineVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Connectors\Integration\Twilio\Concerns\FakesTwilioSmsTransport;
use Tests\TestCaseUnit;

/**
 * What the Lookup rule answers for every shape of Lookup payload, and how a verdict is kept.
 */
final class LineVerdictTest extends TestCaseUnit
{
    use FakesTwilioSmsTransport;

    private const string TO = '+18295550142';

    /**
     * The rule as `SmsTransport::refusalForLine()` wrote it on 1.x before it was extracted, kept
     * here as the reference the extracted rule is compared against.
     *
     * @return array{0: ?string, 1: ?string, 2: string} [code, reason, lowercased line type]
     */
    private static function ruleBeforeExtraction(object $line, string $to): array
    {
        if (! $line->valid) {
            return ['invalid_number', $to . ' is not a valid phone number.', ''];
        }

        $received = trim((string) ($line->lineTypeIntelligence['type'] ?? ''));
        $lineType = strtolower($received);
        $isVoip = in_array($lineType, ['fixedvoip', 'nonfixedvoip'], true);

        if ($lineType !== 'mobile' && ! $isVoip) {
            $lookupError = $line->lineTypeIntelligence['error_code'] ?? null;

            return ['not_mobile', sprintf(
                '%s has line type %s; texts only go to mobile and VoIP numbers.',
                $to,
                match (true) {
                    $lineType !== '' => $received,
                    $lookupError !== null => sprintf('unknown (Twilio lookup error %s)', $lookupError),
                    default => 'unknown (Twilio returned no line type)',
                }
            ), $lineType];
        }

        $carrier = strtolower((string) ($line->lineTypeIntelligence['carrier_name'] ?? ''));
        $keywords = ['svr', 'bandwidth', 'onvoy', 'sinch', 'twilio', 'telnyx', 'peerless', 'level 3', 'enflick'];

        if ($isVoip && ! Str::contains($carrier, $keywords)) {
            return $lineType === 'nonfixedvoip'
                ? ['non_fixed_voip', 'Non Fixed Voip', $lineType]
                : ['voip_without_sms', 'VOIP without SMS', $lineType];
        }

        $lineStatus = strtolower((string) ($line->lineStatus['status'] ?? 'unknown'));

        return in_array($lineStatus, ['inactive', 'unreachable'], true)
            ? ['line_' . $lineStatus, $to . ' is ' . $lineStatus . ' and cannot receive texts.', $lineType]
            : [null, null, $lineType];
    }

    public function testTheExtractedRuleAnswersEveryLookupAsTheTransportDidBeforeIt(): void
    {
        $types = [
            'absent', null, '', ' ', 'mobile', 'MOBILE', ' Mobile ', 'landline', 'LANDLINE', 'Landline ',
            'fixedVoip', 'FIXEDVOIP', 'nonFixedVoip', 'NONFIXEDVOIP', 'tollFree', 'unknown', 'pager', 'voip',
        ];
        $carriers = [
            'absent', null, '', 'Some VoIP Co', 'Bandwidth.com CLEC, LLC - IL', 'BANDWIDTH', 'Level 3 Comm',
            'T-Mobile USA SVR', 'Enflick',
        ];
        $statuses = [
            'absent', null, [], ['status' => null], 'active', 'INACTIVE', 'inactive', 'Unreachable', 'reachable',
            'unknown',
        ];
        $errors = ['absent', null, 60600, '60601'];
        $lookups = Arr::crossJoin([true, false], $types, $carriers, $statuses, $errors);

        foreach ($lookups as [$valid, $type, $carrier, $status, $error]) {
            $line = (object) [
                'valid' => $valid,
                'lineTypeIntelligence' => array_filter(
                    ['type' => $type, 'carrier_name' => $carrier, 'error_code' => $error],
                    fn (mixed $value): bool => $value !== 'absent'
                ),
                'lineStatus' => match (true) {
                    $status === 'absent' => null,
                    is_string($status) => ['status' => $status],
                    default => $status,
                },
            ];

            $verdict = LineVerdict::fromLookup($line, self::TO);

            $this->assertSame(
                self::ruleBeforeExtraction($line, self::TO),
                [$verdict->code, $verdict->reason, $verdict->lineType],
                json_encode($line)
            );
            $this->assertSame($verdict->code !== null, $verdict->isRefused());
            $this->assertSame($verdict->lineType === 'landline', $verdict->isLandline());
        }

        // No `line_type_intelligence` at all: what Twilio answers when the package is not on the account.
        $bare = (object) ['valid' => true, 'lineTypeIntelligence' => null, 'lineStatus' => null];
        $verdict = LineVerdict::fromLookup($bare, self::TO);
        $this->assertSame(
            self::ruleBeforeExtraction($bare, self::TO),
            [$verdict->code, $verdict->reason, $verdict->lineType]
        );
        $this->assertSame('not_mobile', $verdict->code);

        $this->assertGreaterThan(10000, count($lookups));
    }

    public function testTheMarkOfAnAlreadyKnownNonFixedVoipIsRefusedWithItsOwnCodeAndReason(): void
    {
        $marked = LineVerdict::nonFixedVoip();

        $this->assertSame('non_fixed_voip', $marked->code);
        $this->assertSame('Non Fixed Voip', $marked->reason);
        $this->assertTrue($marked->isRefused());
    }

    public function testAVerdictComesBackAsItWasKept(): void
    {
        $landline = LineVerdict::fromLookup(self::line(['type' => 'landline']), self::TO);

        $this->assertEquals($landline, LineVerdict::fromArray($landline->toArray()));
        $this->assertTrue(LineVerdict::fromArray($landline->toArray())->isPermanent());
    }

    #[DataProvider('refusalsAndWhetherTheyLast')]
    public function testOnlyARefusalAboutWhatTheLineIsIsPermanent(object $line, bool $permanent): void
    {
        $verdict = LineVerdict::fromLookup($line, self::TO);

        $this->assertTrue($verdict->isRefused());
        $this->assertSame($permanent, $verdict->isPermanent());
    }

    public static function refusalsAndWhetherTheyLast(): array
    {
        return [
            'not a number' => [(object) ['valid' => false, 'lineTypeIntelligence' => [], 'lineStatus' => []], true],
            'landline' => [self::line(['type' => 'landline']), true],
            'VoIP without texting' => [self::line(['type' => 'fixedVoip', 'carrier_name' => 'Some VoIP Co']), true],
            'non fixed VoIP without texting' => [self::line(['type' => 'nonFixedVoip']), true],
            'no line type named' => [self::line([]), false],
            'a type Twilio could not tell' => [self::line(['type' => 'unknown']), false],
            'lookup error inside the answer' => [self::line(['error_code' => 60601]), false],
            'inactive' => [self::line(['type' => 'mobile'], 'inactive'), false],
            'unreachable' => [self::line(['type' => 'mobile'], 'unreachable'), false],
        ];
    }
}
