<?php

declare(strict_types=1);

namespace Tests\Workflow\Integration\Imports\Fakes;

use Kanvas\Workflow\Integrations\Imports\DataTransferObject\ImportChoice;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Kanvas\Workflow\Integrations\Imports\Importers\ChunkedImporter;
use Kanvas\Workflow\Integrations\Imports\Models\IntegrationImport;
use RuntimeException;

final class FakeChunkedImporter extends ChunkedImporter
{
    public function prepare(array $options): array
    {
        FakeImportRegistry::$prepared++;

        return $options === [] ? $options : $options + ['prepared' => true];
    }

    public function choices(string $option): array
    {
        return [
            new ImportChoice(value: '1', label: 'One', suggested: true),
            new ImportChoice(value: '2', label: 'Two'),
        ];
    }

    public function list(array $options): array
    {
        if (FakeImportRegistry::$onList !== null) {
            (FakeImportRegistry::$onList)();
        }

        return FakeImportRegistry::$items;
    }

    public function importOne(mixed $item, array $options): ImportOutcomeEnum
    {
        if (in_array($item, FakeImportRegistry::$failOn, true)) {
            throw new RuntimeException("cannot import {$item}");
        }

        FakeImportRegistry::$imported[] = $item;

        if (FakeImportRegistry::$onImport !== null) {
            (FakeImportRegistry::$onImport)($item);
        }

        return ImportOutcomeEnum::CREATED;
    }

    public function itemId(mixed $item): string
    {
        if (in_array($item, FakeImportRegistry::$unlabelable, true)) {
            throw new RuntimeException("no id for {$item}");
        }

        return (string) $item;
    }

    public function completed(IntegrationImport $run): ?array
    {
        FakeImportRegistry::$statusAtCompletion = $run->status;

        if (FakeImportRegistry::$completedThrows !== null) {
            throw new RuntimeException(FakeImportRegistry::$completedThrows);
        }

        return FakeImportRegistry::$completed;
    }
}
