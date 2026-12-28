<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\SendCustomerPoStockNoticeTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\SubmitCustomerPoTool;
use Kanvas\Scribe\SalesOrders\Actions\CancelSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Intake\Actions\SendCustomerPoStockNoticeAction;
use Kanvas\Scribe\SalesOrders\Intake\Agents\CustomerPoDocumentAgent;
use Kanvas\Scribe\SalesOrders\Intake\Notifications\CustomerPoStockNoticeNotification;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoStockNotice;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Social\Channels\Models\Channel;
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

    protected array $connectionsToTransact = [
        'mysql',
        'ecosystem',
        'inventory',
        'commerce',
        'crm',
        'accounting',
        'social',
    ];

    private string $threadId;
    private string $turnId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustomerPoTenant();
        Notification::fake();
        $this->threadId = Str::uuid()->toString();
        $this->turnId = Str::uuid()->toString();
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
        $this->assertNull($preview['already_sent']);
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

        $refused = $this->tool()->__invoke(order_number: $order->order_number, to: ['stranger@elsewhere.test']);

        $this->assertFalse($refused['sent']);
        Notification::assertNothingSent();

        $sent = $this->confirmAndSend($order, [$email]);

        $this->assertTrue($sent['sent'], json_encode($sent));
        Notification::assertSentOnDemandTimes(CustomerPoStockNoticeNotification::class, 1);
        $this->assertSame([$email], $order->fresh()->get(SendCustomerPoStockNoticeAction::SENT_FIELD)['sent_to']);
        $this->assertSame(6.0, (float) $order->lines()->firstOrFail()->quantity, 'The order is not changed.');
        $person = People::query()
            ->whereHas('contacts', fn (Builder $query): Builder => $query->where('value', $email))
            ->firstOrFail();
        $history = Channel::query()->where('slug', new PeopleChannelService()->slugFor($person))->firstOrFail();
        $this->assertTrue(
            $history->messages()->where('message', 'like', '%Availability for your PO 3848%')->exists(),
            'The email is on the history of the person.'
        );

        $again = $this->tool()->__invoke(order_number: $order->order_number);

        $this->assertSame([$email], $again['already_sent']['sent_to']);
    }

    public function testAYesInTheSameTurnSendsNothing(): void
    {
        $order = $this->orderOfSix(stock: 2);
        $email = $this->contactOfTheCustomer();
        $preview = $this->tool()->__invoke(order_number: $order->order_number, to: [$email]);

        $again = $this->tool()->__invoke(
            order_number: $order->order_number,
            to: [$email],
            confirmation_token: $preview['confirmation_token'] ?? null,
        );

        $this->assertSame('confirmation_required', $preview['status'], json_encode($preview));
        $this->assertFalse($again['sent']);
        Notification::assertNothingSent();
    }

    public function testATokenDoesNotCoverOtherText(): void
    {
        $order = $this->orderOfSix(stock: 2);
        $email = $this->contactOfTheCustomer();
        $preview = $this->tool()->__invoke(order_number: $order->order_number, to: [$email]);
        $this->turnId = Str::uuid()->toString();

        $changed = $this->tool()->__invoke(
            order_number: $order->order_number,
            to: [$email],
            message: 'Never approved.',
            confirmation_token: $preview['confirmation_token'],
        );

        $this->assertSame('confirmation_required', $changed['status'], json_encode($changed));
        Notification::assertNothingSent();
    }

    public function testNothingIsSentWhenTheOrderChangedSinceTheNoticeWasShown(): void
    {
        $order = $this->orderOfSix(stock: 2);
        $shown = new CustomerPoStockNotice()->of($order);
        $order->lines()->firstOrFail()->update(['quantity' => 5]);

        try {
            new SendCustomerPoStockNoticeAction(
                order: $order,
                user: $this->user,
                recipients: [$this->contactOfTheCustomer()],
                approved: $shown,
            )->execute();
            $this->fail('A notice the person never saw was sent.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('changed since', $e->getMessage());
        }

        Notification::assertNothingSent();
    }

    public function testNothingIsSaidWhileAPriceIsOpen(): void
    {
        $order = $this->orderOfSix(stock: 2, asked: 2.50);

        $refused = $this->tool()->__invoke(order_number: $order->order_number);

        $this->assertSame('no_notice', $refused['reason'], json_encode($refused));
        $this->assertStringContainsString('price', $refused['error']);
        $this->assertArrayNotHasKey('adjusted_order', $refused);
    }

    public function testNothingIsSaidAboutAPoThatNoLongerWaitsForReview(): void
    {
        $order = $this->orderOfSix(stock: 2);
        new CancelSalesOrderAction($order, 'Wrong PO')->execute();

        $refused = $this->tool()->__invoke(order_number: $order->order_number);

        $this->assertSame('no_notice', $refused['reason'], json_encode($refused));
        $this->assertStringContainsString('waiting for review', $refused['error']);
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

        $result = $this->confirmAndSend($order, [$first, $second]);

        $this->assertTrue($result['sent'], json_encode($result));
        $this->assertCount(1, $result['sent_to']);
        $this->assertCount(1, $result['failed']);
        $this->assertEqualsCanonicalizing([$first, $second], [...$result['sent_to'], ...$result['failed']]);
        $this->assertSame(
            $result['sent_to'],
            $order->fresh()->get(SendCustomerPoStockNoticeAction::SENT_FIELD)['sent_to']
        );
    }

    public function testNobodyIsAskedWhoToSendItToWhenNoLineIsShort(): void
    {
        $order = $this->orderOfSix(stock: 50);

        $refused = $this->tool()->__invoke(order_number: $order->order_number);

        $this->assertFalse($refused['sent']);
        $this->assertSame('no_notice', $refused['reason'], json_encode($refused));
        Notification::assertNothingSent();
    }

    public function testNothingIsSaidAboutAPoWithALineNobodyCheckedTheStockOf(): void
    {
        $order = $this->orderOfSix(
            stock: 2,
            more: [['upc' => '4511338999999', 'quantity' => 1, 'unit_price' => 1.00]]
        );

        $refused = $this->tool()->__invoke(order_number: $order->order_number);

        $this->assertSame('no_notice', $refused['reason'], json_encode($refused));
        $this->assertArrayNotHasKey('adjusted_order', $refused);
        Notification::assertNothingSent();
    }

    /**
     * @param list<array<string, mixed>> $more
     */
    private function orderOfSix(int $stock, array $more = [], float $asked = 2.90): SalesOrder
    {
        $variant = $this->variant('4511338002490', stock: $stock);
        $this->clientPrices([$variant->barcode => 2.90]);

        CustomerPoDocumentAgent::fake([[
            'po_number' => '3848',
            'buyer_name' => $this->customer->name,
            'lines' => [['upc' => $variant->barcode, 'quantity' => 6, 'unit_price' => $asked], ...$more],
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

    /**
     * @param list<string> $to
     *
     * @return array<string, mixed>
     */
    private function confirmAndSend(SalesOrder $order, array $to): array
    {
        $preview = $this->tool()->__invoke(order_number: $order->order_number, to: $to);
        $this->turnId = Str::uuid()->toString();

        return $this->tool()->__invoke(
            order_number: $order->order_number,
            to: $to,
            confirmation_token: $preview['confirmation_token'],
        );
    }

    private function tool(): SendCustomerPoStockNoticeTool
    {
        return new SendCustomerPoStockNoticeTool()
            ->withContext($this->kanvasApp, $this->seller, $this->user)
            ->withTurn($this->threadId, $this->turnId);
    }
}
