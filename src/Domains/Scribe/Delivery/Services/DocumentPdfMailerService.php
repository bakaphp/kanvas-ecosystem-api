<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Delivery\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Http\SafeUrlFetcher;
use Baka\Support\Str;
use Closure;
use Illuminate\Support\Facades\Mail;
use Kanvas\Apps\Support\SmtpRuntimeConfiguration;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Notifications\KanvasMailable;

/**
 * Emails a stored document PDF as an attachment through the company's own SMTP settings. A plain email, not a
 * tracked engagement: only for the documents that have no engagement page (a purchase order to a vendor, a
 * payment receipt).
 */
final class DocumentPdfMailerService
{
    /**
     * @param (Closure(string): string)|null $fetchPdf reads a stored file's bytes; the default fetches its URL
     */
    public function __construct(
        private readonly AppInterface $app,
        private readonly CompanyInterface $company,
        private readonly ?Closure $fetchPdf = null,
    ) {
    }

    /**
     * @param array<int, string> $recipients
     *
     * @return non-empty-list<string>
     */
    public static function validRecipients(array $recipients, string $document): array
    {
        $recipients = array_values(array_unique(array_filter(
            array_map(static fn (string $email): string => trim($email), $recipients),
            static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        )));

        if ($recipients === []) {
            throw new ValidationException("Give at least one valid email address to send the {$document} to.");
        }

        return $recipients;
    }

    /**
     * @param list<string> $recipients
     */
    public function send(
        array $recipients,
        string $subject,
        string $intro,
        Filesystem $pdf,
        ?string $note = null,
    ): void {
        $smtp = new SmtpRuntimeConfiguration($this->app, $this->company);
        $from = $smtp->getFromEmail();
        $note = Str::trimToNull($note);
        $bytes = $this->fetchPdf !== null ? ($this->fetchPdf)($pdf->url) : SafeUrlFetcher::fetch($pdf->url);

        $html = '<p>' . e($intro) . '</p>' . ($note === null ? '' : '<p>' . nl2br(e($note)) . '</p>');

        Mail::send(
            new KanvasMailable($smtp->loadSmtpSettings(), $html)
                ->from($from['address'], $from['name'])
                ->to($recipients)
                ->subject($subject)
                ->attachData($bytes, $pdf->name, ['mime' => 'application/pdf'])
        );
    }
}
