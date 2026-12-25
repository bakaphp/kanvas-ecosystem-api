<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Support;

use Illuminate\Support\Str;

class DomexProvinces
{
    public const string RESOURCE = __DIR__ . '/../resources/provinces.php';

    public static function codeFor(?string $province): ?string
    {
        $wanted = self::normalize($province);

        if ($wanted === '') {
            return null;
        }

        foreach (require self::RESOURCE as $code => $names) {
            foreach ($names as $name) {
                if (self::normalize($name) === $wanted) {
                    return (string) $code;
                }
            }
        }

        return null;
    }

    private static function normalize(?string $value): string
    {
        return (string) preg_replace('/\s+/', ' ', trim(Str::lower(Str::ascii((string) $value))));
    }
}
