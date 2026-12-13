<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Kanvas\Templates\Actions\EnsureGlobalTemplatesAction;

/**
 * Seeds global (apps_id=0, companies_id=0) email templates from Twig files through
 * EnsureGlobalTemplatesAction, which code that must not wait for a seed run calls too.
 *
 * Must run AFTER TemplateSeeder in DatabaseSeeder: that seeder inserts rows with explicit ids (1, 2, ...),
 * so anything inserted before it takes those ids and breaks it with a duplicate-primary-key error.
 */
abstract class GlobalEmailTemplateSeeder extends Seeder
{
    /**
     * @return array<string, string> template name => path relative to resources/
     */
    abstract protected function templates(): array;

    /**
     * A global template whose `[body]` placeholder wraps these ones, or null to send them bare.
     */
    protected function parentTemplateName(): ?string
    {
        return null;
    }

    public function run(): void
    {
        new EnsureGlobalTemplatesAction($this->templates(), $this->parentTemplateName())->execute();
    }
}
