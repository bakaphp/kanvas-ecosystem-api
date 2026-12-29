<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\CardNet;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\CardNet\DataTransferObject\CardDetail;
use Kanvas\Connectors\CardNet\Enums\CustomFieldEnum;
use Kanvas\Connectors\CardNet\Exceptions\CardNetException;
use Kanvas\Connectors\CardNet\Services\CardNetService;
use Kanvas\Souk\Payments\Infrastructure\Processors\CardNet\CardNetProcessor;
use Kanvas\Users\Models\Users;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
final class CardNetStaleCustomerTest extends TestCase
{
    use DatabaseTransactions;

    protected Apps $kanvasApp;
    protected Users $kanvasUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->kanvasUser = static::$cachedUser;
        $this->kanvasUser->set(CustomFieldEnum::CUSTOMER_ID->value, 555);
    }

    protected function tearDown(): void
    {
        $this->kanvasUser->del(CustomFieldEnum::CUSTOMER_ID->value);
        Mockery::close();
        parent::tearDown();
    }

    public function testARejectedStoredCustomerIsReplacedAndTheCardIsSaved(): void
    {
        $service = $this->service();
        $service->shouldReceive('tokenizeDirect')
            ->once()
            ->withArgs(fn (CardDetail $card) => $card->customerId === 555)
            ->andReturn(['Error' => ['ErrorCode' => 'TK011', 'Message' => 'CUSTOMER_NOT_FOUND']]);
        $this->expectsANewCustomerThatTokenizes($service);

        $result = $this->processor($service)->tokenize($this->cardDetails(), $this->kanvasUser);

        $this->assertTrue($result->success);
        $this->assertSame(777, $result->raw[CustomFieldEnum::CUSTOMER_ID->value]);
        $this->assertSame(777, (int) $this->kanvasUser->get(CustomFieldEnum::CUSTOMER_ID->value));
    }

    public function testACustomerRejectedWithAnHttpErrorIsReplacedToo(): void
    {
        $service = $this->service();
        $service->shouldReceive('tokenizeDirect')
            ->once()
            ->withArgs(fn (CardDetail $card) => $card->customerId === 555)
            ->andThrow(new CardNetException(
                message: "The customer is not assigned to the specified private key or It's not found for the specified ID",
                code: 400,
            ));
        $this->expectsANewCustomerThatTokenizes($service);

        $result = $this->processor($service)->tokenize($this->cardDetails(), $this->kanvasUser);

        $this->assertTrue($result->success);
        $this->assertSame(777, $result->raw[CustomFieldEnum::CUSTOMER_ID->value]);
    }

    public function testASecondRejectionFailsWithoutRetryingAgain(): void
    {
        $service = $this->service();
        $service->shouldReceive('tokenizeDirect')
            ->twice()
            ->andReturn(['Error' => ['ErrorCode' => 'TK011', 'Message' => 'CUSTOMER_NOT_FOUND']]);
        $service->shouldReceive('createCustomer')->once()->andReturn(['CustomerId' => 777]);

        $result = $this->processor($service)->tokenize($this->cardDetails(), $this->kanvasUser);

        $this->assertFalse($result->success);
        $this->assertSame('CUSTOMER_NOT_FOUND', $result->message);
    }

    public function testOtherTokenizationErrorsKeepTheStoredCustomer(): void
    {
        $service = $this->service();
        $service->shouldReceive('tokenizeDirect')
            ->once()
            ->andReturn(['Error' => ['ErrorCode' => 'TK003', 'Message' => 'INVALID_CARD']]);
        $service->shouldNotReceive('createCustomer');

        $result = $this->processor($service)->tokenize($this->cardDetails(), $this->kanvasUser);

        $this->assertFalse($result->success);
        $this->assertSame(555, (int) $this->kanvasUser->get(CustomFieldEnum::CUSTOMER_ID->value));
    }

    private function expectsANewCustomerThatTokenizes(MockInterface&CardNetService $service): void
    {
        $service->shouldReceive('createCustomer')->once()->andReturn(['CustomerId' => 777]);
        $service->shouldReceive('tokenizeDirect')
            ->once()
            ->withArgs(fn (CardDetail $card) => $card->customerId === 777)
            ->andReturn(['TokenId' => 'CT__TOKEN', 'Brand' => 'VISA']);
        $service->shouldReceive('getCustomer')
            ->once()
            ->with(777)
            ->andReturn(['CustomerId' => 777, 'PaymentProfiles' => []]);
    }

    private function service(): MockInterface&CardNetService
    {
        /** @var MockInterface&CardNetService $service */
        $service = Mockery::mock(CardNetService::class);

        return $service;
    }

    private function processor(CardNetService $service): CardNetProcessor
    {
        return new CardNetProcessor($this->kanvasApp, $service);
    }

    private function cardDetails(): array
    {
        return [
            'number' => '4111 1111 1111 1111',
            'cvv' => '123',
            'expiration_date' => '12/29',
            'firstname' => 'Test',
            'lastname' => 'Card',
        ];
    }
}
