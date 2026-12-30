<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Queries;

use Baka\Contracts\CompanyInterface;
use Baka\Support\DateHelper;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Enums\ConfigurationEnum;
use Kanvas\Souk\Orders\Actions\ExportOrderPaymentsAction;
use Kanvas\Souk\Orders\Actions\ExportPaymentsFinancialReportAction;
use Kanvas\Souk\Orders\Actions\GetOrderCommissionStatsAction;
use Kanvas\Souk\Orders\Actions\GetOrderPaymentStatsAction;
use Kanvas\Souk\Orders\Actions\GetOrderStatsAction;
use Kanvas\Souk\Orders\DataTransferObject\CommissionStats;
use Kanvas\Souk\Orders\DataTransferObject\PaymentsFinancialReport;
use Kanvas\Souk\Orders\Enums\OrderStatsExcludeModeEnum;
use Kanvas\Souk\Orders\Services\OrderProviderScopeService;
use Kanvas\Users\Models\Users;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class OrderStatsQuery
{
    public function getOrderStats(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo
    ): array {
        $app = app(Apps::class);
        $reportCompany = $this->resolveReportCompany($app);

        $input = $args['input'];
        $this->assertValidPeriod($input);
        $initialStates = $input['initialStates'] ?? [];
        $finalStates = $input['finalStates'] ?? [];
        $currentCountStates = $input['currentCountStates'] ?? [];
        $productTypeSlugs = $input['productTypeSlugs'] ?? [];
        $orderTypeNames = $input['orderTypeNames'] ?? [];
        $productId = isset($input['productId']) ? (int) $input['productId'] : null;
        $variantId = isset($input['variantId']) ? (int) $input['variantId'] : null;
        $date = $input['date'] ?? null;
        $startDate = $input['startDate'] ?? null;
        $endDate = $input['endDate'] ?? null;
        $timezone = $input['timezone'] ?? 'UTC';
        $baseDate = $input['baseDate'] ?? null;
        $groupBy = strtolower($input['groupBy'] ?? 'DAY');
        $providerCompanyIds = $this->resolveProviderCompanyIds($app, $input);
        $providers = $input['providers'] ?? [];
        $userEmail = $input['user_email'] ?? null;
        $excludeStates = $input['excludeStates'] ?? [];
        $excludeMode = OrderStatsExcludeModeEnum::from(strtolower($input['excludeMode'] ?? 'current'));

        $orderStats = new GetOrderStatsAction(
            app: $app,
            initialStates: $initialStates,
            finalStates: $finalStates,
            currentCountStates: $currentCountStates,
            productTypeSlugs: $productTypeSlugs,
            orderTypeNames: $orderTypeNames,
            productId: $productId,
            variantId: $variantId,
            providerCompanyIds: $providerCompanyIds,
            providers: $providers,
            userEmail: $userEmail,
            excludeStates: $excludeStates,
            excludeMode: $excludeMode,
            company: $reportCompany,
        )->execute(
            date: $date,
            startDate: $startDate,
            endDate: $endDate,
            baseDate: $baseDate,
            timezone: $timezone,
            groupBy: $groupBy,
        );

        return $orderStats;
    }

    public function getPaymentStats(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo
    ): array {
        $app = app(Apps::class);
        $reportCompany = $this->resolveReportCompany($app);

        $input = $args['input'];
        $this->assertValidPeriod($input);
        $paidStates = $input['paidStates'] ?? ['paid'];
        $variantId = $input['variantId'] ?? null;
        $productId = isset($input['productId']) ? (int) $input['productId'] : null;
        $productTypeSlugs = $input['productTypeSlugs'] ?? [];
        $orderTypeNames = $input['orderTypeNames'] ?? [];
        $providers = $input['providers'] ?? [];
        $date = $input['date'] ?? null;
        $startDate = $input['startDate'] ?? null;
        $endDate = $input['endDate'] ?? null;
        $timezone = $input['timezone'] ?? 'UTC';
        $baseDate = $input['baseDate'] ?? null;
        $groupPeriods = $input['groupPeriods'] ?? null;
        $periodBreakdown = $input['periodBreakdown'] ?? 'MONTH';
        $providerCompanyIds = $this->resolveProviderCompanyIds($app, $input);
        $userEmail = $input['user_email'] ?? null;
        $metadataFilter = $input['metadata'] ?? null;
        $reference = $input['reference'] ?? null;
        $orderNumber = $input['orderNumber'] ?? null;

        $orderStats = new GetOrderPaymentStatsAction(
            $app,
            $paidStates,
            $variantId,
            $productTypeSlugs,
            $orderTypeNames,
            $providers,
            $productId,
            $providerCompanyIds,
            $userEmail,
            $reference,
            $orderNumber,
            $metadataFilter,
            $reportCompany,
        )->execute(
            $date,
            $startDate,
            $endDate,
            $timezone,
            $groupPeriods,
            $periodBreakdown,
        );

        return $orderStats;
    }

    public function commissionStats(mixed $rootValue, array $request): CommissionStats
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $input = $request['input'];

        $providerCompanyIds = $this->resolveProviderCompanyIds($app, $input);

        $company = isset($input['company_id'])
            ? Companies::getByIdFromCompanyApp((int) $input['company_id'], $user->getCurrentCompany(), $app)
            : (! empty($providerCompanyIds) || $user->isAppOwner() ? null : $user->getCurrentCompany());

        return new GetOrderCommissionStatsAction(
            app: $app,
            company: $company,
            from: Carbon::parse($input['from']),
            to: Carbon::parse($input['to']),
            orderType: $input['order_type'] ?? null,
            providerCompanyIds: $providerCompanyIds,
        )->execute();
    }

    public function exportPayments(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo
    ): array {
        $app = app(Apps::class);
        $reportCompany = $this->resolveReportCompany($app);
        $input = $args['input'];
        $this->assertValidPeriod($input);

        /** @var Users $user */
        $user = auth()->user();

        return new ExportOrderPaymentsAction(
            app: $app,
            user: $user,
            paidStates: $input['paidStates'] ?? ['paid'],
            orderTypeNames: $input['orderTypeNames'] ?? [],
            timezone: $input['timezone'] ?? 'UTC',
            startDate: $input['startDate'] ?? null,
            endDate: $input['endDate'] ?? null,
            fieldMapper: isset($input['fieldMapper']) ? (array) $input['fieldMapper'] : null,
            language: $input['language'] ?? 'en',
            userEmail: $input['user_email'] ?? null,
            providerCompanyIds: $this->resolveProviderCompanyIds($app, $input),
            metadata: $args['metadata'] ?? [],
            includeSummary: $input['includeSummary'] ?? true,
            company: $reportCompany,
        )->execute();
    }

    public function exportFinancialReport(mixed $root, array $args): array
    {
        $app = app(Apps::class);
        $reportCompany = $this->resolveReportCompany($app);
        $this->assertValidPeriod($args['input']);
        $user = auth()->user();

        return new ExportPaymentsFinancialReportAction(
            PaymentsFinancialReport::from(
                $app,
                $user,
                $this->resolveProviderCompanyIds($app, $args['input']),
                $args['input'],
                $args['metadata'] ?? [],
                $reportCompany,
            ),
        )->execute();
    }

    /**
     * Without the provider model nothing narrows these reports, so a non-admin only reads their own company.
     * An admin reads the whole app unless ORDER_REPORTS_COMPANY_SCOPE is on.
     */
    private function resolveReportCompany(Apps $app): ?CompanyInterface
    {
        /** @var Users $user */
        $user = auth()->user();

        if ($app->get('B2B_MAIN_COMPANY_ID') !== null) {
            return null;
        }

        if ($user->isAdmin()) {
            return $app->get(ConfigurationEnum::ORDER_REPORTS_COMPANY_SCOPE->value) ? $user->getCurrentCompany() : null;
        }

        if (! $user->can('order-reports') || ! $this->worksForAppCompany($app, $user)) {
            throw new AuthorizationException('Only an admin can read the order reports of this app.');
        }

        return $user->getCurrentCompany();
    }

    private function worksForAppCompany(Apps $app, Users $user): bool
    {
        try {
            return $user->currentCompanyId() === $app->getAppCompany()->getId();
        } catch (ModelNotFoundException) {
            return false;
        }
    }

    private function assertValidPeriod(array $input): void
    {
        if (isset($input['timezone']) && DateHelper::validTimezone($input['timezone']) === null) {
            throw new ValidationException('The timezone is not valid.');
        }

        foreach (['date', 'startDate', 'endDate', 'baseDate'] as $field) {
            if (isset($input[$field]) && strtotime($input[$field]) === false) {
                throw new ValidationException("The {$field} is not a valid date.");
            }
        }
    }

    /**
     * @return array<int, int>
     */
    private function resolveProviderCompanyIds(Apps $app, array $input): array
    {
        /** @var Users $user */
        $user = auth()->user();

        return OrderProviderScopeService::resolve(
            app: $app,
            company: $user->getCurrentCompany(),
            isAppOwner: $user->isAppOwner(),
            requested: $input['provider_company_id'] ?? [],
        );
    }
}
