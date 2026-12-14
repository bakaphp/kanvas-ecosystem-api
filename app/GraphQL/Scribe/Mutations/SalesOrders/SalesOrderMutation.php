<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Mutations\SalesOrders;

use App\GraphQL\Concerns\ResolvesActingContext;
use App\GraphQL\Scribe\Concerns\ReadsLineChanges;
use Illuminate\Support\Carbon;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\SalesOrders\Actions\AcceptSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Actions\CancelSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Actions\CheckShippingDocumentsAction;
use Kanvas\Scribe\SalesOrders\Actions\CloseSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Actions\ConfirmDeliveryAction;
use Kanvas\Scribe\SalesOrders\Actions\ConfirmSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Actions\MarkDocumentsPackageSentAction;
use Kanvas\Scribe\SalesOrders\Actions\RecordShipmentAction;
use Kanvas\Scribe\SalesOrders\Actions\RegisterCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Actions\ReleaseDocumentsAction;
use Kanvas\Scribe\SalesOrders\Actions\ResolveSalesOrderDifferenceAction;
use Kanvas\Scribe\SalesOrders\Actions\ResolveSalesOrderDifferencesAction;
use Kanvas\Scribe\SalesOrders\Actions\ReturnSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Actions\ReviewSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Actions\UpdateSalesOrderAction;
use Kanvas\Scribe\SalesOrders\DataTransferObject\SalesOrder as SalesOrderData;
use Kanvas\Scribe\SalesOrders\Enums\DifferencePriceEnum;
use Kanvas\Scribe\SalesOrders\Enums\DifferenceSourceEnum;
use Kanvas\Scribe\SalesOrders\Intake\Actions\AdjustCustomerPoLinesAction;
use Kanvas\Scribe\SalesOrders\Intake\Actions\CreateClientOrderFromSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ResolveCustomerPoLineAction;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Models\SalesOrderShipment;

class SalesOrderMutation
{
    use ReadsLineChanges;
    use ResolvesActingContext;

    public function register(mixed $rootValue, array $request): SalesOrder
    {
        $ctx = $this->actingContext();

        return new RegisterCustomerPoAction(
            SalesOrderData::from(
                $ctx->app,
                $ctx->user,
                $ctx->company,
                $request['input']
            ),
        )->execute();
    }

    public function update(mixed $rootValue, array $request): SalesOrder
    {
        $ctx = $this->actingContext();
        $order = $this->order($request);

        return new UpdateSalesOrderAction(
            $order,
            SalesOrderData::forUpdate(
                $order,
                $ctx->app,
                $ctx->user,
                $ctx->company,
                $request['input']
            ),
        )->execute();
    }

    public function review(mixed $rootValue, array $request): SalesOrder
    {
        return new ReviewSalesOrderAction($this->order($request), $request['agreement'] ?? [])->execute();
    }

    public function resolveDifference(mixed $rootValue, array $request): SalesOrder
    {
        return new ResolveSalesOrderDifferenceAction(
            order: $this->order($request),
            key: (string) $request['key'],
            resolution: $request['resolution'] ?? null,
            source: $this->differenceSource($request),
            price: $this->differencePrice($request),
        )->execute();
    }

    public function resolveDifferences(mixed $rootValue, array $request): SalesOrder
    {
        return new ResolveSalesOrderDifferencesAction(
            order: $this->order($request),
            keys: $request['keys'] ?? [],
            resolution: $request['resolution'] ?? null,
            source: $this->differenceSource($request),
            price: $this->differencePrice($request),
        )->execute();
    }

    public function resolvePoLine(mixed $rootValue, array $request): SalesOrder
    {
        $ctx = $this->actingContext();

        return new ResolveCustomerPoLineAction(
            salesOrder: $this->order($request),
            position: (int) $request['line'],
            user: $ctx->user,
            variant: $this->catalogVariant($request, $ctx),
            unitsPerPack: $request['units_per_pack'] ?? null,
            quantity: $request['quantity'] ?? null,
            drop: (bool) ($request['drop'] ?? false),
        )->execute();
    }

    public function adjustPoLines(mixed $rootValue, array $request): SalesOrder
    {
        $ctx = $this->actingContext();

        return new AdjustCustomerPoLinesAction(
            salesOrder: $this->order($request),
            user: $ctx->user,
            changes: $this->customerPoLineChanges($request['operations'], $ctx),
            reason: $request['reason'] ?? null,
        )->execute();
    }

    public function resendPoQuote(mixed $rootValue, array $request): SalesOrder
    {
        $order = $this->order($request);
        new CreateClientOrderFromSalesOrderAction($order)->execute();

        return $order->fresh();
    }

    public function confirm(mixed $rootValue, array $request): SalesOrder
    {
        return new ConfirmSalesOrderAction($this->order($request), (bool) $request['feasibility_confirmed'])
            ->execute();
    }

    public function accept(mixed $rootValue, array $request): SalesOrder
    {
        return new AcceptSalesOrderAction(
            $this->order($request),
            Carbon::parse($request['etd']),
            Carbon::parse($request['eta']),
        )->execute();
    }

    public function returnToCommercial(mixed $rootValue, array $request): SalesOrder
    {
        return new ReturnSalesOrderAction($this->order($request), (string) $request['reason'])->execute();
    }

    public function cancel(mixed $rootValue, array $request): SalesOrder
    {
        return new CancelSalesOrderAction($this->order($request), $request['reason'] ?? null)->execute();
    }

    public function checkDocuments(mixed $rootValue, array $request): SalesOrder
    {
        $ctx = $this->actingContext();

        return new CheckShippingDocumentsAction(
            $this->order($request),
            Invoice::getByIdFromCompanyApp((int) $request['invoice_id'], $ctx->company, $ctx->app),
            $request['packing_list'],
            $request['bl_draft'],
        )->execute();
    }

    public function recordShipment(mixed $rootValue, array $request): SalesOrderShipment
    {
        return new RecordShipmentAction(
            order: $this->order($request),
            blNumber: (string) $request['bl_number'],
            blDate: Carbon::parse($request['bl_date']),
            user: $this->actingContext()->user,
            vessel: $request['vessel'] ?? null,
            containers: $request['containers'] ?? [],
            eta: isset($request['eta']) ? Carbon::parse($request['eta']) : null,
        )->execute();
    }

    public function markPackageSent(mixed $rootValue, array $request): SalesOrderShipment
    {
        return new MarkDocumentsPackageSentAction($this->order($request))->execute();
    }

    public function confirmDelivery(mixed $rootValue, array $request): SalesOrderShipment
    {
        return new ConfirmDeliveryAction(
            order: $this->order($request),
            deliveredOn: Carbon::parse($request['delivered_on']),
            podReference: (string) $request['pod_reference'],
            discrepancies: $request['discrepancies'] ?? null,
            damageReported: (bool) ($request['damage_reported'] ?? false),
        )->execute();
    }

    public function releaseDocuments(mixed $rootValue, array $request): SalesOrderShipment
    {
        return new ReleaseDocumentsAction($this->order($request))->execute();
    }

    public function close(mixed $rootValue, array $request): SalesOrder
    {
        return new CloseSalesOrderAction($this->order($request))->execute();
    }

    private function differenceSource(array $request): DifferenceSourceEnum
    {
        return DifferenceSourceEnum::from((string) ($request['source'] ?? DifferenceSourceEnum::REVIEW->value));
    }

    private function differencePrice(array $request): ?DifferencePriceEnum
    {
        return isset($request['price']) ? DifferencePriceEnum::from((string) $request['price']) : null;
    }

    private function order(array $request): SalesOrder
    {
        $ctx = $this->actingContext();

        return SalesOrder::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);
    }
}
