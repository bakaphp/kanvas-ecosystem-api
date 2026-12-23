<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\DataTransferObject\AudienceCriteria;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AudienceCriteriaTest extends TestCase
{
    public function testNoFiltersMeansEveryUser(): void
    {
        foreach (['', '{}', '[]'] as $json) {
            $criteria = AudienceCriteria::fromJson($json);

            $this->assertNull($criteria->verified_email);
            $this->assertSame([], $criteria->roles);
        }
    }

    public function testTheNamedFiltersAreRead(): void
    {
        $criteria = AudienceCriteria::fromJson(
            '{"verified_email":true,"registered_from":"2026-01-01","roles":["Users"]}'
        );

        $this->assertTrue($criteria->verified_email);
        $this->assertSame('2026-01-01', $criteria->registered_from->toDateString());
        $this->assertSame(['Users'], $criteria->roles);
    }

    #[DataProvider('filtersThatWouldBeDropped')]
    public function testFiltersThatWouldBeDroppedAreRefused(string $json): void
    {
        $this->expectException(ValidationException::class);

        AudienceCriteria::fromJson($json);
    }

    public static function filtersThatWouldBeDropped(): array
    {
        return [
            'a list instead of an object' => ['["Admins"]'],
            'a misspelled filter' => ['{"role":["Admins"]}'],
            'one unknown filter among known ones' => ['{"verified_email":true,"country":"DO"}'],
            'not json' => ['verified users only'],
            'a scalar' => ['"Admins"'],
        ];
    }
}
