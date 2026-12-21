<?php

declare(strict_types=1);

namespace Tests\Communication\Setup;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Channels\Email\EmailComposer;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppEnums;
use Kanvas\Templates\Actions\EnsureGlobalTemplatesAction;
use Kanvas\Templates\Models\Templates;
use Kanvas\Templates\Repositories\TemplatesRepository;
use Kanvas\Templates\Support\TemplateSandbox;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
final class GlobalEmailTemplatesTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['ecosystem'];

    private function globalRows(): int
    {
        return Templates::query()->toBase()
            ->whereIn('name', array_keys(EmailComposer::GLOBAL_TEMPLATES))
            ->where('apps_id', AppEnums::LEGACY_APP_ID->getValue())
            ->where('companies_id', AppEnums::GLOBAL_COMPANY_ID->getValue())
            ->where('is_deleted', 0)
            ->count();
    }

    private function dropGlobalRows(): void
    {
        Templates::query()->toBase()
            ->whereIn('name', array_keys(EmailComposer::GLOBAL_TEMPLATES))
            ->where('apps_id', AppEnums::LEGACY_APP_ID->getValue())
            ->where('companies_id', AppEnums::GLOBAL_COMPANY_ID->getValue())
            ->delete();
    }

    private function appWithNoTemplates(): Apps
    {
        $app = new Apps();
        $app->id = 2_000_000_000;

        return $app;
    }

    public function testWritesTheMissingGlobalTemplatesOnce(): void
    {
        $this->dropGlobalRows();

        $written = new EnsureGlobalTemplatesAction(EmailComposer::GLOBAL_TEMPLATES)->execute();

        $this->assertSame([EmailComposer::DEFAULT_TEMPLATE, EmailComposer::REPLY_TEMPLATE], $written);
        $this->assertSame(2, $this->globalRows());
        $this->assertSame([], new EnsureGlobalTemplatesAction(EmailComposer::GLOBAL_TEMPLATES)->execute());
        $this->assertSame(2, $this->globalRows());
    }

    public function testAnAppWithNoTemplateOfItsOwnGetsTheGlobalOneAndAnAppsOwnStillWins(): void
    {
        $this->dropGlobalRows();
        new EnsureGlobalTemplatesAction(EmailComposer::GLOBAL_TEMPLATES)->execute();

        $fallback = TemplatesRepository::getByName(EmailComposer::DEFAULT_TEMPLATE, $this->appWithNoTemplates());
        $this->assertSame(AppEnums::LEGACY_APP_ID->getValue(), (int) $fallback->apps_id);

        $app = app(Apps::class);
        $company = Companies::factory()->create();
        Templates::query()->toBase()->insert([
            'apps_id' => $app->getId(),
            'users_id' => 1,
            'companies_id' => $company->getId(),
            'name' => EmailComposer::DEFAULT_TEMPLATE,
            'template' => '<p>{{ content|raw }}</p>',
            'created_at' => now(),
            'is_deleted' => 0,
        ]);

        $own = TemplatesRepository::getByName(EmailComposer::DEFAULT_TEMPLATE, $app, $company);
        $this->assertSame($company->getId(), (int) $own->companies_id);
    }

    public function testADeletedGlobalTemplateIsBroughtBack(): void
    {
        $this->dropGlobalRows();
        new EnsureGlobalTemplatesAction(EmailComposer::GLOBAL_TEMPLATES)->execute();
        Templates::query()->toBase()
            ->where('name', EmailComposer::DEFAULT_TEMPLATE)
            ->where('apps_id', AppEnums::LEGACY_APP_ID->getValue())
            ->where('companies_id', AppEnums::GLOBAL_COMPANY_ID->getValue())
            ->update(['is_deleted' => 1]);

        $restored = new EnsureGlobalTemplatesAction(EmailComposer::GLOBAL_TEMPLATES)->execute();

        $this->assertSame([EmailComposer::DEFAULT_TEMPLATE], $restored);
        $this->assertSame(2, $this->globalRows());
    }

    public function testADeletedBladeGlobalRowIsLeftAsItIs(): void
    {
        $name = 'hand-made-' . uniqid();
        Templates::query()->toBase()->insert([
            'apps_id' => AppEnums::LEGACY_APP_ID->getValue(),
            'companies_id' => AppEnums::GLOBAL_COMPANY_ID->getValue(),
            'users_id' => 1,
            'name' => $name,
            'template' => '{{ $legacy }}',
            'engine' => 'blade',
            'created_at' => now(),
            'is_deleted' => 1,
        ]);

        $written = new EnsureGlobalTemplatesAction([$name => 'views/emails/communication/message.twig'])->execute();

        $this->assertSame([], $written);
        $row = Templates::query()->toBase()
            ->where('name', $name)
            ->where('apps_id', AppEnums::LEGACY_APP_ID->getValue())
            ->first(['template', 'is_deleted']);
        $this->assertSame('{{ $legacy }}', $row->template);
        $this->assertSame(1, (int) $row->is_deleted);
    }

    public function testCommunicationSetupEnsuresThemEvenWhenThereIsNothingElseToDo(): void
    {
        $this->dropGlobalRows();

        $this->artisan('communication:setup', ['--app' => 2_000_000_000])->assertFailed();

        $this->assertSame(2, $this->globalRows());
    }

    public function testTheTemplateShowsTheTextAndSignsWithTheCompanyOnlyWhenAskedTo(): void
    {
        $template = file_get_contents(resource_path(EmailComposer::GLOBAL_TEMPLATES[EmailComposer::DEFAULT_TEMPLATE]));
        $context = ['content' => '<p>Hola <strong>Ana</strong></p>', 'company' => ['name' => 'Acme SRL']];

        $signed = TemplateSandbox::renderHtml($template, [...$context, 'signature' => true]);
        $this->assertStringContainsString('<p>Hola <strong>Ana</strong></p>', $signed);
        $this->assertStringContainsString('Acme SRL', $signed);

        $unsigned = TemplateSandbox::renderHtml($template, [...$context, 'signature' => false]);
        $this->assertStringNotContainsString('Acme SRL', $unsigned);
    }
}
