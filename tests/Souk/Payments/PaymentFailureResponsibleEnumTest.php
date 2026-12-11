<?php

declare(strict_types=1);

namespace Tests\Souk\Payments;

use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;
use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum as Reason;
use Kanvas\Souk\Payments\Enums\PaymentFailureResponsibleEnum as Responsible;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum as Source;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentFailureResponsibleEnumTest extends TestCase
{
    public static function classifications(): array
    {
        return [
            'insufficient funds is the customer' => [Source::ISSUER, Reason::INSUFFICIENT_FUNDS, Responsible::CUSTOMER],
            'abandoned 3DS is the customer' => [Source::ISSUER, Reason::AUTHENTICATION_ABANDONED, Responsible::CUSTOMER],
            'a plain decline is the bank' => [Source::ISSUER, Reason::CARD_DECLINED, Responsible::BANK],
            'failed authentication is the bank' => [Source::ISSUER, Reason::AUTHENTICATION_FAILED, Responsible::BANK],
            'a risk rule is the gateway' => [Source::RISK_RULES, Reason::FRAUD_RULE, Responsible::GATEWAY],
            'the directory is the gateway' => [Source::CARD_NETWORK, Reason::DIRECTORY_UNAVAILABLE, Responsible::GATEWAY],
            'a gateway error is the gateway' => [Source::GATEWAY, Reason::GATEWAY_ERROR, Responsible::GATEWAY],
            'a timeout is unconfirmed' => [Source::GATEWAY, Reason::GATEWAY_UNCONFIRMED, Responsible::UNCONFIRMED],
            'held for review is unconfirmed' => [Source::RISK_RULES, Reason::HELD_FOR_REVIEW, Responsible::UNCONFIRMED],
            'a card not enrolled in 3DS is the bank' => [Source::CARD_NETWORK, Reason::CARD_NOT_ENROLLED, Responsible::BANK],
            'the velocity limit is our protection' => [Source::PLATFORM, Reason::VELOCITY_LIMIT, Responsible::PLATFORM_PROTECTION],
            'an ECI the merchant account does not accept is the gateway' => [
                Source::RISK_RULES,
                Reason::ECI_NOT_ACCEPTED,
                Responsible::GATEWAY,
            ],
            'a platform error is ours' => [Source::PLATFORM, Reason::POST_AUTHORIZATION_ERROR, Responsible::PLATFORM_ERROR],
            'unknown stays unclassified' => [Source::UNKNOWN, Reason::UNCLASSIFIED, Responsible::UNCLASSIFIED],
        ];
    }

    #[DataProvider('classifications')]
    public function testMapsAClassificationToWhoIsResponsible(
        Source $source,
        Reason $reason,
        Responsible $expected
    ): void {
        $this->assertSame(
            $expected,
            Responsible::fromClassification(new PaymentFailureClassification($source, $reason))
        );
    }
}
