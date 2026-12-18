<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mercury\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Connectors\Mercury\Services\MercuryTransactionService;
use Kanvas\Connectors\Mercury\Traits\MercuryBankAccountTrait;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Scribe\Banking\Models\BankAccount;
use Kanvas\Scribe\Banking\Models\BankTransaction;
use Throwable;

/**
 * The source documents that turn "a $2,400 debit to a hosting provider" into an auditable expense.
 *
 * Attachment URLs are presigned with a ~12h expiry, so we fetch the bytes now. `addFileFromUrl` would store
 * the link and download nothing (size=0), pointing at a URL that dies before anyone clicks it.
 */
class PullMercuryReceiptsAction
{
    use MercuryBankAccountTrait;

    public function __construct(
        public readonly BankAccount $bankAccount,
    ) {
    }

    /**
     * @return int Number of receipt files stored.
     */
    public function execute(): int
    {
        $this->mercuryAccountId();

        $transactions = BankTransaction::query()
            ->fromApp($this->app())
            ->fromCompany($this->company())
            ->notDeleted()
            ->where('bank_account_id', $this->bankAccount->getId())
            ->where('source', 'mercury')
            ->get();

        $stored = 0;

        foreach ($transactions as $transaction) {
            $stored += $this->storeReceiptsFor($transaction);
        }

        return $stored;
    }

    private function storeReceiptsFor(BankTransaction $transaction): int
    {
        $attachments = (array) ($transaction->raw_payload['attachments'] ?? []);

        if ($attachments === [] || ($transaction->metadata['receipts_stored'] ?? false) === true) {
            return 0;
        }

        $filesystemService = new FilesystemServices($this->app());
        $owner = $this->owner();
        $stored = 0;
        $freshAttachments = null;

        foreach (array_values($attachments) as $index => $attachment) {
            $url = $this->attachmentUrl($attachment);

            // The stored link is the one signed when the transaction was pulled, 12h of life; Mercury signs
            // a new one on every read of the transaction.
            if ($url !== '' && self::presignedUrlExpired($url)) {
                $freshAttachments ??= $this->freshAttachments($transaction);
                $freshUrl = $this->attachmentUrl($freshAttachments[$index] ?? []);

                // With no new link, the stored one is still worth a try in its last minute.
                if ($freshUrl !== '') {
                    $url = $freshUrl;
                } elseif (self::presignedUrlExpired($url, marginSeconds: 0)) {
                    $url = '';
                }
            }

            if ($url === '') {
                continue;
            }

            try {
                $file = $filesystemService->uploadFileFromUrl($url, $owner);
                $transaction->addFile($file, 'receipt');
                $stored++;
            } catch (Throwable $e) {
                // One unreachable receipt must not sink the pull; only successes are marked, so the next run
                // retries it.
                report($e);

                continue;
            }
        }

        if ($stored > 0) {
            $metadata = $transaction->metadata ?? [];
            $metadata['receipts_stored'] = true;
            $metadata['receipts_count'] = $stored;
            $metadata['receipts_stored_at'] = Carbon::now()->toIso8601String();
            $transaction->metadata = $metadata;
            $transaction->save();
        }

        return $stored;
    }

    public static function presignedUrlExpired(string $url, ?Carbon $now = null, int $marginSeconds = 60): bool
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $signedAt = (string) ($query['X-Amz-Date'] ?? '');
        $lifetime = (int) ($query['X-Amz-Expires'] ?? 0);

        if ($signedAt === '' || $lifetime <= 0) {
            return false;
        }

        $signed = Carbon::createFromFormat('Ymd\\THis\\Z', $signedAt, 'UTC');

        return $signed instanceof Carbon
            && ($now ?? Carbon::now())->greaterThanOrEqualTo($signed->addSeconds($lifetime - $marginSeconds));
    }

    private function attachmentUrl(mixed $attachment): string
    {
        return (string) (((array) $attachment)['url'] ?? '');
    }

    /**
     * @return list<mixed>
     */
    private function freshAttachments(BankTransaction $transaction): array
    {
        if ($transaction->external_id === null) {
            return [];
        }

        try {
            $fresh = new MercuryTransactionService($this->app(), $this->company())
                ->find((string) $transaction->external_id);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return array_values((array) ($fresh?->raw['attachments'] ?? []));
    }
}
