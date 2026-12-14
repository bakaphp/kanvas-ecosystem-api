<?php

declare(strict_types=1);

namespace Tests\Workflow\Integration\Imports\Fakes;

use Closure;
use Kanvas\Workflow\Integrations\Imports\Enums\IntegrationImportStatusEnum;

final class FakeImportRegistry
{
    public static array $items = [];
    public static array $failOn = [];
    public static array $unlabelable = [];
    public static ?array $completed = null;
    public static array $imported = [];
    public static ?string $completedThrows = null;
    public static ?IntegrationImportStatusEnum $statusAtCompletion = null;
    public static int $prepared = 0;
    public static ?Closure $onList = null;
    public static ?Closure $onImport = null;
    public static ?Closure $onRun = null;

    public static function reset(): void
    {
        self::$items = [];
        self::$failOn = [];
        self::$unlabelable = [];
        self::$completed = null;
        self::$imported = [];
        self::$completedThrows = null;
        self::$statusAtCompletion = null;
        self::$prepared = 0;
        self::$onList = null;
        self::$onImport = null;
        self::$onRun = null;
    }
}
