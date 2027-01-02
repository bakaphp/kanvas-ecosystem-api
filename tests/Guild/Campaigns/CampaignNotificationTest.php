<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Campaigns\Notifications\CampaignNotification;
use Kanvas\Guild\Campaigns\Support\CampaignRouting;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Notifications\Actions\UnsubscribeFromMarketingAction;
use Kanvas\Notifications\Exceptions\SigningSecretNotConfigured;
use Kanvas\Notifications\Models\NotificationTypes;
use Kanvas\Notifications\Support\UnsubscribeToken;
use Kanvas\Templates\Models\Templates;
use Kanvas\Users\Models\Users;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Tests\TestCase;
use Tests\Traits\MakesTemplates;

final class CampaignNotificationTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTemplates;

    protected $connectionsToTransact = [null, 'ecosystem'];

    private Apps $tenant;
    private Users $recipient;
    private NotificationTypes $marketing;
    private string $campaignUuid;
    private string $recipientUuid;

    protected function setUp(): void
    {
        parent::setUp();

        config(['campaigns.signing_secret' => 'current-secret', 'campaigns.previous_signing_secret' => null]);

        $this->tenant = app(Apps::class);
        $this->recipient = $this->createUser();
        $this->marketing = new EnsureMarketingNotificationTypeAction($this->tenant)->execute();
        $this->campaignUuid = (string) Str::uuid();
        $this->recipientUuid = (string) Str::uuid();
    }

    public function testTheEmailGoesOnlyToTheFrozenDestination(): void
    {
        $this->recipient->set('contact_email', 'contact@example.test');

        $mail = $this->notification()->toMail($this->recipient);

        $this->assertTrue($mail->hasTo('frozen@example.test'));
        $this->assertFalse($mail->hasTo($this->recipient->email));
        $this->assertFalse($mail->hasTo('contact@example.test'));
        $this->assertCount(1, $mail->to);
    }

    public function testItCarriesTheUnsubscribeAndCorrelationHeaders(): void
    {
        $headers = $this->headersOf($this->notification()->toMail($this->recipient));

        $this->assertMatchesRegularExpression(
            '/^<.+\/notifications\/unsubscribe\/\d+\.\d+\.[a-f0-9]{64}>$/',
            $headers->get('List-Unsubscribe')->getBodyAsString()
        );
        $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')->getBodyAsString());
        $this->assertSame('campaign-' . $this->campaignUuid, $headers->get('X-Mailgun-Tag')->getBodyAsString());
        $this->assertSame($this->recipientUuid, explode('@', trim($headers->get('Message-ID')->getBodyAsString(), '<>'))[0]);

        $variables = json_decode($headers->get('X-Mailgun-Variables')->getBodyAsString(), true);
        $this->assertSame($this->tenant->getId(), $variables['app_id']);
        $this->assertSame($this->recipient->getId(), $variables['user_id']);
        $this->assertSame($this->campaignUuid, $variables['campaign_uuid']);
        $this->assertSame($this->recipientUuid, $variables['recipient_uuid']);
        $this->assertTrue(CampaignRouting::verify($variables));
    }

    public function testTheRoutingSignatureRejectsAnyChangedField(): void
    {
        $variables = CampaignRouting::variables(
            $this->tenant->getId(),
            $this->recipient->getId(),
            $this->campaignUuid,
            $this->recipientUuid
        );

        $changes = [
            'app_id' => $this->tenant->getId() + 1,
            'user_id' => 1,
            'campaign_uuid' => 'x',
            'recipient_uuid' => 'y',
            'sig' => str_repeat('a', 64),
        ];

        foreach ($changes as $key => $value) {
            $this->assertFalse(CampaignRouting::verify([$key => $value] + $variables));
        }

        $this->assertFalse(CampaignRouting::verify(['sig' => null] + $variables));
        $this->assertFalse(CampaignRouting::verify([]));
    }

    public function testARoutingSignatureMadeWithAnotherSecretIsRejected(): void
    {
        $variables = CampaignRouting::variables(
            1,
            2,
            $this->campaignUuid,
            $this->recipientUuid
        );

        config(['campaigns.signing_secret' => 'a-different-secret']);

        $this->assertFalse(CampaignRouting::verify($variables));
    }

    public function testAMutedUserGetsNoChannel(): void
    {
        $this->assertCount(1, $this->notification()->via($this->recipient));

        $unsubscribed = new UnsubscribeFromMarketingAction(
            UnsubscribeToken::issue($this->recipient->getId(), $this->tenant->getId())
        )->execute();

        $this->assertTrue($unsubscribed);
        $this->assertSame([], $this->notification()->via($this->recipient));
    }

    public function testNothingIsSentWithoutTheSigningSecret(): void
    {
        $notification = $this->notification();
        config(['campaigns.signing_secret' => null]);

        $this->expectException(SigningSecretNotConfigured::class);
        $notification->toMail($this->recipient);
    }

    public function testItRendersTheLoadedBodyAndParentNotWhatIsStoredNow(): void
    {
        $parent = $this->makeTemplate('<main>[body]</main><a href="{{ unsubscribe_url }}">Unsubscribe</a>');
        $body = $this->makeTemplate('Hello {{ recipient.firstname }}');
        $body->addParentTemplate($parent);
        $loadedBody = $body->refresh();
        $loadedParent = $parent->refresh();

        $notification = $this->notification($loadedBody, $loadedParent);
        Templates::query()->whereKey($parent->getId())->update(['template' => '<main>[body] edited</main>']);
        Templates::query()->whereKey($body->getId())->update(['template' => 'Changed']);

        $html = $notification->toMail($this->recipient)->render();

        $this->assertStringContainsString('<main>Hello Ada</main>', $html);
        $this->assertStringNotContainsString('edited', $html);
        $this->assertMatchesRegularExpression(
            '/href="[^"]+\/notifications\/unsubscribe\/\d+\.\d+\.[a-f0-9]{64}"/',
            $html
        );
    }

    private function notification(?Templates $body = null, ?Templates $parent = null): CampaignNotification
    {
        return new CampaignNotification(
            marketingType: $this->marketing,
            company: null,
            template: $body ?? $this->makeTemplate('Hello {{ recipient.firstname }}'),
            parentTemplate: $parent,
            templateContext: ['recipient' => ['firstname' => 'Ada']],
            subject: 'Our newsletter',
            destination: 'frozen@example.test',
            campaignUuid: $this->campaignUuid,
            recipientUuid: $this->recipientUuid,
        );
    }

    private function headersOf(Mailable $mail): Headers
    {
        $email = new Email();

        foreach ($mail->callbacks as $callback) {
            $callback($email);
        }

        return $email->getHeaders();
    }
}
