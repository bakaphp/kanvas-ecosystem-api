<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\RequestedCalls\Contracts\CallSubject;
use Kanvas\Intelligence\Agents\RequestedCalls\Subjects\InvoiceCallSubject;
use Kanvas\Scribe\Invoices\Models\Invoice;

/**
 * The record a requested call is about, by type and id, from the requester's company and app.
 */
final class CallSubjects
{
    public const array TYPES = [InvoiceCallSubject::TYPE];

    /**
     * The subject a stored request was about, or null when it had none or the record is gone.
     *
     * @param array<string, mixed>|null $reference `{type, id}` as CallSubject::reference() gave it
     */
    public static function fromReference(?array $reference, Apps $app, Companies $company): ?CallSubject
    {
        if (! isset($reference['type'], $reference['id'])) {
            return null;
        }

        try {
            return self::find(
                (string) $reference['type'],
                (int) $reference['id'],
                $app,
                $company
            );
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * @throws ValidationException for an unknown type or a record the company doesn't have
     */
    public static function find(
        string $type,
        int $id,
        Apps $app,
        Companies $company
    ): CallSubject {
        try {
            return match ($type) {
                InvoiceCallSubject::TYPE => new InvoiceCallSubject(
                    Invoice::getByIdFromCompanyApp($id, $company, $app)
                ),
                default => throw new ValidationException(
                    "Calls can't be about a '{$type}'. Known subjects: " . implode(', ', self::TYPES) . '.'
                ),
            };
        } catch (ModelNotFoundException) {
            throw new ValidationException("There is no {$type} {$id} in this company.");
        }
    }
}
