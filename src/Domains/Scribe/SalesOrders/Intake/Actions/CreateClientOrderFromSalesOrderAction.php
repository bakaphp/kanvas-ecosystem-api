<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str as IlluminateStr;
use Kanvas\Companies\Models\Companies;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Actions\CreatePeopleFromUserAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Regions\Models\Regions;
use Kanvas\Regions\Services\RegionResolutionService;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\SalesOrders\Enums\PoSourceEnum;
use Kanvas\Scribe\SalesOrders\Enums\SalesOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoQuoteStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoErpCatalogs;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Models\SalesOrderLine;
use Kanvas\Souk\Orders\Actions\CreateOrderAction;
use Kanvas\Souk\Orders\DataTransferObject\Order as OrderData;
use Kanvas\Souk\Orders\DataTransferObject\OrderItem as OrderItemData;
use Kanvas\Souk\Orders\Enums\OrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\DataCollection;
use Throwable;

/**
 * A confirmed customer PO becomes an order at the prices the sales order was confirmed at, with workflows off so
 * no other automation sends it anywhere. That order, not the sales order, goes to the ERP as a quote for the
 * customer.
 *
 * Where the order lives is the one thing a portal changes. A customer with a portal company gets the order it
 * would have placed there: on its own company, for one of its users. A customer with none gets it on the
 * seller's company, for the person the seller knows them by. The sales order, the invoice and the ERP document
 * are the seller's either way. A seller with no ERP gets the order's draft invoice here instead of a quote there
 * (CreateInvoiceForSalesOrderAction).
 *
 * The sales order row is locked while the order is made and linked (`sales_orders.order_id`), so a retry or a
 * second job reuses the order instead of making another; the quote is pushed after, and the push is safe to repeat
 * (ErpCatalog::pushQuote). A refused quote is recorded on the sales order and thrown, for the job to retry and,
 * in the end, tell a person. A run that fails before the ERP is asked (the order could not be made) is recorded
 * the same way: left as pending it would show a quote on its way for good, with no way to send it again.
 */
class CreateClientOrderFromSalesOrderAction
{
    use LocksDocumentRow;

    public const string QUOTE_FIELD = 'customer_po_quote';

    public const array CONFIRMED_STATUSES = [SalesOrderStatusEnum::CONFIRMED, SalesOrderStatusEnum::ACCEPTED];

    public const string FAILED_ON_OUR_SIDE = 'Something failed on our side before the ERP answered. '
        . 'It was reported; send it again once it is fixed.';

    public function __construct(
        protected readonly SalesOrder $salesOrder,
    ) {
    }

    public function execute(): Order
    {
        try {
            $order = $this->withRowLocked($this->salesOrder, fn (): Order => $this->clientOrder());
            $erp = CustomerPoErpCatalogs::for($this->salesOrder->app, $this->salesOrder->company);
        } catch (Throwable $e) {
            $this->recordFailure($e);

            throw $e;
        }

        if ($erp === null) {
            $this->expectNoQuote();
            new CreateInvoiceForSalesOrderAction($this->salesOrder)->execute();

            return $order;
        }

        try {
            $quote = $erp->pushQuote($order, $this->customer());
        } catch (Throwable $e) {
            $this->markFailed($e, [CustomerPoQuoteStatusEnum::SENT]);

            throw $e;
        }

        $this->recordQuote(CustomerPoQuoteStatusEnum::SENT, ['number' => $quote]);

        return $order;
    }

    /**
     * For a failure that is not the ERP's refusal: the order could not be made, or the job ran out of tries or
     * time. Only an order still waiting for its quote is marked; one already quoted, or expecting none, is left.
     */
    public function recordFailure(Throwable $e): void
    {
        $this->markFailed($e, [CustomerPoQuoteStatusEnum::SENT, null]);
    }

    /**
     * Checked on the locked row: another run (a retry, "Send again") may have sent the quote since this copy
     * was read, and marking from the copy would replace the quote's number with the error.
     *
     * @param list<CustomerPoQuoteStatusEnum|null> $settled the statuses a failure leaves alone
     */
    private function markFailed(Throwable $e, array $settled): void
    {
        $this->withRowLocked($this->salesOrder, function () use ($e, $settled): void {
            if (! in_array($this->salesOrder->erp_quote_status, $settled, true)) {
                $this->recordQuote(CustomerPoQuoteStatusEnum::FAILED, ['error' => $this->reasonFor($e)]);
            }
        });
    }

    /**
     * The error is shown on the order's screen and in the owner's mail: only a message written for a person is
     * quoted, never an exception's own (SQL, a host name, a provider's reply).
     */
    public function reasonFor(Throwable $e): string
    {
        return $e instanceof ValidationException ? $e->getMessage() : self::FAILED_ON_OUR_SIDE;
    }

    /**
     * An order confirmed while its seller still had an ERP was marked as waiting for a quote. With the ERP gone
     * nothing will ever answer, and it would show a quote on its way for good.
     */
    private function expectNoQuote(): void
    {
        if ($this->salesOrder->erp_quote_status === null) {
            return;
        }

        $this->salesOrder->erp_quote_status = null;
        $this->salesOrder->saveOrFail();
    }

    /**
     * The status goes on the order's own column, where a list filters on it; the detail stays in a custom field.
     *
     * @param array<string, string> $outcome the quote's number, or the error the ERP refused it with
     */
    private function recordQuote(CustomerPoQuoteStatusEnum $status, array $outcome): void
    {
        $this->salesOrder->set(self::QUOTE_FIELD, [...$outcome, 'at' => Carbon::now()->toIso8601String()]);
        $this->salesOrder->erp_quote_status = $status;
        $this->salesOrder->saveOrFail();
    }

    private function clientOrder(): Order
    {
        $salesOrder = $this->salesOrder;

        if (! $salesOrder->becomesAnOrder()) {
            throw new ValidationException(
                "Sales order {$salesOrder->order_number} came from neither a customer PO nor an accepted quote."
            );
        }

        if ($salesOrder->order_id !== null) {
            return Order::getById($salesOrder->order_id, $salesOrder->app);
        }

        if (! in_array($salesOrder->document_status, self::CONFIRMED_STATUSES, true)) {
            throw new ValidationException("Sales order {$salesOrder->order_number} is not confirmed yet.");
        }

        $company = $this->orderCompany();
        $order = $this->orderAlreadyMade($company) ?? $this->createOrder($company);
        $salesOrder->order_id = $order->getId();
        $salesOrder->saveOrFail();

        return $order;
    }

    /**
     * The order and the link are written on two databases: an order made by a run that died before the link was
     * saved is found by the sales order it names, not made twice.
     */
    private function orderAlreadyMade(Companies $company): ?Order
    {
        /** @var Order|null $order */
        $order = Order::query()
            ->where('apps_id', $this->salesOrder->apps_id)
            ->where('companies_id', $company->getId())
            ->withJsonMetadata()
            ->where('metadata->customer_po->sales_order_id', $this->salesOrder->getId())
            ->where('metadata->customer_po->seller_companies_id', (int) $this->salesOrder->companies_id)
            ->first();

        return $order;
    }

    private function createOrder(Companies $company): Order
    {
        $salesOrder = $this->salesOrder;
        $app = $salesOrder->app;
        $user = $this->orderUser($company);
        $people = $this->orderPeople($company, $user);
        $currency = Currencies::getByCode($salesOrder->currency);
        $intake = $salesOrder->intakeRecord();

        $lines = $this->linesToOrder();
        $items = $lines->map(
            fn (SalesOrderLine $line): OrderItemData => new OrderItemData(
                app: $app,
                variant: $this->variantOf($line),
                name: $line->description,
                sku: (string) $line->sku,
                quantity: (float) $line->quantity,
                price: (float) $line->unit_price,
                tax: 0,
                discount: 0,
                currency: $currency,
                metadata: [
                    'warehouses_id' => $line->match['warehouses_id'] ?? null,
                    'customer_po_line' => ['position' => $line->match['position'] ?? null],
                ],
            )
        )->all();

        if ($items === []) {
            throw new ValidationException("Sales order {$salesOrder->order_number} has no lines to order.");
        }

        $region = new RegionResolutionService($app)->forCompany($company)
            ?? Regions::getDefault($company, $app)
            ?? Regions::getDefault($salesOrder->company, $app);

        return new CreateOrderAction(new OrderData(
            app: $app,
            region: $region,
            company: $company,
            people: $people,
            user: $user,
            token: IlluminateStr::random(32),
            orderNumber: '',
            shippingAddress: null,
            billingAddress: null,
            total: (float) $lines->sum('line_total'),
            taxes: 0,
            totalDiscount: 0,
            totalShipping: 0,
            status: OrderStatusEnum::COMPLETED->value,
            checkoutToken: '',
            currency: $currency,
            items: new DataCollection(OrderItemData::class, $items),
            email: $this->hasPortal() ? $user->email : $this->emailOf($people, $user),
            metadata: [
                'poNumber' => $this->customersPoNumber(),
                'customer_po' => [
                    'sales_order_id' => $salesOrder->getId(),
                    'seller_companies_id' => $salesOrder->companies_id,
                    'ship_to' => $intake['ship_to'] ?? [],
                ],
            ],
            customerNote: Str::trimToNull($salesOrder->notes),
            fulfillmentStatus: OrderStatusEnum::PENDING->value,
            paymentGatewayName: ['manual'],
            paymentStatus: 'unpaid',
        ))->disableWorkflow()->execute();
    }

    /**
     * An order carries goods. A PO's lines are all products, and one that names none stops the order
     * (variantOf). A quote can also sell services: those stay on the sales order and its invoice, and only the
     * lines that name a product are ordered.
     *
     * @return Collection<int, SalesOrderLine>
     */
    private function linesToOrder(): Collection
    {
        $lines = $this->salesOrder->lines()->orderBy('line_number')->get();

        return $this->salesOrder->po_source === PoSourceEnum::ACCEPTED_QUOTE
            ? $lines->filter(static fn (SalesOrderLine $line): bool => $line->inventory_variant_id !== null)->values()
            : $lines;
    }

    /**
     * The variant the intake matched; a line edited on the sales order since then is found again by its SKU in
     * the seller's catalog. A line that names no product of the seller stops the order.
     */
    private function variantOf(SalesOrderLine $line): Variants
    {
        $query = Variants::query()
            ->fromApp($this->salesOrder->app)
            ->fromCompany($this->salesOrder->company)
            ->notDeleted();

        $variant = $line->inventory_variant_id !== null
            ? (clone $query)->whereKey($line->inventory_variant_id)->first()
            : ($line->sku !== null ? (clone $query)->where('sku', $line->sku)->first() : null);

        return $variant ?? throw new ValidationException(
            "Line {$line->line_number} ({$line->description}) is not a product of the catalog."
        );
    }

    private function emailOf(People $people, Users $user): string
    {
        return (string) ($people->getEmails()->first()?->value ?? $user->email);
    }

    /**
     * Only a number the customer gave: ours, or our quote's, is never passed on as their PO number.
     */
    private function customersPoNumber(): ?string
    {
        $salesOrder = $this->salesOrder;
        $ours = $salesOrder->carriesOurPoNumber() || $salesOrder->po_source === PoSourceEnum::ACCEPTED_QUOTE;

        return $ours ? null : $salesOrder->customer_po_number;
    }

    private function customer(): Organization
    {
        return $this->salesOrder->customer
            ?? throw new ValidationException("Sales order {$this->salesOrder->order_number} has no customer.");
    }

    private function hasPortal(): bool
    {
        return $this->customer()->linkedCompany !== null;
    }

    private function orderCompany(): Companies
    {
        return $this->customer()->linkedCompany ?? $this->salesOrder->company;
    }

    private function senderEmail(): ?string
    {
        return Str::trimToNull($this->salesOrder->intakeRecord()['sender_email'] ?? null);
    }

    /**
     * Whoever sent the PO, when they are a user of the company the order lives in; otherwise its owner. On a
     * portal the order is theirs and the order email goes to them.
     */
    private function orderUser(Companies $company): Users
    {
        $email = $this->senderEmail();
        $sender = $email === null ? null : Users::query()->where('email', $email)->where('is_deleted', 0)->first();

        if ($sender?->isMemberOf($company)) {
            return $sender;
        }

        return $company->user ?? throw new ValidationException(
            "{$company->name} has no owner to place the order for."
        );
    }

    /**
     * On a portal the order is the ordering user's. On the seller's own company it is the customer's: the person
     * the quote was for, whoever sent the PO when the seller has them on file, else a person of the customer's
     * organization.
     */
    private function orderPeople(Companies $company, Users $user): People
    {
        $email = $this->senderEmail();
        $contact = $this->hasPortal() ? null : (
            $this->salesOrder->quote?->contact
            ?? ($email !== null ? PeoplesRepository::getByEmail($email, $company, $this->salesOrder->app) : null)
            ?? $this->customer()->peoples()->first()
        );

        return $contact
            ?? PeoplesRepository::getByEmail($user->email, $company, $this->salesOrder->app)
            ?? new CreatePeopleFromUserAction($this->salesOrder->app, $company->defaultBranch, $user)->execute();
    }
}
