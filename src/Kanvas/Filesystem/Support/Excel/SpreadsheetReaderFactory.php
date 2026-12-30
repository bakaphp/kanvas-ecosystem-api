<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Support\Excel;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;

final class SpreadsheetReaderFactory
{
    public static function make(string $path, string $format): IReader
    {
        $biff2 = new Biff2Reader();

        if ($format === 'xls' && $biff2->canRead($path)) {
            return $biff2;
        }

        return IOFactory::createReader(match ($format) {
            'xls' => 'Xls',
            'ods' => 'Ods',
            default => 'Xlsx',
        });
    }
}
