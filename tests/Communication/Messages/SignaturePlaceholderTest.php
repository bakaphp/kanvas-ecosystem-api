<?php

declare(strict_types=1);

namespace Tests\Communication\Messages;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Communication\Channels\Email\EmailComposer;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\EmailOptions;
use Kanvas\Communication\Messages\DataTransferObject\Sender;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Notifications\Support\UserEmailSignature;
use Kanvas\Notifications\Templates\Blank;
use Kanvas\Social\Messages\Models\Message;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;
use Tests\Traits\MakesTemplates;

final class SignaturePlaceholderTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;
    use MakesTemplates;

    protected $connectionsToTransact = [null, 'ecosystem', 'workflow', 'crm', 'social'];

    private const string TOKEN = '[SIGNATURE]';

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'sync']);
        Notification::fake();
    }

    public function testARepsSignatureGoesAtTheTokenOnceInTheTemplate(): void
    {
        $this->emailTo(
            "Thanks for writing.\n\n" . self::TOKEN . "\n\nSee you soon.",
            new EmailOptions(signatureUserId: auth()->user()->getId())
        );

        $html = $this->sentEmail()->getEmailContent();

        $this->assertSame(1, substr_count($html, UserEmailSignature::MARKER));
        $this->assertStringNotContainsString(self::TOKEN, $html);
        $this->assertBetween(
            $html,
            'Thanks for writing',
            UserEmailSignature::MARKER,
            'See you soon'
        );
    }

    public function testAnAgentsSignatureGoesAtTheTokenOnce(): void
    {
        $this->currentCompany()->set(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, auth()->user()->getId());

        $this->emailTo(
            "Thanks.\n\n" . self::TOKEN . "\n\nTalk soon.",
            new EmailOptions(companySignature: true)
        );

        $html = $this->sentEmail()->getEmailContent();

        $this->assertSame(1, substr_count($html, UserEmailSignature::MARKER));
        $this->assertBetween(
            $html,
            'Thanks.',
            UserEmailSignature::MARKER,
            'Talk soon'
        );
    }

    protected function tearDown(): void
    {
        $this->currentCompany()->del(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value);

        parent::tearDown();
    }

    public function testATemplateThatPlacesTheSignatureItselfIsNotSignedTwice(): void
    {
        $template = $this->makeTemplate('<div>{{ user_signature|raw }}</div><div>{{ content|raw }}</div>');

        $this->emailTo(
            'Hi there ' . self::TOKEN,
            new EmailOptions(template: $template->name, signatureUserId: auth()->user()->getId())
        );

        $html = $this->sentEmail()->getEmailContent();

        $this->assertSame(1, substr_count($html, UserEmailSignature::MARKER));
        $this->assertStringNotContainsString(self::TOKEN, $html);
        $this->assertGreaterThan(strpos($html, 'Hi there'), strpos($html, UserEmailSignature::MARKER));
    }

    public function testTheSignatureGoesAtTheTokenInHtmlTheCallerAlreadyMade(): void
    {
        $template = $this->makeTemplate('<div>{{ content|raw }}</div><div>{{ user_signature|raw }}</div>');

        foreach ([null, $template->name] as $templateName) {
            $delivery = $this->emailTo(
                "Hi *Ana*\n\n" . self::TOKEN . "\n\nSee you soon.",
                new EmailOptions(
                    template: $templateName,
                    signatureUserId: auth()->user()->getId(),
                    html: '<p>Hi *Ana*</p><p>' . self::TOKEN . '</p><p>See you soon.</p>'
                )
            );

            $html = $this->composerFor($delivery)->html();

            $this->assertSame(1, substr_count($html, UserEmailSignature::MARKER));
            $this->assertStringNotContainsString(self::TOKEN, $html);
            $this->assertBetween(
                $html,
                'Hi *Ana*',
                UserEmailSignature::MARKER,
                'See you soon'
            );
        }
    }

    public function testTheFirstTokenTakesTheSignatureAndTheOthersAreRemoved(): void
    {
        $this->emailTo(
            'One ' . self::TOKEN . "\n\nTwo " . self::TOKEN . ' three',
            new EmailOptions(signatureUserId: auth()->user()->getId())
        );

        $html = $this->sentEmail()->getEmailContent();

        $this->assertSame(1, substr_count($html, UserEmailSignature::MARKER));
        $this->assertStringNotContainsString(self::TOKEN, $html);
        $this->assertStringContainsString('Two', $html);
        $this->assertStringContainsString('three', $html);
        $this->assertBetween(
            $html,
            'One',
            UserEmailSignature::MARKER,
            'Two'
        );
    }

    public function testWithoutASignatureTheTokenIsRemovedAndNothingIsAdded(): void
    {
        $this->emailTo("Thanks\n\n" . self::TOKEN, new EmailOptions());

        $html = $this->sentEmail()->getEmailContent();

        $this->assertStringNotContainsString(self::TOKEN, $html);
        $this->assertStringNotContainsString(UserEmailSignature::MARKER, $html);
        $this->assertStringContainsString('Thanks', $html);
    }

    public function testATextWithNoTokenStillClosesWithTheSignature(): void
    {
        $this->emailTo('Thanks for writing.', new EmailOptions(signatureUserId: auth()->user()->getId()));

        $html = $this->sentEmail()->getEmailContent();

        $this->assertSame(1, substr_count($html, UserEmailSignature::MARKER));
        $this->assertGreaterThan(strpos($html, 'Thanks for writing'), strpos($html, UserEmailSignature::MARKER));
    }

    public function testTheSubjectNeverShowsTheToken(): void
    {
        $delivery = $this->emailTo('Hi', new EmailOptions(), subject: 'Quote ' . self::TOKEN);

        $this->assertSame('Quote', $this->composerFor($delivery)->subject());
    }

    public function testASubjectThatWasOnlyTheTokenFallsBackToTheCompanyName(): void
    {
        $delivery = $this->emailTo('Hi', new EmailOptions(), subject: self::TOKEN);

        $this->assertSame($this->currentCompany()->name, $this->composerFor($delivery)->subject());
    }

    public function testThePlainTextPlacesTheSignatureAtTheToken(): void
    {
        $delivery = $this->emailTo(
            "Thanks.\n\n" . self::TOKEN . "\n\nSee you soon.",
            new EmailOptions(signatureUserId: auth()->user()->getId())
        );
        $composer = $this->composerFor($delivery);
        $plain = $composer->plainText();

        $this->assertStringNotContainsString(self::TOKEN, $plain);
        $this->assertSame(1, substr_count($plain, (string) $composer->signature()?->toText()));
        $this->assertGreaterThan(strpos($plain, 'Thanks.'), strpos($plain, (string) $composer->signature()?->toText()));
        $this->assertLessThan(strpos($plain, 'See you soon'), strpos($plain, (string) $composer->signature()?->toText()));
    }

    public function testTheHtmlWithoutATemplateSignsOnceAtTheToken(): void
    {
        $delivery = $this->emailTo(
            "Thanks.\n\n" . self::TOKEN . "\n\nSee you soon.",
            new EmailOptions(signatureUserId: auth()->user()->getId())
        );

        $html = $this->composerFor($delivery)->html();

        $this->assertSame(1, substr_count($html, UserEmailSignature::MARKER));
        $this->assertStringNotContainsString(self::TOKEN, $html);
        $this->assertBetween(
            $html,
            'Thanks.',
            UserEmailSignature::MARKER,
            'See you soon'
        );
    }

    public function testAnSmsCarriesTheTextWithoutTheTokenAndTheLedgerKeepsIt(): void
    {
        $transport = $this->useFakeProvider();
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550157');

        $delivery = $this->communication()
            ->send(
                $person,
                'Hi Ana,' . "\n\n" . self::TOKEN . "\n\nSee you soon.",
                channels: ['sms'],
                sync: true
            )
            ->delivery(ChannelTypeEnum::SMS);

        $this->assertCount(1, $transport->sent);
        $this->assertSame("Hi Ana,\n\nSee you soon.", $transport->sent[0]['text']);
        $this->assertStringContainsString(self::TOKEN, Message::query()->findOrFail($delivery->message_id)->message['content']);
    }

    public function testAnSmsThatWasOnlyTheTokenIsNotSent(): void
    {
        $transport = $this->useFakeProvider();
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550155');

        $delivery = $this->communication()
            ->send($person, Content::text(self::TOKEN), channels: ['sms'])
            ->delivery(ChannelTypeEnum::SMS);

        $this->assertSame(DeliveryStatusEnum::SKIPPED, $delivery->status);
        $this->assertCount(0, $transport->sent);
    }

    public function testAnAgentsSmsReplyNeverCarriesTheToken(): void
    {
        $transport = $this->useFakeProvider();
        $this->defaultSmsConnection();
        $person = $this->personWithCellphone('+18095550156');
        $inbound = $this->communication()
            ->send(
                $person,
                'Do you have it?',
                channels: ['sms'],
                sync: true
            )
            ->delivery(ChannelTypeEnum::SMS);
        $agent = Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create();

        $this->communication()->reply(
            Message::query()->findOrFail($inbound->message_id),
            'Yes, here it is' . "\n\n" . self::TOKEN,
            from: Sender::agent($agent),
            sync: true
        );

        $sent = end($transport->sent);
        $this->assertSame('Yes, here it is', $sent['text']);
    }

    /**
     * Sends a text to a person by email and returns the delivery, so a test can compose it or read its message.
     */
    private function emailTo(string $text, EmailOptions $options, ?string $subject = null): Delivery
    {
        $content = Content::text($text)->withEmail($options);

        if ($subject !== null) {
            $content = $content->withSubject($subject);
        }

        return $this->communication()
            ->send(
                $this->emailPerson(),
                $content,
                channels: ['email'],
                sync: true
            )
            ->delivery(ChannelTypeEnum::EMAIL);
    }

    private function sentEmail(): Blank
    {
        $sent = null;

        Notification::assertSentOnDemand(Blank::class, function (Blank $notification) use (&$sent): bool {
            $sent = $notification;

            return true;
        });

        return $sent;
    }

    private function composerFor(Delivery $delivery): EmailComposer
    {
        return new EmailComposer($delivery, Content::fromArray($delivery->request->content));
    }

    private function emailPerson(): People
    {
        $people = People::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create();

        $people->contacts()
            ->whereIn('contacts_types_id', [
                ContactTypeEnum::PRIMARY_EMAIL->value,
                ContactTypeEnum::EMAIL->value,
                ContactTypeEnum::SECONDARY_EMAIL->value,
            ])
            ->delete();
        $people->addEmail('ana@example.com');

        return $people;
    }

    private function assertBetween(
        string $haystack,
        string $before,
        string $middle,
        string $after
    ): void {
        $this->assertNotFalse(strpos($haystack, $before), "Missing '{$before}'");
        $this->assertNotFalse(strpos($haystack, $middle), 'Missing the signature');
        $this->assertNotFalse(strpos($haystack, $after), "Missing '{$after}'");
        $this->assertGreaterThan(strpos($haystack, $before), strpos($haystack, $middle));
        $this->assertLessThan(strpos($haystack, $after), strpos($haystack, $middle));
    }
}
