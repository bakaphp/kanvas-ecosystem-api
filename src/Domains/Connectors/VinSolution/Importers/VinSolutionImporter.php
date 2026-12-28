<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Importers;

use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Workflow\Integrations\Imports\Importers\ChunkedImporter;
use Override;

abstract class VinSolutionImporter extends ChunkedImporter
{
    #[Override]
    public function prepare(array $options): array
    {
        $this->dealerId();

        return $options;
    }

    protected function dealerId(): int
    {
        return (int) $this->company()->get(ConfigurationEnum::COMPANY->value)
            ?: throw new ValidationException('This company has no VinSolutions dealer id.');
    }

    protected function dealer(): Dealer
    {
        return Dealer::getById($this->dealerId(), $this->app());
    }
}
