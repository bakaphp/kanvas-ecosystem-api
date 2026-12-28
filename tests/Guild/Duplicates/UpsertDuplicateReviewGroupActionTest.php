<?php

declare(strict_types=1);

namespace Tests\Guild\Duplicates;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Duplicates\Actions\UpsertDuplicateReviewGroupAction;
use Kanvas\Guild\Duplicates\Models\DuplicateReviewGroup;
use stdClass;
use Tests\TestCase;

class UpsertDuplicateReviewGroupActionTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem'];

    public function testLosingTheInsertRaceToAConcurrentCheckIsNotAnError(): void
    {
        $app = app(Apps::class);
        $company = static::$cachedUser->getCurrentCompany();
        $memberIds = [random_int(1_000_000, 9_000_000), random_int(9_000_001, 9_999_999)];

        $group = new stdClass();
        $group->member_ids = $memberIds;
        $group->canonical_id = $memberIds[0];
        $group->reason = 'exact_name';

        $row = [
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'entity_type' => People::class,
            'canonical_id' => $memberIds[0],
            'member_ids' => $memberIds,
            'signature' => DuplicateReviewGroup::signatureFor($memberIds),
            'reason' => 'exact_name',
            'status' => 'pending',
        ];

        // The other job's insert lands between this one's exists() check and its own insert.
        $raced = false;
        DuplicateReviewGroup::creating(function () use (&$raced, $row): void {
            if (! $raced) {
                $raced = true;
                DuplicateReviewGroup::create($row);
            }
        });

        $created = new UpsertDuplicateReviewGroupAction(
            People::class,
            $app->getId(),
            $company->getId()
        )->execute($group);

        $this->assertFalse($created);
        $this->assertSame(
            1,
            DuplicateReviewGroup::query()
                ->withSignature(
                    $app->getId(),
                    $company->getId(),
                    People::class,
                    $row['signature']
                )
                ->count()
        );
    }
}
