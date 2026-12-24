<?php

declare(strict_types=1);

namespace Tests\GraphQL\Event;

use Illuminate\Testing\TestResponse;
use Kanvas\Companies\Models\Companies;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\CreatesBareApps;

final class ScheduleResourceScopeTest extends TestCase
{
    use CreatesBareApps;

    /**
     * @return array<string, array{string}>
     */
    public static function resourceTypeProvider(): array
    {
        return [
            'user' => ['user'],
            'company' => ['company'],
            'branch' => ['branch'],
        ];
    }

    #[DataProvider('resourceTypeProvider')]
    public function testAScheduleIsReadableInsideTheAppOnly(string $type): void
    {
        $outsider = $this->createUser();
        $id = $this->resourceId($type, $outsider);

        $this->read($type, $id)
            ->assertGraphQLErrorFree()
            ->assertJsonPath('data.resourceSchedule.is_configured', false);

        $this->moveToAnotherApp($outsider);

        $response = $this->read($type, $id);
        $this->assertNotEmpty($response->json('errors'));
        $this->assertNull($response->json('data.resourceSchedule'));
    }

    #[DataProvider('resourceTypeProvider')]
    public function testAScheduleOfAnotherCompanyCannotBeWritten(string $type): void
    {
        $outsider = $this->createUser();

        $this->assertNotEmpty($this->write($type, $this->resourceId($type, $outsider))->json('errors'));
        $this->write($type, $this->resourceId($type, auth()->user()))->assertGraphQLErrorFree();
    }

    public function testADeletedUserHasNoSchedule(): void
    {
        $user = $this->createUser();
        Users::where('id', $user->getId())->update(['is_deleted' => 1]);

        $this->assertNotEmpty($this->read('user', $user->getId())->json('errors'));
    }

    private function resourceId(string $type, Users $user): int
    {
        /** @var Companies $company */
        $company = $user->getCurrentCompany();

        return match ($type) {
            'user' => $user->getId(),
            'company' => $company->getId(),
            'branch' => $company->defaultBranch->getId(),
        };
    }

    private function moveToAnotherApp(Users $user): void
    {
        $otherApp = $this->createBareApp();

        foreach (['users_associated_apps' => 'users_id', 'user_company_apps' => 'companies_id'] as $table => $column) {
            $id = $column === 'users_id' ? $user->getId() : $user->getCurrentCompany()->getId();
            $this->app['db']->table($table)->where($column, $id)->update(['apps_id' => $otherApp->getId()]);
        }
    }

    private function read(string $type, int $id): TestResponse
    {
        return $this->graphQL(
            /** @lang GraphQL */
            'query ($id: ID!, $type: String!) {
                resourceSchedule(resources_id: $id, resources_type: $type) { is_configured }
            }',
            ['id' => $id, 'type' => $type]
        );
    }

    private function write(string $type, int $id): TestResponse
    {
        return $this->graphQL(
            /** @lang GraphQL */
            'mutation ($input: ResourceScheduleInput!) { setResourceSchedule(input: $input) { is_configured } }',
            ['input' => [
                'resources_id' => $id,
                'resources_type' => $type,
                'schedule_type' => 'WEEKLY',
                'generate_slots' => false,
                'days' => [['day' => 'monday', 'active' => true, 'open' => '08:00', 'close' => '18:00']],
            ]]
        );
    }
}
