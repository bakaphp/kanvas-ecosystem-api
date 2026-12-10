<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\TableViews;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Repositories\RolesRepository;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppEnums;
use Kanvas\TableViews\DataTransferObject\TableView as TableViewData;
use Kanvas\TableViews\Models\TableView;
use Kanvas\Users\Actions\AssignCompanyAction;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\DataProvider;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\TestCase;
use Tests\Traits\ReadsOnboardingGraphQL;

class TableViewTest extends TestCase
{
    use DatabaseTransactions;
    use ReadsOnboardingGraphQL;

    protected $connectionsToTransact = [null, 'ecosystem'];

    private const string FIELDS = 'id name entity visibility position is_locked can_edit can_lock '
        . 'filters sort columns user { id }';

    private string $entity;
    private Users $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entity = 'orders-' . uniqid();
        $this->admin = auth()->user();
    }

    public function testCreatesAPrivateViewThatGoesLast(): void
    {
        $first = $this->createView(['name' => 'First']);
        $second = $this->createView([
            'name' => 'Second',
            'sort' => [['column' => 'created_at', 'order' => 'DESC']],
            'columns' => ['hidden' => ['items'], 'custom' => [$this->customColumn('metadata.data.plate')]],
        ]);

        $this->assertSame('PRIVATE', $second['visibility']);
        $this->assertTrue($second['can_edit']);
        $this->assertFalse($second['is_locked']);
        $this->assertSame((string) $this->admin->getId(), $second['user']['id']);
        $this->assertGreaterThan($first['position'], $second['position']);
        $this->assertSame('metadata.data.plate', $second['columns']['custom'][0]['path']);

        $this->assertSame([$first['id'], $second['id']], array_column($this->listViews(), 'id'));
    }

    public function testAPrivateViewIsInvisibleToTeammates(): void
    {
        $private = $this->createView(['name' => 'Mine']);
        $teammate = $this->actAsTeammate();

        $this->assertSame([], $this->listViews());

        $notFound = "No table view found with ID {$private['id']}.";
        $this->updateView($private['id'], ['name' => 'Taken'])->assertGraphQLErrorMessage($notFound);
        $this->deleteView($private['id'])->assertGraphQLErrorMessage($notFound);

        $this->assertSame('Mine', TableView::find($private['id'])->name);
        $this->assertNotSame($this->admin->getId(), $teammate->getId());
    }

    public function testATeamViewIsVisibleToTheCompanyOnly(): void
    {
        $team = $this->createView(['name' => 'Team', 'visibility' => 'COMPANY']);

        $this->actAsTeammate();
        $this->assertSame([$team['id']], array_column($this->listViews(), 'id'));

        $this->actAsUserOfAnotherCompany();
        $this->assertSame([], $this->listViews());
    }

    public function testTheAppKeyHeaderDoesNotWidenTheCompany(): void
    {
        $this->actAsUserOfAnotherCompany();
        $otherCompanyView = $this->createView(['name' => 'Other company team view', 'visibility' => 'COMPANY']);

        $this->actingAs($this->admin, 'api');
        $key = app(Apps::class)->keys()->firstOrFail()->client_secret_id;
        $headers = [
            AppEnums::KANVAS_APP_KEY_HEADER->getValue() => $key,
            'Authorization' => 'Bearer ' . $this->admin->createToken('table-views')->toArray()['token'],
        ];

        $this->assertSame([], $this->listViews($headers));
        $this->updateView($otherCompanyView['id'], ['name' => 'Taken'], $headers)
            ->assertGraphQLErrorMessage("No table view found with ID {$otherCompanyView['id']}.");
        $this->assertSame('Other company team view', TableView::find($otherCompanyView['id'])->name);
    }

    public function testNonAdminsCannotEditSomeoneElsesTeamView(): void
    {
        $adminView = $this->createView(['name' => 'Admin team view', 'visibility' => 'COMPANY']);

        $this->actAsTeammate();

        $this->assertFalse($this->listViews()[0]['can_edit']);
        $this->updateView($adminView['id'], ['name' => 'Renamed'])
            ->assertGraphQLErrorMessage('You are not allowed to edit this view.');
        $this->deleteView($adminView['id'])
            ->assertGraphQLErrorMessage('You are not allowed to delete this view.');

        $this->assertSame('Admin team view', TableView::find($adminView['id'])->name);
    }

    public function testALockedTeamViewIsAdminOnly(): void
    {
        $creator = $this->actAsTeammate();
        $own = $this->createView(['name' => 'Own team view', 'visibility' => 'COMPANY']);
        $this->assertTrue($own['can_edit']);

        $this->actingAs($this->admin, 'api');
        $locked = $this->graphQLData(
            $this->updateView($own['id'], ['name' => 'Own team view', 'visibility' => 'COMPANY', 'is_locked' => true]),
            'updateTableView'
        );
        $this->assertTrue($locked['is_locked']);
        $this->assertTrue($locked['can_edit']);

        $this->actingAs($creator, 'api');
        $this->assertFalse($this->listViews()[0]['can_edit']);
        $this->updateView($own['id'], ['name' => 'Changed', 'visibility' => 'COMPANY'])
            ->assertGraphQLErrorMessage('You are not allowed to edit this view.');
        $this->deleteView($own['id'])
            ->assertGraphQLErrorMessage('You are not allowed to delete this view.');
        $this->assertFalse(TableView::find($own['id'])->is_deleted);
    }

    public function testCanLockIsTrueOnlyForAdminsOnTeamViews(): void
    {
        $private = $this->createView(['name' => 'Private']);
        $team = $this->createView(['name' => 'Team', 'visibility' => 'COMPANY']);

        $this->assertFalse($private['can_lock']);
        $this->assertTrue($team['can_lock']);

        $this->actAsTeammate();
        $own = $this->createView(['name' => 'Own team view', 'visibility' => 'COMPANY']);

        $this->assertFalse($own['can_lock']);
        $this->assertSame([false, false], array_column($this->listViews(), 'can_lock'));
    }

    public function testOnlyTheCreatorChangesWhoSeesAView(): void
    {
        $creator = $this->actAsTeammate();
        $view = $this->createView(['name' => 'Team', 'visibility' => 'COMPANY']);

        $this->actingAs($this->admin, 'api');
        $this->updateView($view['id'], ['name' => 'Team', 'visibility' => 'PRIVATE'])
            ->assertGraphQLErrorMessage('Only the creator of a view can change who sees it.');
        $this->assertSame('company', TableView::find($view['id'])->visibility);

        $renamed = $this->graphQLData(
            $this->updateView($view['id'], ['name' => 'Renamed by admin', 'visibility' => 'COMPANY']),
            'updateTableView'
        );
        $this->assertSame('Renamed by admin', $renamed['name']);

        $this->actingAs($creator, 'api');
        $private = $this->graphQLData(
            $this->updateView($view['id'], ['name' => 'Renamed by admin', 'visibility' => 'PRIVATE']),
            'updateTableView'
        );
        $this->assertSame('PRIVATE', $private['visibility']);
    }

    public function testOnlyAdminsCanLockOrUnlock(): void
    {
        $this->actAsTeammate();

        $adminOnly = 'Only a company admin can lock or unlock a view.';
        $this->createViewResponse(['name' => 'Locked', 'visibility' => 'COMPANY', 'is_locked' => true])
            ->assertGraphQLErrorMessage($adminOnly);

        $own = $this->createView(['name' => 'Team', 'visibility' => 'COMPANY']);
        $this->updateView($own['id'], ['name' => 'Team', 'visibility' => 'COMPANY', 'is_locked' => true])
            ->assertGraphQLErrorMessage($adminOnly);
        $this->assertFalse(TableView::find($own['id'])->is_locked);
    }

    public function testAPrivateViewCannotBeLocked(): void
    {
        $this->createViewResponse(['name' => 'Private locked', 'is_locked' => true])
            ->assertGraphQLErrorMessage('Only team views can be locked.');
    }

    public function testAViewCannotMoveToAnotherTable(): void
    {
        $view = $this->createView(['name' => 'Orders view']);

        $this->updateView($view['id'], ['name' => 'Orders view', 'entity' => 'leads'])
            ->assertGraphQLErrorMessage('A table view cannot move to another table.');
    }

    public function testReorderOnlyTouchesViewsTheCallerCanSee(): void
    {
        $this->actAsTeammate();
        $teammatePrivate = $this->createView(['name' => 'Teammate private']);

        $this->actingAs($this->admin, 'api');
        $a = $this->createView(['name' => 'A', 'visibility' => 'COMPANY']);
        $b = $this->createView(['name' => 'B']);

        $this->reorder([$teammatePrivate['id'], $b['id'], $a['id']])
            ->assertJson(['data' => ['reorderTableViews' => true]]);

        $this->assertSame($teammatePrivate['position'], TableView::find($teammatePrivate['id'])->position);
        $this->assertSame([$b['id'], $a['id']], array_column($this->listViews(), 'id'));
    }

    public function testReorderLeavesTeamViewsTheCallerCannotEditInPlace(): void
    {
        $a = $this->createView(['name' => 'A', 'visibility' => 'COMPANY']);
        $b = $this->createView(['name' => 'B', 'visibility' => 'COMPANY']);

        $this->actAsTeammate();
        $first = $this->createView(['name' => 'First']);
        $second = $this->createView(['name' => 'Second']);

        $this->reorder([$second['id'], $b['id'], $a['id'], $first['id']])
            ->assertJson(['data' => ['reorderTableViews' => true]]);

        $this->assertSame($a['position'], TableView::find($a['id'])->position);
        $this->assertSame($b['position'], TableView::find($b['id'])->position);
        $this->assertSame(
            [$a['id'], $b['id'], $second['id'], $first['id']],
            array_column($this->listViews(), 'id')
        );
    }

    public function testDeleteIsASoftDelete(): void
    {
        $view = $this->createView(['name' => 'To delete']);

        $this->deleteView($view['id'])->assertJson(['data' => ['deleteTableView' => true]]);

        $this->assertTrue(TableView::find($view['id'])->is_deleted);
        $this->assertSame([], $this->listViews());
    }

    #[DataProvider('invalidCustomColumns')]
    public function testCustomColumnsAreValidated(array $custom, string $error): void
    {
        $this->createViewResponse(['name' => 'Bad columns', 'columns' => ['custom' => $custom]])
            ->assertGraphQLErrorMessage($error);
    }

    public static function invalidCustomColumns(): array
    {
        $column = fn (string $path, string $format = 'text') => [
            'path' => $path,
            'label' => 'Label',
            'format' => $format,
        ];
        $badPath = 'A custom column path must start with "metadata." and have at most '
            . TableViewData::MAX_PATH_SEGMENTS . ' segments of letters, digits, "_" or "-".';
        $tooMany = [];

        for ($i = 0; $i <= TableViewData::MAX_CUSTOM_COLUMNS; $i++) {
            $tooMany[] = $column('metadata.data.field_' . $i);
        }

        return [
            'private metadata' => [[$column('private_metadata.data.secret')], $badPath],
            'outside metadata' => [[$column('total')], $badPath],
            'metadata alone' => [[$column('metadata')], $badPath],
            'too deep' => [[$column('metadata.a.b.c.d.e.f.g.h')], $badPath],
            'bad characters' => [[$column('metadata.data.plate number')], $badPath],
            'unknown format' => [
                [$column('metadata.data.plate', 'currency')],
                'The custom column metadata.data.plate has an unknown format.',
            ],
            'too many' => [
                $tooMany,
                'A table view can have at most ' . TableViewData::MAX_CUSTOM_COLUMNS . ' custom columns.',
            ],
        ];
    }

    public function testTheDeepestAllowedPathIsAccepted(): void
    {
        $view = $this->createView([
            'name' => 'Deep',
            'columns' => ['custom' => [$this->customColumn('metadata.a.b.c.d.e.f.g')]],
        ]);

        $this->assertSame('metadata.a.b.c.d.e.f.g', $view['columns']['custom'][0]['path']);
    }

    private function createView(array $input): array
    {
        return $this->graphQLData($this->createViewResponse($input), 'createTableView');
    }

    private function createViewResponse(array $input): TestResponse
    {
        return $this->graphQL(
            'mutation($input: TableViewInput!) { createTableView(input: $input) { ' . self::FIELDS . ' } }',
            ['input' => $this->input($input)]
        );
    }

    private function updateView(string $id, array $input, array $headers = []): TestResponse
    {
        return $this->graphQL(
            'mutation($id: ID!, $input: TableViewInput!) {
                updateTableView(id: $id, input: $input) { ' . self::FIELDS . ' }
            }',
            ['id' => $id, 'input' => $this->input($input)],
            [],
            $headers
        );
    }

    private function listViews(array $headers = []): array
    {
        return $this->graphQLData(
            $this->graphQL(
                'query($entity: String!) { tableViews(entity: $entity) { ' . self::FIELDS . ' } }',
                ['entity' => $this->entity],
                [],
                $headers
            ),
            'tableViews'
        );
    }

    private function input(array $input): array
    {
        return $input + [
            'entity' => $this->entity,
            'filters' => ['order_type' => ['3'], 'status' => ['pending']],
            'visibility' => 'PRIVATE',
        ];
    }

    private function customColumn(string $path): array
    {
        return ['path' => $path, 'label' => 'Placa', 'format' => 'text'];
    }

    private function reorder(array $ids): TestResponse
    {
        return $this->graphQL(
            'mutation($entity: String!, $ids: [ID!]!) { reorderTableViews(entity: $entity, ids: $ids) }',
            ['entity' => $this->entity, 'ids' => $ids]
        );
    }

    private function deleteView(string $id): TestResponse
    {
        return $this->graphQL('mutation($id: ID!) { deleteTableView(id: $id) }', ['id' => $id]);
    }

    private function actAsTeammate(): Users
    {
        $app = app(Apps::class);
        $company = $this->admin->getCurrentCompany();
        $user = $this->createUser();

        new AssignCompanyAction(
            $user,
            $company->branch ?? $company->branches()->first(),
            RolesRepository::getByNameFromCompany(RolesEnums::USER->value, $company, $app),
            $app
        )->execute();
        $user->set(Companies::cacheKey(), $company->getId());

        $this->revokeAdmin($user);

        $this->assertSame($company->getId(), $user->getCurrentCompany()->getId());
        $this->actingAs($user, 'api');

        return $user;
    }

    private function actAsUserOfAnotherCompany(): Users
    {
        $user = $this->createUser();

        $this->assertNotSame($this->admin->getCurrentCompany()->getId(), $user->getCurrentCompany()->getId());
        $this->actingAs($user, 'api');

        return $user;
    }

    private function revokeAdmin(Users $user): void
    {
        $app = app(Apps::class);
        $scopes = [
            RolesEnums::getScope($app, global: true),
            RolesEnums::getScope($app, $user->getCurrentCompany()),
        ];

        foreach ($scopes as $scope) {
            Bouncer::scope()->to($scope);
            Bouncer::retract(RolesEnums::ADMIN->value)->from($user);
            Bouncer::retract(RolesEnums::OWNER->value)->from($user);
        }

        Bouncer::scope()->to(RolesEnums::getScope($app));
        Bouncer::refresh();

        $this->assertFalse($user->isAdmin());
    }
}
