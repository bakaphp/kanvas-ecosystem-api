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

    public function testABodyWithoutAReasonKeepsTheExceptionAsTheCode(): void
    {
        $e = new EchoPayException('Unable to verify user permissions', errorBody: [
            'message' => 'Unable to verify user permissions',
        ]);

        $this->assertNull($e->getReason());
        $this->assertSame('EchoPayException', $e->toPaymentFailure()->code);
    }
}
