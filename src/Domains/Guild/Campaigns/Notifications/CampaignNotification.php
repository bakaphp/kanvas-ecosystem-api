<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Notifications;

use Baka\Contracts\CompanyInterface;
use Illuminate\Mail\Mailable;
use Kanvas\Apps\Support\SmtpRuntimeConfiguration;
use Kanvas\Guild\Campaigns\Support\CampaignContent;
use Kanvas\Guild\Campaigns\Support\CampaignRouting;
use Kanvas\Notifications\Models\NotificationTypes;
use Kanvas\Notifications\Notification;
use Kanvas\Notifications\Support\UnsubscribeToken;
use Kanvas\Templates\Actions\RenderTemplateAction;
use Kanvas\Templates\Models\Templates;
use Override;
use Symfony\Component\Mime\Email;

class CampaignNotification extends Notification
{
    public function __construct(
        NotificationTypes $marketingType,
        ?CompanyInterface $company,
        protected readonly Templates $template,
        protected readonly ?Templates $parentTemplate,
        protected array $templateContext,
        string $subject,
        protected readonly string $destination,
        protected readonly string $campaignUuid,
        protected readonly string $recipientUuid,
    ) {
        parent::__construct($marketingType, ['company' => $company, 'subject' => $subject]);

        $this->type = $marketingType;
    }

    #[Override]
    public function toMail(object $notifiable): Mailable
    {
        $usersId = $notifiable->getId();
        $unsubscribeUrl = UnsubscribeToken::url($usersId, $this->app->getId());
        $routing = CampaignRouting::variables(
            $this->app->getId(),
            $usersId,
            $this->campaignUuid,
            $this->recipientUuid
        );

        $this->templateContext[CampaignContent::UNSUBSCRIBE_VARIABLE] = $unsubscribeUrl;
        $this->setMessageId($this->recipientUuid . '@' . $this->senderDomain());

        return parent::toMail($notifiable)->withSymfonyMessage(
            function (Email $email) use ($unsubscribeUrl, $routing): void {
                $headers = $email->getHeaders();
                $headers->addTextHeader('List-Unsubscribe', '<' . $unsubscribeUrl . '>');
                $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
                $headers->addTextHeader('X-Mailgun-Tag', 'campaign-' . $this->campaignUuid);
                $headers->addTextHeader('X-Mailgun-Variables', json_encode($routing, JSON_THROW_ON_ERROR));
            }
        );
    }

    #[Override]
    public function getEmailContent(): string
    {
        return new RenderTemplateAction($this->app, $this->company)->renderWithParent(
            $this->template,
            $this->parentTemplate,
            $this->templateContext
        );
    }

    #[Override]
    protected function resolveRecipientEmail(object $notifiable): array|string
    {
        return $this->destination;
    }

    private function senderDomain(): string
    {
        $address = new SmtpRuntimeConfiguration($this->app, $this->company)->getFromEmail()['address'];

        return substr((string) strrchr((string) $address, '@'), 1) ?: 'kanvas.dev';
    }
}
