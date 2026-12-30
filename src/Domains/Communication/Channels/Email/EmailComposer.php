<?php

declare(strict_types=1);

namespace Kanvas\Communication\Channels\Email;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Communication\Messages\DataTransferObject\Attachment;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\EmailOptions;
use Kanvas\Communication\Messages\DataTransferObject\InboundTurn;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Notifications\Interfaces\EmailSignature;
use Kanvas\Notifications\Support\CompanyEmailSignature;
use Kanvas\Notifications\Support\MarkdownEmailRenderer;
use Kanvas\Notifications\Support\UserEmailSignature;
use Kanvas\Notifications\Templates\Blank;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Templates\Repositories\TemplatesRepository;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;
use Throwable;

/**
 * Turns a delivery's content into the email itself, the same for every email transport: the subject,
 * the company template the text sits in, the signature and the copies. A transport only decides how
 * the result leaves.
 */
final class EmailComposer
{
    /**
     * The template customer email has always gone out in, and what a named template a company never
     * got falls back to: a missing template must not lose the email.
     */
    public const string DEFAULT_TEMPLATE = 'first-time-agent-engagement';

    /**
     * What an agent's answer goes out in when it speaks from the company's address.
     */
    public const string REPLY_TEMPLATE = 'agent-email-response';

    /**
     * The global rows behind the two names above (apps_id 0), so an app or company without its own
     * never fails a send with "Template not found". Ensured by `communication:setup` and the seeder.
     */
    public const array GLOBAL_TEMPLATES = [
        self::DEFAULT_TEMPLATE => 'views/emails/communication/message.twig',
        self::REPLY_TEMPLATE => 'views/emails/communication/message.twig',
    ];

    public readonly EmailOptions $options;

    private ?EmailSignature $signature = null;

    private bool $signatureResolved = false;

    private ?Lead $lead = null;

    private bool $leadResolved = false;

    public function __construct(
        private readonly Delivery $delivery,
        private readonly Content $content
    ) {
        $this->options = $content->email ?? new EmailOptions();
    }

    /**
     * The caller's subject, else the thread the reply continues, else the company's name: a mail
     * without one is what spam filters are built for.
     */
    public function subject(): string
    {
        if ($this->content->subject !== null && $this->content->subject !== '') {
            return $this->content->subject;
        }

        $replied = $this->repliedMessage();
        $thread = $replied !== null ? InboundTurn::subjectOf($replied) : null;

        if ($thread !== null) {
            return preg_match('/^\s*re:/i', $thread) === 1 ? $thread : 'Re: ' . $thread;
        }

        return (string) $this->delivery->company->name;
    }

    public function repliedMessage(): ?Message
    {
        $messageId = $this->delivery->request?->reply_to_message_id;

        return $messageId !== null ? Message::query()->find($messageId) : null;
    }

    /**
     * The signature is built from the company's data (CompanyEmailSignature) for the named user, or
     * for the company's agents' signer when the email asks for the company's sign-off. A company that
     * keeps the lots map signs for the lot the lead's tags name; one without it signs from its own
     * address, phone and website. Only a company with neither falls to the signature the named user
     * saved for themselves, and to the built one again when they saved none.
     */
    public function signature(): ?EmailSignature
    {
        if ($this->signatureResolved) {
            return $this->signature;
        }

        $company = $this->delivery->company;
        $signer = match (true) {
            $this->options->signatureUserId !== null => Users::query()->find($this->options->signatureUserId),
            $this->options->companySignature => CompanyEmailSignature::agentSigner($company, $this->delivery->app),
            default => null,
        };

        $isBuiltFromCompany = CompanyEmailSignature::isConfiguredFor($company)
            || CompanyEmailSignature::hasOwnDataFor($company);
        $saved = $this->options->signatureUserId !== null && ! $isBuiltFromCompany
            ? UserEmailSignature::fromUser($signer, $company)
            : null;
        $this->signature = $saved ?? CompanyEmailSignature::for(
            $company,
            $signer,
            $this->lotTagSlugs($signer),
            // A person signs with their own phone; the agents' signer keeps the company's.
            signerPhoneFirst: $this->options->signatureUserId !== null
        );
        $this->signatureResolved = true;

        return $this->signature;
    }

    public function template(): string
    {
        $template = $this->options->template ?? self::DEFAULT_TEMPLATE;

        if ($template === self::DEFAULT_TEMPLATE) {
            return $template;
        }

        try {
            TemplatesRepository::getByName($template, $this->delivery->app, $this->delivery->company);
        } catch (ModelNotFoundException) {
            return self::DEFAULT_TEMPLATE;
        }

        return $template;
    }

    /**
     * The email as the notification the company's mail has always been: template, sender, copies,
     * signature and attachments set, ready for a mailer.
     */
    public function notification(): Blank
    {
        $lead = $this->lead();
        $people = $this->delivery->request?->people;
        $attachments = array_map(fn (Attachment $attachment): string => $attachment->url, $this->content->attachments);
        $signature = $this->signature();

        $notification = new Blank(
            $this->template(),
            [
                'content' => $this->textHtml(),
                'lead' => $lead,
                'people' => $people,
                // Over the text and the person, under the sender's own keys: a campaign's
                // per-recipient variables may restate the first, never the second.
                ...$this->options->templateData,
                'app' => $this->delivery->app,
                'company' => $this->delivery->company,
                // A built signature stands in for the sign-off the template carries.
                'signature' => $this->options->companySignature && ! $signature instanceof CompanyEmailSignature,
            ],
            ['mail'],
            $lead ?? $people ?? $this->delivery->company,
            $attachments !== [] ? $attachments : null
        );

        if ($lead?->user !== null) {
            $notification->setFromUser($lead->user);
        }

        $notification->setSubject($this->subject());
        $notification->setUserSignature($signature);
        $notification->setCc($this->options->cc);

        if ($this->options->important) {
            $notification->setImportant();
        }

        return $notification;
    }

    /**
     * notification() with its body rendered once here, so a missing or broken template throws before
     * anything is handed to a mailer.
     *
     * @throws EmailNotComposedException
     */
    public function renderedNotification(): Blank
    {
        $notification = $this->notification();
        self::rendered(static fn (): string => $notification->getEmailContent());

        return $notification;
    }

    /**
     * The finished HTML, for a transport that posts the body to a send API instead of handing a
     * notification to a mailer. With no template named the mail reads as a person wrote it: the
     * text and the signature, nothing around them.
     */
    public function html(): string
    {
        if ($this->options->template === null) {
            return $this->textHtml() . ($this->signature()?->toHtml() ?? '');
        }

        return self::rendered(
            fn (): string => view('emails.layout', ['html' => $this->notification()->getEmailContent()])->render()
        );
    }

    /**
     * @param callable(): string $render
     *
     * @throws EmailNotComposedException
     */
    private static function rendered(callable $render): string
    {
        try {
            return $render();
        } catch (Throwable $exception) {
            throw new EmailNotComposedException($exception->getMessage(), previous: $exception);
        }
    }

    private function textHtml(): string
    {
        return $this->htmlWithBlocks($this->options->html ?? self::writtenHtml($this->content->text));
    }

    public function plainText(): string
    {
        return strtr(
            self::writtenText($this->content->text, $this->signature()),
            array_map(static fn (array $block): string => $block['text'], $this->options->blocks)
        );
    }

    /**
     * After the Markdown step, which returns anything that already holds HTML as it is and would drop
     * the line breaks of the text around the block.
     */
    private function htmlWithBlocks(string $html): string
    {
        $replacements = [];

        foreach ($this->options->blocks as $placeholder => $block) {
            $replacements['<p>' . $placeholder . '</p>'] = $block['html'];
            $replacements[$placeholder] = $block['html'];
        }

        return strtr($html, $replacements);
    }

    public static function writtenHtml(string $markdown): string
    {
        return MarkdownEmailRenderer::toEmailHtml($markdown);
    }

    public static function writtenText(string $text, ?EmailSignature $signature = null): string
    {
        return $text . ($signature !== null ? "\n\n" . $signature->toText() : '');
    }

    /**
     * The lead's tags decide the lot before the signer's own, which live on their membership in the
     * company. An email that names no lead is about the one its person has, as the ledger files it.
     *
     * @return list<string>
     */
    private function lotTagSlugs(?Users $signer): array
    {
        if ($signer === null || ! CompanyEmailSignature::isConfiguredFor($this->delivery->company)) {
            return [];
        }

        $people = $this->delivery->request?->people;
        $lead = $this->lead() ?? ($people !== null ? LeadsRepository::getPeopleCurrentLead($people) : null);
        // Oldest first, so a lead left with two lots signs the same way every time.
        $slugsOf = static fn (?Model $tagged): array => $tagged?->tags()
            ->orderBy('tags_entities.id')
            ->pluck('slug')
            ->all() ?? [];

        try {
            $membership = UsersRepository::belongsToThisApp($signer, $this->delivery->app, $this->delivery->company);
        } catch (ModelNotFoundException) {
            $membership = null;
        }

        return [...$slugsOf($lead), ...$slugsOf($membership)];
    }

    private function lead(): ?Lead
    {
        if ($this->options->leadId === null) {
            return null;
        }

        if (! $this->leadResolved) {
            $this->lead = Lead::query()
                ->fromApp($this->delivery->app)
                ->fromCompany($this->delivery->company->getId())
                ->find($this->options->leadId);
            $this->leadResolved = true;
        }

        return $this->lead;
    }
}
