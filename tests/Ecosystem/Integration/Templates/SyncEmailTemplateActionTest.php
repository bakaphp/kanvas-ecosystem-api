<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Templates;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Actions\SyncEmailTemplateAction;
use Kanvas\Apps\Models\Apps;
use Kanvas\Templates\Enums\EmailTemplateEnum;
use Kanvas\Templates\Enums\TemplateEngineEnum;
use Kanvas\Templates\Models\Templates;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class SyncEmailTemplateActionTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem'];

    /**
     * The default template is the layout every other email is wrapped in.
     */
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function testTheAppsOwnLayoutIsOnlyReplacedWhenAsked(bool $overwrite, bool $keepsLayout): void
    {
        $app = app(Apps::class);
        new SyncEmailTemplateAction($app, auth()->user())->createEmailTemplate();
        $layouts = Templates::query()
            ->fromApp($app)
            ->where('companies_id', 0)
            ->where('name', EmailTemplateEnum::DEFAULT->value);
        // Twig, as a blade row is never replaced.
        $layouts->clone()->update([
            'template' => '<p>Our own layout</p>',
            'engine' => TemplateEngineEnum::TWIG->value,
        ]);

        new SyncEmailTemplateAction($app, auth()->user())->createEmailTemplate($overwrite);

        $this->assertSame(
            $keepsLayout,
            $layouts->clone()->where('template', '<p>Our own layout</p>')->count() === $layouts->clone()->count()
        );
    }
}
