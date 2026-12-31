<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Services;

use Baka\Support\Str;
use Illuminate\Support\Facades\Log;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\DataTransferObject\CreditApp;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Leads\Contact;
use Throwable;

final class CreditAppVerificationService
{
    private const array SAFE_VALUES = [
        'HousingType' => [CreditApp::HOUSING_TYPE_OWNER, 'Rent', 'Family', 'Other'],
        'EmploymentStatusType' => ['Employed', 'Active Military', 'Retired', 'Unemployed', 'Other'],
    ];

    public private(set) array $result = ['status' => 'disabled'];

    public function __construct(private Companies $company)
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

            $reported = $this->reportedFields($response, $submitted->id);
            $persisted = $read();
            $this->result = $persisted->id === $submitted->id
                ? $this->compare($this->fields($submitted), $reported, $this->fields($persisted))
                : ['status' => 'unavailable', 'reason' => 'wrong_contact'];
        } catch (Throwable) {
            $this->result = ['status' => 'unavailable', 'reason' => 'verification_failed'];
        }

        if ($this->result['status'] !== 'verified') {
            // Even a logging outage must not cause a successful PUT to be replayed.
            rescue(fn () => Log::warning('VinSolutions Credit App verification', [
                'contactId' => $submitted->id,
                ...$this->result,
            ]), report: false);
        }
    }

    private function reportedFields(array $response, int $id): array
    {
        try {
            $contact = Contact::fromApiResponse($response, $id);

            return $contact->id === $id ? $this->fields($contact) : [];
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
            $values[$key] = array_key_exists($key, $values) && $values[$key] !== $county ? null : $county;
        }

        return array_filter(array_map(
            static fn ($value) => is_string($value) ? Str::trimToNull($value) : null,
            $values
        ), 'is_string');
    }

    private function compare(array $sent, array $reported, array $persisted): array
    {
        $fields = [];
        foreach ($sent as $key => $expected) {
            $actual = $persisted[$key] ?? null;
            $fields[$key]['status'] = match ($actual) {
                null => 'incomplete',
                $expected => 'verified',
                default => 'mismatch',
            };

            // Counties are address data: report only the comparison, never the text.
            if (! isset(self::SAFE_VALUES[$key])) {
                $fields[$key]['putMatches'] = isset($reported[$key]) ? $reported[$key] === $expected : null;

                continue;
            }
            $sources = ['sent' => $expected, 'put' => $reported[$key] ?? null, 'persisted' => $actual];
            foreach ($sources as $source => $value) {
                $fields[$key][$source] = in_array($value, self::SAFE_VALUES[$key], true) ? $value : null;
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
