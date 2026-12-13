<?php

declare(strict_types=1);

namespace Kanvas\Templates\Actions;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Kanvas\Enums\AppEnums;
use Kanvas\Templates\Enums\TemplateEngineEnum;
use Kanvas\Templates\Models\Templates;

/**
 * Writes the repo's global templates (apps_id 0, companies_id 0) that are missing. TemplatesRepository
 * falls back to these for every app, and an app or company row with the same name wins on precedence,
 * so a template a tenant already has is never overridden.
 */
final class EnsureGlobalTemplatesAction
{
    /**
     * @param array<string, string> $templates  template name => Twig file path relative to resources/
     * @param string|null $parentName  a global template whose `[body]` placeholder wraps these ones
     */
    public function __construct(
        private readonly array $templates,
        private readonly ?string $parentName = null,
    ) {
    }

    /**
     * @return list<string> the names written
     */
    public function execute(): array
    {
        $parentId = $this->parentName === null
            ? null
            : $this->globalTemplate($this->parentName)->where('is_deleted', 0)->value('id');
        $written = [];

        foreach ($this->templates as $name => $relativePath) {
            $path = resource_path($relativePath);
            $existing = $this->globalTemplate($name)->first(['id', 'is_deleted', 'engine']);
            if (! File::exists($path) || ($existing !== null && ! $existing->is_deleted)) {
                continue;
            }
            // A hand-made blade row is never written by code: Twig source under a blade engine would
            // render as Blade. It stays deleted until someone migrates it by hand.
            if ($existing !== null && $existing->engine === TemplateEngineEnum::BLADE->value) {
                Log::warning(
                    'Global template left deleted: it is a blade row and code never rewrites one.',
                    ['name' => $name],
                );

                continue;
            }

            // The unique key (companies_id, apps_id, name) ignores is_deleted: a deleted row is brought back.
            if ($existing !== null) {
                $this->globalTemplate($name)->update([
                    'is_deleted' => 0,
                    'template' => File::get($path),
                    'updated_at' => now(),
                ]);
                $written[] = $name;

                continue;
            }

            Templates::query()->toBase()->insert([
                'apps_id' => AppEnums::LEGACY_APP_ID->getValue(),
                'users_id' => 1,
                'companies_id' => AppEnums::GLOBAL_COMPANY_ID->getValue(),
                'parent_template_id' => $parentId,
                'name' => $name,
                'template' => File::get($path),
                'created_at' => now(),
                'is_deleted' => 0,
            ]);
            $written[] = $name;
        }

        return $written;
    }

    private function globalTemplate(string $name): Builder
    {
        return Templates::query()->toBase()
            ->where('name', $name)
            ->where('apps_id', AppEnums::LEGACY_APP_ID->getValue())
            ->where('companies_id', AppEnums::GLOBAL_COMPANY_ID->getValue());
    }
}
