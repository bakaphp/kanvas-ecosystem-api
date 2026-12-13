<?php

declare(strict_types=1);

namespace Tests\Communication\Messages;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Channels\Email\EmailComposer;
use Kanvas\Communication\Messages\Actions\RetryDeliveryAction;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Enums\AppEnums;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Templates\Actions\EnsureGlobalTemplatesAction;
use Kanvas\Templates\Models\Templates;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * A template that cannot be found or rendered means nothing reached a mailer, so the send is failed
 * (retryable), never unknown (which no retry may touch).
 */
#[Group('serial')]
final class EmailNotComposedTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social', 'intelligence', 'ecosystem'];

    private const string CUSTOMER = 'not-composed@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'sync']);
        Notification::fake();
    }

    private function defaultTemplates(): mixed
    {
        return Templates::query()
            ->toBase()
            ->where('name', EmailComposer::DEFAULT_TEMPLATE)
            ->whereIn('apps_id', [AppEnums::LEGACY_APP_ID->getValue(), app(Apps::class)->getId()]);
    }

    private function lead(): Lead
    {
        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create();
        $lead->people->contacts()
            ->whereIn('contacts_types_id', [
                ContactTypeEnum::PRIMARY_EMAIL->value,
                ContactTypeEnum::EMAIL->value,
                ContactTypeEnum::SECONDARY_EMAIL->value,
            ])
            ->delete();
        $lead->people->addEmail(self::CUSTOMER);

        return $lead;
    }

    public function testAMissingTemplateFailsTheSendAndARetryThenSendsIt(): void
    {
        $this->defaultTemplates()->update(['is_deleted' => 1]);

        new SendMessageToLeadAction($this->lead())->execute(channel: 'email', message: 'Hello', title: 'Hi');

        $delivery = Delivery::query()->where('to_address', self::CUSTOMER)->latest('id')->firstOrFail();
        $this->assertSame(DeliveryStatusEnum::FAILED, $delivery->status);
        $this->assertSame('email_not_composed', $delivery->error_code);
        $this->assertStringContainsString('Template not found', (string) $delivery->error);
        Notification::assertNothingSent();

        new EnsureGlobalTemplatesAction(EmailComposer::GLOBAL_TEMPLATES)->execute();

        $this->assertTrue(new RetryDeliveryAction($delivery)->execute());
        $this->assertSame(DeliveryStatusEnum::ACCEPTED, $delivery->refresh()->status);
    }
}
