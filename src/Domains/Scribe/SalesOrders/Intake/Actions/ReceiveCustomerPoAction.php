<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions;

use Baka\Support\DateHelper;
use Baka\Support\Str;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Regions\Models\Regions;
use Kanvas\Scribe\SalesOrders\Actions\RegisterCustomerPoAction;
use Kanvas\Scribe\SalesOrders\DataTransferObject\SalesOrder as SalesOrderData;
use Kanvas\Scribe\SalesOrders\Enums\PoSourceEnum;
use Kanvas\Scribe\SalesOrders\Intake\Contracts\ErpCatalog;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoIntakeResult;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoSubmission;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\MatchedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPo;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoConfigurationEnum;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoClientResolver;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoErpCatalogs;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoLineMatcher;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoParser;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Services\SalesOrderValidityService;
use Throwable;

/**
 * A customer's PO becomes the seller's sales order for it (`po_source = customer_po`), whichever door it came
 * in through: the PO mailbox, or a person handing it to an agent. Parsed, the client found, every line matched
 * against the catalog and priced for that client, and the review written from the match, so Scribe's own
 * confirmation gate is what stands between the PO and the client's order. Nothing reaches the client or the ERP
 * here: confirming the sales order does that (CreateClientOrderFromSalesOrderAction).
 *
 * A file holding several purchase orders makes one sales order each.
 *
 * Once the PO is read and the client known, the sales order is always made, unmatched lines included: they are
 * open differences a person settles. What cannot be read, or whose client is unknown, comes back as
 * needs-attention with the reason, for the caller to flag.
 */
class ReceiveCustomerPoAction
{
    public const string INTAKE_FIELD = 'customer_po_intake';
    public const string CONTENT_HASH_FIELD = 'customer_po_sha256';
    public const string FILE_FIELD = 'customer_po';

    public function __construct(
        protected readonly CustomerPoSubmission $submission,
    ) {
    }

    public function execute(): CustomerPoIntakeResult
    {
        $hash = $this->contentHash();
        $result = $this->receive($hash);

        $waits = array_any(
            $result->all(),
            static fn (CustomerPoIntakeResult $each): bool => $each->outcome === CustomerPoIntakeResult::NEEDS_ATTENTION
        );

        if ($result->salesOrder !== null && ! $waits) {
            $this->settleWaiting($result, $hash);
        }

        return $result;
    }

    /**
     * Best-effort: the sales order is made, and a list that failed to update must not be reported back as a PO
     * that could not be received.
     */
    private function settleWaiting(CustomerPoIntakeResult $result, ?string $hash): void
    {
        try {
            new SettleWaitingCustomerPoAction(
                $result,
                $hash,
                $this->submission->file,
                $this->submission->submittedBy
            )->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function receive(?string $hash): CustomerPoIntakeResult
    {
        $received = $hash !== null ? $this->receivedWithHash($hash) : [];

        if ($received !== []) {
            return CustomerPoIntakeResult::duplicate($received[0])
                ->withOthers(array_map(CustomerPoIntakeResult::duplicate(...), array_slice($received, 1)));
        }

        $parsed = $this->parse();

        if ($parsed === null) {
            return CustomerPoIntakeResult::needsAttention(['There is no PO file or text to read.']);
        }

        $orders = [$parsed, ...$parsed->others];
        $number = $this->submission->clientPoNumber;
        $numbers = array_filter(array_column($orders, 'poNumber'));

        if (count($orders) > 1 && $number !== null && ! in_array($number, $numbers, true)) {
            $held = implode(', ', $numbers) ?: 'none';

            return CustomerPoIntakeResult::needsAttention(
                ["The file has no PO {$number}. Its PO numbers are: {$held}."],
                $parsed,
            );
        }

        $keys = ParsedCustomerPo::keysInFile($orders);
        $unmade = $this->unmade($orders, $keys, $hash);

        $results = array_map(
            fn (ParsedCustomerPo $po, string $key): CustomerPoIntakeResult => $this->receiveOne(
                $po,
                $this->submission->clientFor($po, $orders, $unmade),
                $hash,
                ['orders_in_file' => count($orders), 'po_in_file' => $key]
            ),
            $orders,
            $keys
        );

        return $results[0]->withOthers(array_slice($results, 1));
    }

    private static function poInFile(SalesOrder $order): ?string
    {
        return $order->intakeRecord()['po_in_file'] ?? null;
    }

    /**
     * @param list<ParsedCustomerPo> $orders
     * @param list<string> $keys
     * @return list<ParsedCustomerPo>
     */
    private function unmade(array $orders, array $keys, ?string $hash): array
    {
        $made = $hash === null ? [] : self::standingWithHash($this->submission->seller, $hash)
            ->map(self::poInFile(...))
            ->all();

        return array_values(array_filter(
            $orders,
            static fn (int $position): bool => ! in_array($keys[$position], $made, true),
            ARRAY_FILTER_USE_KEY
        ));
    }

    /**
     * One PO of several that fails is an answer, so the others are still received.
     *
     * @param array{orders_in_file: int, po_in_file: string} $place
     */
    private function receiveOne(
        ParsedCustomerPo $parsed,
        ?Organization $named,
        ?string $hash,
        array $place
    ): CustomerPoIntakeResult {
        try {
            return $this->receiveOrder(
                $parsed,
                $named,
                $hash,
                $place
            );
        } catch (Throwable $e) {
            // A file of one PO fails as a whole, for the caller to report or retry.
            if ($place['orders_in_file'] === 1) {
                throw $e;
            }

            report($e);

            return CustomerPoIntakeResult::failed($e, $parsed);
        }
    }

    /**
     * @param array{orders_in_file: int, po_in_file: string} $place
     */
    private function receiveOrder(
        ParsedCustomerPo $parsed,
        ?Organization $named,
        ?string $hash,
        array $place
    ): CustomerPoIntakeResult {
        // Before any client is picked: a client named for one PO of the file is not the others' client.
        $made = $hash === null
            ? null
            : self::standingWithHash($this->submission->seller, $hash)->first(
                static fn (SalesOrder $order): bool => self::poInFile($order) === $place['po_in_file']
            );

        if ($made !== null) {
            return CustomerPoIntakeResult::duplicate($made, $parsed);
        }

        if (! $parsed->isParsed() && ! $parsed->needsReadingCheck) {
            return CustomerPoIntakeResult::needsAttention($parsed->warnings, $parsed);
        }

        $app = $this->submission->app;
        $seller = $this->submission->seller;
        $resolver = new CustomerPoClientResolver($app, $seller);
        $customer = $named ?? $resolver->resolve($parsed, $this->submission->senderEmail);

        if ($customer === null) {
            $printed = $parsed->buyerName ?? 'no name on the PO';
            $which = $place['orders_in_file'] > 1 && $parsed->poNumber !== null
                ? "PO {$parsed->poNumber}"
                : 'this PO';
            $similar = $resolver->similarNames($parsed);
            $suggestion = $similar === [] ? '' : ' Similar customers: ' . implode(', ', $similar) . '.';
            $sender = $this->submission->senderEmail === null
                ? ''
                : " No single customer matches the sender's email {$this->submission->senderEmail}.";

            $oneByOne = $this->submission->client === null
                ? ''
                : ' The file holds several POs, so name the PO number along with its client. POs that share a '
                    . 'number are registered by hand.';

            return CustomerPoIntakeResult::needsAttention(
                ["Could not tell which client {$which} is from ({$printed}).{$sender}{$suggestion} "
                    . "Which client is it?{$oneByOne}"],
                $parsed,
            );
        }

        $registered = $parsed->poNumber !== null
            ? SalesOrder::registeredFor(
                $app,
                $seller,
                $customer,
                $parsed->poNumber
            )
            : null;

        if ($registered !== null) {
            return CustomerPoIntakeResult::duplicate($registered, $parsed);
        }

        $erp = CustomerPoErpCatalogs::for($app, $seller);
        $this->refreshPricesIfStale($erp, $customer);

        $lines = new CustomerPoLineMatcher($app, $seller, $erp)
            ->match($parsed->lines, $customer, $this->submission->submittedBy);

        $salesOrder = $this->register($parsed, $customer, $lines);
        $salesOrder->review = new CustomerPoReviewService()->review(
            $lines,
            pricesVerified: $this->pricesAreTheClients($erp, $customer),
            readingDoubts: $parsed->needsReadingCheck ? $parsed->warnings : [],
        );
        $salesOrder->reviewed_at = Carbon::now();
        $salesOrder->intake_source = $this->submission->source;
        $salesOrder->signature_checklist = [
            SalesOrderValidityService::AUTHORIZED_SIGNER => $resolver->sentByClient(
                $customer,
                $this->submission->senderEmail
            ),
        ];
        $salesOrder->saveOrFail();

        $this->fileIntake(
            $salesOrder,
            $parsed,
            $lines,
            $hash,
            $place
        );

        return CustomerPoIntakeResult::created($salesOrder, $parsed);
    }

    /**
     * What the review, the client order and a later notice need to know about how the PO came in, and the file.
     *
     * @param list<MatchedCustomerPoLine> $lines
     * @param array{orders_in_file: int, po_in_file: string} $place
     */
    private function fileIntake(
        SalesOrder $salesOrder,
        ParsedCustomerPo $parsed,
        array $lines,
        ?string $hash,
        array $place
    ): void {
        $salesOrder->set(self::INTAKE_FIELD, [
            'source' => $this->submission->source,
            'source_reference' => $this->submission->sourceReference,
            'sender_email' => $this->submission->senderEmail,
            'format' => $parsed->format,
            'layout_id' => $parsed->layoutId,
            'warnings' => $parsed->warnings,
            'ship_to' => $parsed->shipTo,
            'po_number_from_system' => $parsed->poNumber === null,
            ...$place,
            'notify_users_id' => ($this->submission->notify ?? $this->submission->submittedBy)->getId(),
            'unreadable_lines' => array_values(array_map(
                fn (MatchedCustomerPoLine $line): array => $line->toMatch(),
                array_filter($lines, fn (MatchedCustomerPoLine $line): bool => ! $line->line->readable),
            )),
        ]);

        if ($hash !== null) {
            $salesOrder->set(self::CONTENT_HASH_FIELD, $hash);
        }

        if ($this->submission->file !== null) {
            $salesOrder->addFile($this->submission->file, self::FILE_FIELD);
        }
    }

    private function parse(): ?ParsedCustomerPo
    {
        $submission = $this->submission;
        $parser = new CustomerPoParser($submission->app, $submission->seller, $submission->submittedBy);

        return match (true) {
            $submission->extracted !== null => $parser->parseExtraction($submission->extracted),
            $submission->fileBytes !== null => $parser->parseBytes(
                $submission->fileBytes,
                $submission->client,
                $submission->notes,
                $submission->columnMap
            ),
            $submission->file !== null => $parser->parseFile(
                $submission->file,
                $submission->client,
                $submission->notes,
                $submission->columnMap
            ),
            trim((string) $submission->text) !== '' => $parser->parseText(
                (string) $submission->text,
                $submission->notes
            ),
            default => null,
        };
    }

    /**
     * Unreadable lines (no quantity above zero) are not lines: the review holds them as differences until a person says
     * what they are.
     *
     * @param list<MatchedCustomerPoLine> $lines
     */
    private function register(ParsedCustomerPo $parsed, Organization $customer, array $lines): SalesOrder
    {
        $region = Regions::getDefault($this->submission->seller, $this->submission->app);
        $currency = $region?->currency ?? Currencies::getBaseCurrency();
        $orderLines = array_values(array_map(
            fn (MatchedCustomerPoLine $line) => $line->toSalesOrderLine(),
            array_filter($lines, fn (MatchedCustomerPoLine $line): bool => $line->line->readable),
        ));

        return new RegisterCustomerPoAction(
            new SalesOrderData(
                app: $this->submission->app,
                company: $this->submission->seller,
                user: $this->submission->submittedBy,
                customer: $customer,
                po_source: PoSourceEnum::CUSTOMER_PO,
                currency: (string) $currency->code,
                lines: $orderLines,
                customer_po_number: $parsed->poNumber,
                customer_po_date: DateHelper::tryParseCarbon($parsed->poDate)?->startOfDay(),
                notes: $this->notes($parsed),
            ),
            referenceFromSystem: true,
        )->execute();
    }

    /**
     * A customer with no portal company has no price list of its own: the catalog price is its price, and there
     * is nothing to verify against the ERP.
     */
    private function pricesAreTheClients(?ErpCatalog $erp, Organization $customer): bool
    {
        $client = $customer->linkedCompany;

        return $erp === null || $client === null || $erp->isClientLinked($client);
    }

    /**
     * The client's channel is kept current by the ERP's customer sync; it is only refreshed here when that sync
     * is older than the app allows (48 h by default), so most POs cost no ERP call.
     */
    private function refreshPricesIfStale(?ErpCatalog $erp, Organization $customer): void
    {
        $client = $customer->linkedCompany;

        if ($erp === null || $client === null || ! $erp->isClientLinked($client)) {
            return;
        }

        $syncedAt = $erp->pricesSyncedAt($client);
        $maxAgeHours = CustomerPoConfigurationEnum::PRICE_MAX_AGE_HOURS->intFor($this->submission->app);

        if ($syncedAt !== null && $syncedAt->greaterThan(Carbon::now()->subHours($maxAgeHours))) {
            return;
        }

        try {
            $erp->refreshClientPrices($client);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The same file (or the same text) handed in twice, by the inbox or by a person, is the PO already received:
     * a PO with no number of its own has nothing else to be recognised by.
     */
    private function contentHash(): ?string
    {
        $submission = $this->submission;

        if ($submission->contentHash !== null) {
            return $submission->contentHash;
        }

        $content = match (true) {
            $submission->fileBytes !== null => $submission->fileBytes,
            $submission->file !== null => FilesystemServices::readBytes($submission->file),
            default => preg_replace('/\s+/', ' ', trim((string) $submission->text)),
        };

        return $content === null || $content === '' ? null : hash('sha256', $content);
    }

    /**
     * A file of several POs with one of its orders rejected is read again, and only that one is made.
     */
    public static function lacksOrders(Companies $seller, string $hash): bool
    {
        return ! self::holdsEveryOrder(self::standingWithHash($seller, $hash));
    }

    /**
     * Once an order is cancelled and the PO received again, two orders carry the file's hash: the answer is the
     * one that still stands, never whichever comes first.
     *
     * @return list<SalesOrder>
     */
    private function receivedWithHash(string $hash): array
    {
        $standing = self::standingWithHash($this->submission->seller, $hash);

        return self::holdsEveryOrder($standing) ? array_values($standing->all()) : [];
    }

    /**
     * @param Collection<int, SalesOrder> $standing
     */
    private static function holdsEveryOrder(Collection $standing): bool
    {
        // Two receipts at once can register one PO twice, which is still one PO of the file.
        $held = $standing
            ->map(static fn (SalesOrder $order): string|int => self::poInFile($order) ?? $order->getId())
            ->unique()
            ->count();

        return $held >= (int) ($standing->first()?->intakeRecord()['orders_in_file'] ?? 0);
    }

    /**
     * @return Collection<int, SalesOrder>
     */
    public static function standingWithHash(Companies $seller, string $hash): Collection
    {
        /** @var Collection<int, SalesOrder> $salesOrders */
        $salesOrders = SalesOrder::getByCustomFieldBuilderTransactionSafe(self::CONTENT_HASH_FIELD, $hash, $seller)
            ->standing()
            ->get();

        return $salesOrders;
    }

    private function notes(ParsedCustomerPo $parsed): ?string
    {
        $text = $this->submission->isFile() || $this->submission->extracted !== null
            ? null
            : 'PO as written:' . "\n" . trim((string) $this->submission->text);

        return Str::trimToNull(implode("\n\n", array_filter([$parsed->notes, $this->submission->notes, $text])));
    }
}
