<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Notification;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\SendCustomerPoStockNoticeTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\SubmitCustomerPoTool;
use Kanvas\Scribe\SalesOrders\Intake\Actions\SendCustomerPoStockNoticeAction;
use Kanvas\Scribe\SalesOrders\Intake\Agents\CustomerPoDocumentAgent;
use Kanvas\Scribe\SalesOrders\Intake\Notifications\CustomerPoStockNoticeNotification;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoStockNotice;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Scribe\SalesOrders\Intake\Concerns\BuildsCustomerPoTenant;
use Tests\TestCase;

#[Group('serial')]
class CustomerPoStockNoticeTest extends TestCase
{
    use BuildsCustomerPoTenant;
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'inventory', 'commerce', 'crm', 'accounting'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustomerPoTenant();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        $this->tearDownCustomerPoTenant();
        parent::tearDown();
    }

    public function testThePreviewShowsWhatIsAvailableAndSendsNothing(): void
    {
        $order = $this->orderOfSix(stock: 2);

        $preview = $this->tool()->__invoke(order_number: $order->order_number);

        $this->assertFalse($preview['sent']);
        $this->assertTrue($preview['adjusted_order']['short']);
        $this->assertSame(6.0, $preview['adjusted_order']['lines'][0]['ordered']);
        $this->assertSame(2.0, $preview['adjusted_order']['lines'][0]['available']);
        Notification::assertNothingSent();
    }

    public function testTheEmailShowsWhatWasOrderedAndWhatIsAvailable(): void
    {
        $order = $this->orderOfSix(stock: 2);
        $notification = new CustomerPoStockNoticeNotification(
            $order,
            new CustomerPoStockNotice()->of($order),
            'Tell us what you prefer.'
        );

        $mail = $notification->toMail(Notification::route('mail', 'orders@client.test'));
        $html = (string) $mail->render();

        $this->assertSame('Availability for your PO 3848', $mail->subject);
        $this->assertStringContainsString('Tell us what you prefer.', $html);
        $this->assertStringContainsString('Available:', $html);
        $this->assertStringContainsString('USD 5.80', $html);
    }

    public function testItIsSentOnlyToAnAddressOnFileForTheCustomer(): void
    {
        $order = $this->orderOfSix(stock: 2);
        $email = $this->contactOfTheCustomer();

        $refused = $this->tool()->__invoke(
            order_number: $order->order_number,
            send: true,
            to: ['stranger@elsewhere.test'],
        );

        $this->assertFalse($refused['sent']);
        Notification::assertNothingSent();

        $sent = $this->tool()->__invoke(order_number: $order->order_number, send: true, to: [$email]);

        $this->assertTrue($sent['sent'], json_encode($sent));
        Notification::assertSentOnDemandTimes(CustomerPoStockNoticeNotification::class, 1);
        $this->assertSame([$email], $order->fresh()->get(SendCustomerPoStockNoticeAction::SENT_FIELD)['sent_to']);
        $this->assertSame(6.0, (float) $order->lines()->firstOrFail()->quantity, 'The order is not changed.');
    }

    public function testAnAddressOnADomainAllowedForCcIsStillRefused(): void
    {
        $order = $this->orderOfSix(stock: 2);
        $setting = ConfigurationEnum::AGENT_EMAIL_CC_ALLOWED_DOMAINS->value;
        $before = $this->kanvasApp->get($setting);
        $this->kanvasApp->set($setting, ['allowed.test']);

        try {
            $refused = $this->tool()->__invoke(
                order_number: $order->order_number,
                send: true,
                to: ['stranger@allowed.test'],
            );
        } finally {
            $before === null ? $this->kanvasApp->del($setting) : $this->kanvasApp->set($setting, $before);
        }

        $this->assertSame('recipient_not_allowed', $refused['reason'], json_encode($refused));
        Notification::assertNothingSent();
    }

    public function testAFailedAddressDoesNotHideWhoAlreadyGotIt(): void
    {
        $order = $this->orderOfSix(stock: 2);
        $first = $this->contactOfTheCustomer();
        $second = $this->contactOfTheCustomer();
        $calls = 0;
        Notification::swap(Mockery::mock(ChannelManager::class, function ($mock) use (&$calls): void {
            $mock->shouldReceive('sendNow')->andReturnUsing(function () use (&$calls): void {
                if (++$calls === 2) {
                    throw new RuntimeException('Mail server refused.');
                }
            });
        }));

        $result = $this->tool()->__invoke(order_number: $order->order_number, send: true, to: [$first, $second]);

        $this->assertTrue($result['sent'], json_encode($result));
        $this->assertSame([$first], $result['sent_to']);
        $this->assertSame([$second], $result['failed']);
        $this->assertSame([$first], $order->fresh()->get(SendCustomerPoStockNoticeAction::SENT_FIELD)['sent_to']);
    }

    public function testNothingIsSentWhenNoLineIsShort(): void
    {
        $order = $this->orderOfSix(stock: 50);
        $email = $this->contactOfTheCustomer();

        $refused = $this->tool()->__invoke(order_number: $order->order_number, send: true, to: [$email]);

        $this->assertFalse($refused['sent']);
        $this->assertSame('send_refused', $refused['reason']);
        Notification::assertNothingSent();
    }

    public function testNothingIsSaidAboutAPoWithALineNobodyCheckedTheStockOf(): void
    {
        $order = $this->orderOfSix(
            stock: 2,
            more: [['upc' => '4511338999999', 'quantity' => 1, 'unit_price' => 1.00]]
        );

        $refused = $this->tool()->__invoke(order_number: $order->order_number);

        $this->assertSame('stock_unknown', $refused['reason'], json_encode($refused));
        $this->assertArrayNotHasKey('adjusted_order', $refused);
        Notification::assertNothingSent();
    }

    /**
     * @param list<array<string, mixed>> $more
     */
    private function orderOfSix(int $stock, array $more = []): SalesOrder
    {
        $variant = $this->variant('4511338002490', stock: $stock);
        $this->clientPrices([$variant->barcode => 2.90]);

        CustomerPoDocumentAgent::fake([[
            'po_number' => '3848',
            'buyer_name' => $this->customer->name,
            'lines' => [['upc' => $variant->barcode, 'quantity' => 6, 'unit_price' => 2.90], ...$more],
        ]]);

        $submitted = new SubmitCustomerPoTool()
            ->withContext($this->kanvasApp, $this->seller, $this->user)
            ->__invoke(po_text: 'PO 3848, 6 units');

        return SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail();
    }

    private function contactOfTheCustomer(): string
    {
        $email = 'orders-' . uniqid() . '@client.test';
        $person = People::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->seller->getId())
            ->create();
        $person->contacts()->delete();
        $person->addEmail($email);
        $this->customer->addPeople($person);

        return $email;
    }

    private function tool(): SendCustomerPoStockNoticeTool
    {
        return new SendCustomerPoStockNoticeTool()->withContext($this->kanvasApp, $this->seller, $this->user);
    }
}
