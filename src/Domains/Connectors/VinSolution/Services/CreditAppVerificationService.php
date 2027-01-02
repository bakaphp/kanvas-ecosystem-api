<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Services;

use Baka\Support\Str;
use Illuminate\Support\Facades\Log;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Leads\Contact;
use Kanvas\Connectors\VinSolution\Support\CreditAppMapper as Mapper;
use Throwable;

final class CreditAppVerificationService
{
    private const array SAFE_VALUES = [
        'HousingType' => [Mapper::OWNER, Mapper::RENT, Mapper::FAMILY, Mapper::OTHER],
        'EmploymentStatusType' => [
            Mapper::EMPLOYED, Mapper::MILITARY, Mapper::RETIRED, Mapper::UNEMPLOYED, Mapper::OTHER,
        ],
    ];

    public private(set) array $result = ['status' => 'disabled'];

    public function __construct(private Companies $company, private bool $coBuyer = false)
    {
    }

    /** @param callable(): Contact $read */
    public function verify(Contact $submitted, array $response, callable $read): void
    {
        try {
            if (! ConfigurationEnum::verifyCreditAppSync($this->company)) {
                $this->result = ['status' => 'disabled'];

                return;
            }

            if ($submitted->id < 1) {
                $this->result = ['status' => 'skipped', 'reason' => 'missing_contact_id'];

                return;
            }

            $report = $response[0] ?? $response;
            $wrongReport = isset($report['ContactId']) && Contact::validId($report['ContactId']) !== $submitted->id;
            $reported = $wrongReport || ! is_array($report) ? [] : $this->reportedFields($report, $submitted->id);
            $persisted = rescue($read, report: false);
            $sameContact = $persisted?->id === $submitted->id;
            $this->result = $this->compare(
                $this->fields($submitted),
                $reported,
                $sameContact ? $this->fields($persisted) : null
            );
            if (! $sameContact) {
                $this->result['status'] = 'unavailable';
                $this->result['reason'] = $persisted === null ? 'verification_failed' : 'wrong_contact';
            }
            if ($wrongReport) {
                $this->result['putReason'] = 'wrong_contact';
                if ($this->result['status'] === 'verified') {
                    $this->result['status'] = 'incomplete';
                }
            }
        } catch (Throwable) {
            $this->result = ['status' => 'unavailable', 'reason' => 'verification_failed'];
        }

        $this->result['buyer'] = $this->coBuyer ? 'co_buyer' : 'buyer';
        if ($this->result['status'] !== 'verified') {
            // Even a logging outage must not cause a successful PUT to be replayed.
            rescue(fn () => Log::warning('VinSolutions Credit App verification', $this->result), report: false);
        }
    }

    private function reportedFields(array $contact, int $id): array
    {
        try {
            return $this->fields(new Contact(['ContactId' => $id] + $contact));
        } catch (Throwable) {
            // Empty, acknowledgement-only and partial responses still warrant a GET.
            return [];
        }
    }

    private function fields(Contact $contact): array
    {
        $personal = $contact->personalInformation;
        $values = [
            'HousingType' => $personal['HousingInformation']['HousingType'] ?? null,
            'EmploymentStatusType' => $personal['CurrentEmploymentInformation']['EmploymentStatusType'] ?? null,
        ];
        foreach ($contact->addresses as $address) {
            $type = $address['AddressType'] ?? null;
            if (! in_array($type, ['Primary', 'Previous'], true)) {
                continue;
            }

            // Conflicting rows of the same type cannot identify the submitted residence.
            $key = $type . 'County';
            $county = $address['County'] ?? null;
            $values[$key] = array_key_exists($key, $values) && $values[$key] !== $county ? false : $county;
        }

        return array_filter(array_map(
            static fn ($value) => is_string($value) ? Str::trimToNull($value) : $value,
            $values
        ), static fn ($value) => $value !== null);
    }

    private function comparison(string $expected, mixed $value, string $absent): string
    {
        return match ($value) {
            null => $absent,
            false => 'missing',
            $expected => 'match',
            default => 'mismatch',
        };
    }

    private function compare(array $sent, array $reported, ?array $persisted): array
    {
        $fields = [];
        foreach ($sent as $key => $expected) {
            if (! is_string($expected)) {
                $fields[$key] = ['status' => 'incomplete'];

                continue;
            }
            $put = $reported[$key] ?? null;
            $actual = $persisted[$key] ?? null;
            $putStatus = $this->comparison($expected, $put, 'not_reported');
            $getStatus = $persisted === null ? 'unavailable' : $this->comparison($expected, $actual, 'missing');
            $fields[$key] = [
                'putStatus' => $putStatus,
                'persistedStatus' => $getStatus,
                'status' => match (true) {
                    $putStatus === 'mismatch', $getStatus === 'mismatch' => 'mismatch',
                    $getStatus === 'unavailable' => 'unavailable',
                    $putStatus === 'missing', $getStatus === 'missing' => 'incomplete',
                    default => 'verified',
                },
            ];
            if (isset(self::SAFE_VALUES[$key])) {
                foreach (['sent' => $expected, 'put' => $put, 'persisted' => $actual] as $stage => $value) {
                    $fields[$key][$stage] = in_array($value, self::SAFE_VALUES[$key], true)
                        ? $value : ($value === null ? null : 'unknown');
                }
            }
        }

        $statuses = array_column($fields, 'status');
        $status = match (true) {
            in_array('mismatch', $statuses, true) => 'mismatch',
            ! $fields || in_array('incomplete', $statuses, true) => 'incomplete',
            default => 'verified',
        };

        return ['status' => $status, 'fields' => $fields];
    }
}
