<?php

declare(strict_types=1);

namespace Tests\ContentEngine\Integration\Reviews;

use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\ContentEngine\Reviews\Models\CompanyReviewType;
use Kanvas\ContentEngine\Reviews\Models\ReviewType;
use Kanvas\Users\Models\UsersAssociatedCompanies;
use Silber\Bouncer\BouncerFacade as Bouncer;

final class CompanyReviewTypeMutationTest extends ReviewTestCase
{
    private function mutate(array $changes = []): TestResponse
    {
        return $this->graphQL('mutation($input: UpsertCompanyReviewTypeInput!) {
            upsertCompanyReviewType(input: $input) {
                id link config type { id name } branch { id } user { id }
            }
        }', ['input' => $changes + $this->input]);
    }

    private function upsert(array $changes = []): array
    {
        return $this->mutate($changes)->assertGraphQLErrorFree()->json('data.upsertCompanyReviewType');
    }

    private function assertRejected(array $changes = []): void
    {
        $before = CompanyReviewType::query()->get()->toArray();
        $this->mutate($changes)->assertJsonStructure(['errors' => [['message']]]);
        $this->assertSame($before, CompanyReviewType::query()->get()->toArray());
    }

    public function testAdminCanCreateCompanyReviewType(): void
    {
        $row = $this->upsert(['config' => ['enabled' => true]]);
        $this->assertSame((string) CompanyReviewType::sole()->getId(), $row['id']);
        $this->assertSame($this->input['link'], $row['link']);
        $this->assertSame(['enabled' => true], $row['config']);
        $this->assertSame((string) $this->input['companies_branches_id'], $row['branch']['id']);
        $this->assertSame((string) $this->input['review_types_id'], $row['type']['id']);
        $this->assertSame('Sample', $row['type']['name']);
        $this->assertNull($row['user']);
    }

    public function testAdminCanUpdateCompanyReviewTypeKeepingSameId(): void
    {
        $id = $this->upsert(['config' => ['old']])['id'];
        $this->assertSame($id, $this->upsert()['id']);
        $link = 'http://example.test/changed';
        $row = $this->upsert(['link' => '  ' . $link . '  ']);
        $this->assertSame($id, $row['id']);
        $this->assertSame($link, CompanyReviewType::sole()->link);
        $this->assertSame(['old'], $row['config']);
        $this->upsert(['config' => null]);
        $this->assertNull(CompanyReviewType::sole()->getRawOriginal('config'));
    }

    public function testConfigRoundTripsThroughGraphQL(): void
    {
        foreach ([null, false, 0, 'true', 'text', 1.25, [1, 2], ['nested' => ['ok' => true]]] as $value) {
            $this->assertSame($value, $this->upsert(['config' => $value])['config']);
            $this->assertSame($value, CompanyReviewType::sole()->config);
            if ($value === null) {
                $this->assertNull(CompanyReviewType::sole()->getRawOriginal('config'));
            }
        }
    }

    public function testInvalidLinkIsRejected(): void
    {
        $this->upsert();
        $tooLong = 'https://example.test/' . str_repeat('x', 255);
        foreach (['', '  ', 'bad url', '/path', 'ftp://example.test', $tooLong] as $link) {
            $this->assertRejected(['link' => $link]);
        }
    }

    public function testNonAdminMemberCannotUpsert(): void
    {
        $user = auth()->user();
        Bouncer::retract(RolesEnums::ADMIN->value)->from($user);
        Bouncer::retract(RolesEnums::OWNER->value)->from($user);
        Bouncer::refreshFor($user);
        $this->assertFalse($user->isAdmin());
        $this->assertTrue($user->isMemberOf($user->getCurrentCompany()));
        $this->assertRejected();
    }

    public function testUnauthenticatedUserCannotUpsert(): void
    {
        auth()->forgetGuards();
        $this->assertRejected();
    }

    public function testOnlyAppOwnerMayTargetAnotherCompanyEvenWithMembership(): void
    {
        $user = auth()->user();
        $company = $this->createUser()->getCurrentCompany();
        $target = [
            'companies_id' => $company->getId(),
            'companies_branches_id' => $company->branches()->firstOrFail()->getId(),
        ];
        $this->assertRejected(['companies_branches_id' => $target['companies_branches_id']]);
        $this->assertRejected($target);
        $membership = UsersAssociatedCompanies::where('companies_id', $company->getId())
            ->firstOrFail()
            ->replicate();
        $membership->users_id = $user->getId();
        $membership->saveOrFail();
        $this->assertTrue($user->isMemberOf($company));
        $this->assertRejected($target);

        $user->assignOwnerOf(app(Apps::class));
        $this->upsert($target);
        $this->assertSame($company->getId(), CompanyReviewType::sole()->companies_id);
    }

    public function testDifferentBranchesAndReviewTypesRemainIndependent(): void
    {
        $first = $this->upsert();
        $branch = auth()->user()->getCurrentCompany()->branches()->firstOrFail()->replicate(['uuid']);
        $branch->name = 'Second branch';
        $branch->saveOrFail();
        $second = $this->upsert(['companies_branches_id' => $branch->getId()]);
        $type = ReviewType::create(['name' => 'Other']);
        $third = $this->upsert(['review_types_id' => $type->id]);
        $this->assertCount(3, array_unique([$first['id'], $second['id'], $third['id']]));
        $branch->softDelete();
        $this->assertRejected(['companies_branches_id' => $branch->getId(), 'link' => 'https://example.test/change']);
    }

    public function testLegacyAndCanonicalBranchFiltersAreEquivalentAndScoped(): void
    {
        $old = $this->upsert();
        $this->assertNull(CompanyReviewType::sole()->getRawOriginal('config'));
        CompanyReviewType::sole()->softDelete();
        $current = $this->upsert();
        $this->assertNotSame($old['id'], $current['id']);
        CompanyReviewType::create(['companies_id' => $this->input['companies_id'] + 1] + $this->input);
        CompanyReviewType::create(['companies_branches_id' => $this->input['companies_branches_id'] + 1] + $this->input);
        foreach (['COMPANY_BRANCHES_ID', 'COMPANIES_BRANCHES_ID'] as $column) {
            $this->graphQL('query($branch: Mixed!) {
                companyReviewTypes(where: {AND: [{OR: [{column: ' . $column . ', value: $branch}]}]}) {
                    data { id type { id } branch { id } user { id } link config }
                }
            }', ['branch' => $this->input['companies_branches_id']])
                ->assertGraphQLErrorFree()
                ->assertJsonPath('data.companyReviewTypes.data', [[
                    'id' => $current['id'],
                    'type' => ['id' => $current['type']['id']],
                    'branch' => $current['branch'],
                    'user' => null,
                    'link' => $current['link'],
                    'config' => null,
                ]]);
        }
    }

    public function testUnknownDeletedOrForeignReviewTypeIsRejected(): void
    {
        $type = ReviewType::sole();
        $this->assertRejected(['review_types_id' => $type->id + 1]);
        $type->update(['is_deleted' => 1]);
        $this->assertRejected();
        $type->update(['is_deleted' => 0, 'apps_id' => $type->apps_id + 1]);
        $this->assertRejected();
    }
}
