<?php

declare(strict_types=1);

namespace Tests\Guild\Customers\Actions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Communication;
use Kanvas\Communication\Connections\Actions\SetConnectionEnabledAction;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Actions\Communication\SendEmailToPeopleAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Neuron\Tools\Templates\CreateTemplateTool;
use Kanvas\Notifications\Support\UserEmailSignature;
use Kanvas\Notifications\Templates\Blank;
use Tests\TestCase;
use Tests\Traits\MakesAgents;

final class SendEmailToPeopleActionTest extends TestCase
{
    use DatabaseTransactions;
    use MakesAgents;

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'intelligence', 'workflow'];

    private function freshPerson(Companies $company): People
    {
        return People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
    }

    public function testUsesTheDefaultTemplateWhenNoneIsGiven(): void
    {
        Notification::fake();
        $person = $this->freshPerson(Companies::factory()->create());

        $result = new SendEmailToPeopleAction($person)->execute(to: 'test@example.test', message: 'Hi there');

        $this->assertSame('first-time-agent-engagement', $result['template']);
        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->getTemplateName() === 'first-time-agent-engagement',
        );
    }

    public function testUsesTheGivenTemplateNameInstead(): void
    {
        Notification::fake();
        $app = app(Apps::class);
        $company = Companies::factory()->create();
        $user = auth()->user();
        $person = $this->freshPerson($company);

        $templateName = 'tpl-' . uniqid();
        $created = new CreateTemplateTool()
            ->withContext($app, $company, $user)
            ->__invoke(name: $templateName, html: '<p>{{ $content }}</p>');
        $this->assertTrue($created['success']);

        $result = new SendEmailToPeopleAction($person)->execute(
            to: 'test@example.test',
            message: 'Hi there',
            templateName: $templateName,
        );

        $this->assertSame($templateName, $result['template']);
        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->getTemplateName() === $templateName,
        );
    }

    public function testAttachmentUrlsAreCarriedOnTheNotification(): void
    {
        Notification::fake();
        $person = $this->freshPerson(Companies::factory()->create());

        new SendEmailToPeopleAction($person)->execute(
            to: 'test@example.test',
            message: 'Hi there',
            attachmentUrls: ['https://example.test/a.pdf'],
        );

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->pathAttachment === ['https://example.test/a.pdf'],
        );
    }

    public function testMarksTheEmailImportantOnlyWhenRequested(): void
    {
        Notification::fake();
        $person = $this->freshPerson(Companies::factory()->create());

        new SendEmailToPeopleAction($person)->execute(to: 'test@example.test', message: 'Hi there', important: true);

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->isImportant(),
        );
    }

    public function testIsNotImportantByDefault(): void
    {
        Notification::fake();
        $person = $this->freshPerson(Companies::factory()->create());

        new SendEmailToPeopleAction($person)->execute(to: 'test@example.test', message: 'Hi there');

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => ! $notification->isImportant(),
        );
    }

    public function testAnAgentGrantedSigningSignsAsTheOwnerFromThePeoplesCompanysData(): void
    {
        $signature = (string) $this->sentSignature(agentSigns: true);

        $this->assertStringContainsString(e(auth()->user()->fullName()), $signature);
        $this->assertStringNotContainsString('Company Owner', $signature);
    }

    public function testAnAgentGrantedSigningFallsToTheOwnersSavedSignatureWhereTheCompanyHasNothingOfItsOwn(): void
    {
        $signature = (string) $this->sentSignature(agentSigns: true, companyHasOwnData: false);

        $this->assertStringContainsString('Company Owner', $signature);
    }

    public function testAnAgentWithoutTheSigningGrantSendsUnsignedEvenWhenTheOwnerHasOne(): void
    {
        $this->assertNull($this->sentSignature(agentSigns: false));
    }

    public function testNoSignatureOwnerSendsUnsigned(): void
    {
        Notification::fake();
        $person = $this->freshPerson(Companies::factory()->create());

        new SendEmailToPeopleAction($person)->execute(to: 'test@example.test', message: 'Hi there');

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => ! isset($notification->getData()['user_signature']),
        );
    }

    public function testTheEmailIsOnTheLedgerWithItsCampaignRecipientVariablesAndCopies(): void
    {
        Notification::fake();
        $person = $this->freshPerson(Companies::factory()->create());

        $result = new SendEmailToPeopleAction($person)->execute(
            to: 'test@example.test',
            message: 'Hi there',
            cc: ['copy@example.test'],
            variables: ['certificate' => 'Level 2', 'content' => 'the campaign restates the text'],
        );

        $delivery = Delivery::query()->where('request_id', $result['operation_id'])->sole();

        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $delivery->status);
        $this->assertSame('test@example.test', $delivery->to_address);
        $this->assertSame($delivery->external_id, $result['provider_message_id']);
        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->getData()['certificate'] === 'Level 2'
                && $notification->getData()['content'] === 'the campaign restates the text'
                && $notification->getData()['company']->is($person->company)
                && $notification->getCc() === ['copy@example.test'],
        );
    }

    public function testAnEmailThatDidNotGoOutThrows(): void
    {
        Notification::fake();
        $person = $this->freshPerson(Companies::factory()->create());
        $communication = Communication::for($person->app, $person->company);
        new SetConnectionEnabledAction($communication->connectionFor(ChannelTypeEnum::EMAIL), false)->execute();

        try {
            new SendEmailToPeopleAction($person)->execute(to: 'test@example.test', message: 'Hi there');
            $this->fail('A switched-off connection must not report a sent email.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('not sent', $exception->getMessage());
        }

        Notification::assertNothingSent();
    }

    public function testThrowsWhenThereIsNoDestinationAddress(): void
    {
        $person = $this->freshPerson(Companies::factory()->create());

        $this->expectException(ValidationException::class);

        new SendEmailToPeopleAction($person)->execute(to: '   ', message: 'Hi there');
    }

    /**
     * @return string|null the user signature the email carried, null when unsigned
     */
    private function sentSignature(bool $agentSigns, bool $companyHasOwnData = true): ?string
    {
        Notification::fake();
        $company = Companies::factory()->create($companyHasOwnData ? ['phone' => '207-555-0100'] : [
            'address' => null,
            'address_2' => null,
            'city' => null,
            'state' => null,
            'zip' => null,
            'phone' => null,
            'website' => null,
        ]);
        $owner = auth()->user();
        $owner->set(UserEmailSignature::companySettingKey($company), ['append' => true, 'text' => "Company Owner\nDirector"]);

        try {
            new SendEmailToPeopleAction($this->freshPerson($company))->execute(
                to: 'test@example.test',
                message: 'Hi there',
                fromAgent: $this->makeSigningAgent($company, $agentSigns),
                signatureOwner: $owner,
            );
        } finally {
            $owner->del(UserEmailSignature::companySettingKey($company));
        }

        $signature = null;
        Notification::assertSentOnDemand(
            Blank::class,
            function (Blank $notification) use (&$signature): bool {
                $signature = $notification->getData()['user_signature'] ?? null;

                return true;
            }
        );

        return $signature;
    }
}
