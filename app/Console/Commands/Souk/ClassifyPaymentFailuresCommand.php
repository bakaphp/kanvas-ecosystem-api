<?php

declare(strict_types=1);

namespace App\Console\Commands\Souk;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Connectors\EchoPay\Exceptions\EchoPayException;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Payments\Concerns\LogsEchoPayFailures;
use Kanvas\Souk\Payments\Contracts\ClassifiesPaymentFailures;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;
use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Infrastructure\Processors\Portal\PortalFailureClassifier;
use Kanvas\Souk\Payments\Models\PaymentLogs;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\Souk\Payments\Support\PaymentFailureClassifierResolver;
use Throwable;

class ClassifyPaymentFailuresCommand extends Command
{
    use KanvasJobsTrait;
    use LogsEchoPayFailures;

    protected $signature = 'kanvas-souk:classify-payment-failures
        {--from= : First payment creation date, defaults to 30 days ago}
        {--to= : Last payment creation date, defaults to now}
        {--chunk=500 : Payments per chunk}
        {--dry-run : Print the counts without writing}
        {--reclassify : Also re-run rows stored as unclassified}
        {--reclassify-all : Re-run every log of the period, classified or not}';

    protected $description = 'Classify existing payment failure logs by source, step and reason';

    private const string INITIATED_EVENT = 'payment_initiated';

    private const string SETUP_FAILURE_EVENT = 'payment_error';

    private const string SETUP_STAGE = 'setup';

    private const string ENROLLMENT_STAGE = 'enrollment';

    private const string AUTH_SESSION_FIELD = 'auth_session_id';

    private PaymentFailureClassifierResolver $resolver;

    public function handle(): int
    {
        $this->resolver = new PaymentFailureClassifierResolver();

        $from = $this->option('from')
            ? Carbon::parse((string) $this->option('from'))->startOfDay()
            : now()->subDays(30);
        $to = $this->option('to')
            ? Carbon::parse((string) $this->option('to'))->endOfDay()
            : now();
        $dryRun = (bool) $this->option('dry-run');
        $counts = [];

        Payments::query()
            ->withoutGlobalScopes()
            ->whereBetween('created_at', [$from, $to])
            ->chunkById(
                max((int) $this->option('chunk'), 1),
                function (Collection $payments) use (&$counts, $dryRun): void {
                    $classified = $this->classifyChunk($payments);
                    $this->tally($counts, $classified);

                    if (! $dryRun) {
                        $this->persist($classified);
                    }

                    $this->tally($counts, $this->recoverSetupFailures($payments, $dryRun));
                }
            );

        $this->printCounts($counts, $dryRun);

        return self::SUCCESS;
    }

    private function classifyChunk(Collection $payments): array
    {
        $this->fillMissingProcessors($payments);
        $paymentsById = $payments->keyBy('id');
        $classified = [];

        foreach ($this->candidateLogs($paymentsById->keys()->all())->groupBy('payments_id') as $paymentId => $logs) {
            foreach ($logs as $log) {
                $classification = $this->classifyLog($paymentsById[$paymentId], $log);

                if ($classification !== null) {
                    $classified[$log->id] = $classification;
                }
            }
        }

        return $classified;
    }

    private function fillMissingProcessors(Collection $payments): void
    {
        $missing = $this->withoutProcessor($payments)->keyBy('id');

        if ($missing->isEmpty()) {
            return;
        }

        $this->fillProcessorsFromLogs($missing);
        $this->fillProcessorsFromPaymentMethods($this->withoutProcessor($missing));
    }

    private function withoutProcessor(Collection $payments): Collection
    {
        return $payments->filter(fn (Payments $payment) => Str::trimToNull($payment->processor) === null);
    }

    private function fillProcessorsFromLogs(Collection $missing): void
    {
        $logs = PaymentLogs::query()
            ->withoutGlobalScopes()
            ->whereIn('payments_id', $missing->pluck('id')->all())
            ->where('metadata', 'like', '%"processor"%')
            ->orderBy('id')
            ->get(['payments_id', 'metadata']);

        foreach ($logs as $log) {
            $processor = Str::trimmedStringOrNull($log->metadata['processor'] ?? null);

            if ($processor !== null) {
                $missing[$log->payments_id]->processor = $processor;
            }
        }
    }

    private function fillProcessorsFromPaymentMethods(Collection $missing): void
    {
        if ($missing->isEmpty()) {
            return;
        }

        $processors = PaymentMethods::query()
            ->withoutGlobalScopes()
            ->whereIn('id', $missing->pluck('payment_methods_id')->filter()->unique()->all())
            ->pluck('processor', 'id');

        foreach ($missing as $payment) {
            $payment->processor = $processors[$payment->payment_methods_id] ?? null;
        }
    }

    private function candidateLogs(array $paymentIds): Collection
    {
        $reclassify = (bool) $this->option('reclassify');
        $query = PaymentLogs::query()
            ->withoutGlobalScopes()
            ->whereIn('payments_id', $paymentIds);

        if (! $this->option('reclassify-all')) {
            $query->where(function ($query) use ($reclassify): void {
                $query->whereNull('failure_source');

                if ($reclassify) {
                    $query->orWhere('failure_reason', PaymentFailureReasonEnum::UNCLASSIFIED->value);
                }
            });
        }

        return $query->orderBy('id')->get();
    }

    private function classifyLog(Payments $payment, PaymentLogs $log): ?PaymentFailureClassification
    {
        $event = Str::trimToNull($log->event_type) ?? Str::trimToNull($log->status);

        if ($event === null || Str::trimToNull($payment->processor) === null) {
            return null;
        }

        $metadata = $this->withThreeDsFromPayment(
            is_array($log->metadata) ? $log->metadata : [],
            $payment,
            $event
        );

        return $this->classify(
            $payment,
            $event,
            [...$metadata, ClassifiesPaymentFailures::CLASSIFYING_LOG_ID_KEY => $log->id],
            $this->failureFromLog($log, $metadata, $payment)
        );
    }

    private function withThreeDsFromPayment(array $metadata, Payments $payment, string $event): array
    {
        $enrollment = is_array($payment->metadata) ? $payment->metadata['enrollment_data'] ?? null : null;
        $readsThreeDs = in_array($event, PortalFailureClassifier::AUTHENTICATION_EVENTS, true);

        if (! $readsThreeDs || isset($metadata['three_ds']) || ! is_array($enrollment)) {
            return $metadata;
        }

        return [...$metadata, 'three_ds' => $this->threeDsContext(response: $enrollment)];
    }

    private function classify(
        Payments $payment,
        string $event,
        array $context,
        ?PaymentFailure $failure
    ): ?PaymentFailureClassification {
        try {
            return $this->resolver->classifyEvent(
                $payment,
                $event,
                $context,
                $failure
            );
        } catch (Throwable $e) {
            report($e);

            return PaymentFailureClassification::unclassified();
        }
    }

    private function recoverSetupFailures(Collection $payments, bool $dryRun): array
    {
        $candidates = $payments->filter(fn (Payments $payment) => $this->isUnloggedSetupFailure($payment));

        if ($candidates->isEmpty()) {
            return [];
        }

        $alreadyLogged = PaymentLogs::query()
            ->withoutGlobalScopes()
            ->whereIn('payments_id', $candidates->pluck('id')->all())
            ->where('event_type', '<>', self::INITIATED_EVENT)
            ->distinct()
            ->pluck('payments_id')
            ->all();

        $unlogged = $candidates->reject(fn (Payments $payment) => in_array($payment->id, $alreadyLogged));
        $recovered = [];

        foreach ($unlogged as $payment) {
            $this->overwriteAppService($payment->app);
            $metadata = $payment->metadata;
            $failure = $this->setupFailure($metadata);
            $context = [
                'order_id' => $payment->payable_id,
                'amount' => $payment->amount,
                'stage' => $this->failedStage($payment),
                'error' => $failure->message,
                'echopay_error' => $metadata['echopay_error'] ?? null,
                'echopay_error_timestamp' => $metadata['echopay_error_timestamp'] ?? null,
            ];

            $classification = $this->classify(
                $payment,
                self::SETUP_FAILURE_EVENT,
                $context,
                $failure
            );

            if ($classification !== null) {
                $recovered[$payment->id] = $classification;
            }

            if (! $dryRun) {
                $payment->addLog(self::SETUP_FAILURE_EVENT, $context, $failure);
            }
        }

        return $recovered;
    }

    private function failedStage(Payments $payment): string
    {
        $setUp = Str::trimmedStringOrNull($payment->order?->get(self::AUTH_SESSION_FIELD)) !== null;

        return $setUp ? self::ENROLLMENT_STAGE : self::SETUP_STAGE;
    }

    private function isUnloggedSetupFailure(Payments $payment): bool
    {
        $metadata = is_array($payment->metadata) ? $payment->metadata : [];

        return $payment->status === PaymentStatusEnum::FAILED->value
            && Str::trimToNull($payment->processor) !== null
            && Str::trimmedStringOrNull($metadata['echopay_error_message'] ?? null) !== null
            && ! isset($metadata['enrollment_data']);
    }

    private function setupFailure(array $metadata): PaymentFailure
    {
        $gateway = new EchoPayException(
            message: (string) $metadata['echopay_error_message'],
            errorBody: is_array($metadata['echopay_error'] ?? null) ? $metadata['echopay_error'] : [],
        )->toPaymentFailure();

        return new PaymentFailure(
            code: $gateway->code,
            message: Str::trimmedStringOrNull($metadata['echopay_error_message']),
            processorResponseCode: $gateway->processorResponseCode,
            responseInsight: $gateway->responseInsight,
        );
    }

    private function failureFromLog(PaymentLogs $log, array $metadata, Payments $payment): ?PaymentFailure
    {
        $logCode = Str::trimToNull($log->error_code);
        $genericCode = $logCode === null || $logCode === class_basename(EchoPayException::class);
        $code = ($genericCode ? $this->gatewayReason($metadata, $payment) : null) ?? $logCode;
        $message = Str::trimToNull($log->error_message)
            ?? Str::trimmedStringOrNull($metadata['error_message'] ?? $metadata['error'] ?? null);
        $iso = Str::trimToNull($log->processor_response_code);

        if ($code === null && $message === null && $iso === null) {
            return null;
        }

        return new PaymentFailure(
            code: $code,
            message: $message,
            processorResponseCode: $iso,
            responseInsight: Str::trimToNull($log->response_insight),
        );
    }

    private function gatewayReason(array $metadata, Payments $payment): ?string
    {
        $paymentMetadata = is_array($payment->metadata) ? $payment->metadata : [];
        $beforeAuthentication = in_array($metadata['stage'] ?? null, [self::SETUP_STAGE, self::ENROLLMENT_STAGE], true);
        $body = $metadata['echopay_error']
            ?? $metadata['error_body']
            ?? ($beforeAuthentication ? $paymentMetadata['echopay_error'] ?? null : null);

        return is_array($body) ? Str::trimToNull(new EchoPayException(errorBody: $body)->getReason()) : null;
    }

    private function tally(array &$counts, array $classified): void
    {
        foreach ($classified as $classification) {
            $key = implode(' / ', [
                $classification->source->value,
                $classification->step?->value ?? '-',
                $classification->reason->value,
            ]);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
    }

    private function persist(array $classified): void
    {
        $idsByColumns = [];

        foreach ($classified as $logId => $classification) {
            $columns = $classification->toLogColumns();
            $idsByColumns[json_encode($columns)][] = $logId;
        }

        foreach ($idsByColumns as $encodedColumns => $ids) {
            DB::connection('commerce')
                ->table('payment_logs')
                ->whereIn('id', $ids)
                ->update(json_decode($encodedColumns, true));
        }
    }

    private function printCounts(array $counts, bool $dryRun): void
    {
        ksort($counts);
        $this->info($dryRun ? 'Dry run, nothing written.' : 'Classified rows written.');

        $this->table(
            ['source / step / reason', 'logs'],
            array_map(fn (string $key, int $count) => [$key, $count], array_keys($counts), $counts)
        );
    }
}
