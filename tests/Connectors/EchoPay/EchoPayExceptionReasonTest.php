<?php

declare(strict_types=1);

namespace Tests\Connectors\EchoPay;

use Kanvas\Connectors\EchoPay\Exceptions\EchoPayException;
use PHPUnit\Framework\TestCase;

final class EchoPayExceptionReasonTest extends TestCase
{
    public function testTheReasonAtTheTopOfTheDataIsRead(): void
    {
        $e = new EchoPayException('Cannot setup payer', errorBody: [
            'data' => [
                'id' => '7962245673316333804886',
                'reason' => 'INVALID_ACCOUNT',
                'message' => 'Decline - Invalid account number',
                'status' => 'INVALID_REQUEST',
            ],
        ]);

        $failure = $e->toPaymentFailure();

        $this->assertSame('INVALID_ACCOUNT', $failure->code);
        $this->assertSame('Decline - Invalid account number', $failure->message);
    }

    public function testTheErrorInformationReasonWins(): void
    {
        $e = new EchoPayException('Declined', errorBody: [
            'data' => [
                'reason' => 'INVALID_ACCOUNT',
                'errorInformation' => ['reason' => 'INSUFFICIENT_FUND', 'message' => 'Insufficient funds'],
            ],
        ]);

        $this->assertSame('INSUFFICIENT_FUND', $e->getReason());
        $this->assertSame('Insufficient funds', $e->getGatewayMessage());
    }

    public function testInvalidDataOnTheCardNumberIsAnInvalidCard(): void
    {
        $e = new EchoPayException('Cannot enroll payer', errorBody: [
            'data' => [
                'reason' => 'INVALID_DATA',
                'message' => 'Declined - One or more fields in the request contains invalid data',
                'details' => [['field' => 'paymentInformation.card.number', 'reason' => 'INVALID_DATA']],
            ],
        ]);

        $this->assertSame('INVALID_CARD', $e->getReason());
    }

    public function testInvalidDataOnTheBillingAddressStaysInvalidData(): void
    {
        $e = new EchoPayException('Cannot enroll payer', errorBody: [
            'data' => [
                'reason' => 'INVALID_DATA',
                'details' => [
                    ['field' => 'paymentInformation.card.number', 'reason' => 'INVALID_DATA'],
                    ['field' => 'orderInformation.billTo.address1', 'reason' => 'INVALID_DATA'],
                ],
            ],
        ]);

        $this->assertSame('INVALID_DATA', $e->getReason());
    }

    public function testABodyWithoutAReasonKeepsTheExceptionAsTheCode(): void
    {
        $e = new EchoPayException('Unable to verify user permissions', errorBody: [
            'message' => 'Unable to verify user permissions',
        ]);

        $this->assertNull($e->getReason());
        $this->assertSame('EchoPayException', $e->toPaymentFailure()->code);
    }
}
