<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\Filesystem;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Filesystem\Actions\RetryFilesystemImportAction;
use Kanvas\Filesystem\Models\FilesystemImports;

class FilesystemImportMutation
{
    use ResolvesActingContext;

    public function retry(mixed $rootValue, array $request): FilesystemImports
    {
        $ctx = $this->actingContext();

        /** @var FilesystemImports $import */
        $import = FilesystemImports::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new RetryFilesystemImportAction($import)->execute();
    }
}
