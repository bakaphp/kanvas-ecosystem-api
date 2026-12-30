<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Enums;

use Kanvas\Connectors\Microsoft\OneDrive\OneDriveClient;

enum OneDriveDocumentTypeEnum: string
{
    case WORD = 'word';
    case EXCEL = 'excel';

    public function extension(): string
    {
        return match ($this) {
            self::WORD => 'docx',
            self::EXCEL => 'xlsx',
        };
    }

    public function maxDownloadBytes(): int
    {
        return match ($this) {
            self::WORD => OneDriveClient::MAX_OFFICE_DOWNLOAD_BYTES,
            self::EXCEL => OneDriveClient::MAX_DOWNLOAD_BYTES,
        };
    }

    public static function fromFileName(string $name): ?self
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        foreach (self::cases() as $case) {
            if ($case->extension() === $extension) {
                return $case;
            }
        }

        return null;
    }
}
