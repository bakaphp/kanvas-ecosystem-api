<?php

namespace Tests\GraphQL\Guild;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Models\LeadStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LeadStatusTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm'];

    private function statusIds(): array
    {
        $companyId = auth()->user()->getCurrentCompany()->getId();
        $own = LeadStatus::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $companyId,
            'name' => fake()->uuid(),
            'is_default' => 0,
        ]);
        $foreign = $own->replicate();
        $foreign->companies_id = $companyId + 1;
        $foreign->saveQuietly();

        return [$own->getId(), $foreign->getId(), LeadStatus::getDefault()->getId()];
    }

    public function testDealStatusVisibility(): void
    {
        [$own, $foreign, $global] = $this->statusIds();
        $create = 'mutation ($input: DealInput!) { createDeal(input: $input) { id status { id color } } }';
        $update = 'mutation ($id: ID!, $input: UpdateDealInput!) {
            updateDeal(id: $id, input: $input) { status { id color } }
        }';
        $input = ['title' => fake()->uuid(), 'status_id' => $foreign];
        $this->assertNotEmpty($this->graphQL($create, compact('input'))->json('errors'));
        $input['status_id'] = $own;
        $id = $this->graphQL($create, compact('input'))->assertGraphQLErrorFree()
            ->assertJsonPath('data.createDeal.status.id', (string) $own)->json('data.createDeal.id');

        $input['status_id'] = $foreign;
        $this->assertNotEmpty($this->graphQL($update, compact('id', 'input'))->json('errors'));
        $this->assertDatabaseHas('deals', ['id' => $id, 'status_id' => $own], 'crm');
        $input['status_id'] = $global;
        $this->graphQL($update, compact('id', 'input'))->assertGraphQLErrorFree()
            ->assertJsonPath('data.updateDeal.status.id', (string) $global);
    }

    public function testLeadStatusVisibility(): void
    {
        [$own, $foreign, $global] = $this->statusIds();
        $create = 'mutation ($input: LeadInput!) {
            createLead(input: $input) { id people { id } status { id color } }
        }';
        $update = 'mutation ($id: ID!, $input: LeadUpdateInput!) {
            updateLead(id: $id, input: $input) { status { id color } }
        }';
        $input = [
            'title' => fake()->uuid(),
            'branch_id' => auth()->user()->getCurrentBranch()->getId(),
            'pipeline_stage_id' => 0,
            'people' => ['firstname' => fake()->word(), 'lastname' => fake()->word(), 'contacts' => []],
            'status_id' => $foreign,
        ];
        $this->assertNotEmpty($this->graphQL($create, compact('input'))->json('errors'));
        $input['status_id'] = $own;
        $lead = $this->graphQL($create, compact('input'))->assertGraphQLErrorFree()
            ->assertJsonPath('data.createLead.status.id', (string) $own)->json('data.createLead');

        $id = $lead['id'];
        $input = ['people_id' => $lead['people']['id'], 'status_id' => $foreign];
        $this->assertNotEmpty($this->graphQL($update, compact('id', 'input'))->json('errors'));
        $this->assertDatabaseHas('leads', ['id' => $id, 'leads_status_id' => $own], 'crm');
        $input['status_id'] = $global;
        $this->graphQL($update, compact('id', 'input'))->assertGraphQLErrorFree()
            ->assertJsonPath('data.updateLead.status.id', (string) $global);
    }

    #[TestWith([0])]
    #[TestWith([null])]
    public function testUnspecifiedLeadStatusDefaultsOnCreateAndIsPreservedOnUpdate(?int $statusId): void
    {
        [$own] = $this->statusIds();
        $default = LeadStatus::getDefault(app(Apps::class), auth()->user()->getCurrentCompany());
        $input = [
            'title' => fake()->uuid(),
            'branch_id' => auth()->user()->getCurrentBranch()->getId(),
            'pipeline_stage_id' => 0,
            'people' => ['firstname' => fake()->word(), 'lastname' => fake()->word(), 'contacts' => []],
            'status_id' => $statusId,
        ];
        $create = 'mutation ($input: LeadInput!) {
            createLead(input: $input) { id people { id } status { id } }
        }';
        $lead = $this->graphQL($create, compact('input'))->assertGraphQLErrorFree()
            ->assertJsonPath('data.createLead.status.id', (string) $default->getId())->json('data.createLead');

        $update = 'mutation ($id: ID!, $input: LeadUpdateInput!) {
            updateLead(id: $id, input: $input) { status { id } }
        }';
        $id = $lead['id'];
        $input = ['people_id' => $lead['people']['id'], 'status_id' => $own];
        $this->graphQL($update, compact('id', 'input'))->assertGraphQLErrorFree()
            ->assertJsonPath('data.updateLead.status.id', (string) $own);
        $input['status_id'] = $statusId;
        $this->graphQL($update, compact('id', 'input'))->assertGraphQLErrorFree();
        $this->assertDatabaseHas('leads', ['id' => $id, 'leads_status_id' => $own], 'crm');
    }

    #[TestWith([0])]
    #[TestWith([null])]
    public function testUnspecifiedDealStatusDefaultsOnCreateAndIsPreservedOnUpdate(?int $statusId): void
    {
        [$own] = $this->statusIds();
        $default = LeadStatus::getDefault(app(Apps::class), auth()->user()->getCurrentCompany());
        $input = ['title' => fake()->uuid(), 'status_id' => $statusId];
        $create = 'mutation ($input: DealInput!) { createDeal(input: $input) { id status { id } } }';
        $id = $this->graphQL($create, compact('input'))->assertGraphQLErrorFree()
            ->assertJsonPath('data.createDeal.status.id', (string) $default->getId())->json('data.createDeal.id');

        $update = 'mutation ($id: ID!, $input: UpdateDealInput!) {
            updateDeal(id: $id, input: $input) { status { id } }
        }';
        $input['status_id'] = $own;
        $this->graphQL($update, compact('id', 'input'))->assertGraphQLErrorFree()
            ->assertJsonPath('data.updateDeal.status.id', (string) $own);
        $input['status_id'] = $statusId;
        $this->graphQL($update, compact('id', 'input'))->assertGraphQLErrorFree();
        $this->assertDatabaseHas('deals', ['id' => $id, 'status_id' => $own], 'crm');
    }

    #[Group('serial')]
    public function testColorMigrationRecoversMissingDefaultsWithoutReplacingSavedColors(): void
    {
        $globals = LeadStatus::where('apps_id', 0)->where('companies_id', 0);
        (clone $globals)->where('name', 'Active')->update(['color' => null]);
        (clone $globals)->where('name', 'Inactive')->update(['color' => '#123456']);
        $migration = require database_path('migrations/Guild/2026_12_22_100000_add_color_to_leads_status.php');
        $migration->up();
        $migration->up();

        $this->assertSame('#22C55E', (clone $globals)->where('name', 'Active')->value('color'));
        $this->assertSame('#123456', $globals->where('name', 'Inactive')->value('color'));
    }

    public function testCreateLeadStatus(): void
    {
        $input = [
            'name' => fake()->word,
            'is_default' => (int) fake()->boolean,
            'is_open' => true,
        ];

        $this->graphQL(
            '
            mutation createLeadStatus($input: LeadStatusInput!) {
                createLeadStatus(input: $input){
                    name,
                    is_default,
                    is_open,
                }
            }
            ',
            [
                'input' => $input,
            ]
        )->assertJson([
            'data' => [
                'createLeadStatus' => [
                    'name' => $input['name'],
                    'is_default' => $input['is_default'],
                    'is_open' => true,
                ],
            ],
        ]);
    }

    public function testCreateLeadStatusWithoutIsOpenIsClosed(): void
    {
        $this->graphQL(
            '
            mutation createLeadStatus($input: LeadStatusInput!) {
                createLeadStatus(input: $input){
                    is_open,
                }
            }
            ',
            [
                'input' => [
                    'name' => 'Closed-' . fake()->unique()->uuid(),
                    'is_default' => 0,
                ],
            ]
        )->assertJson([
            'data' => [
                'createLeadStatus' => [
                    'is_open' => false,
                ],
            ],
        ]);
    }

    public function testCreateLeadStatusWithColor(): void
    {
        $input = [
            'name' => fake()->word,
            'is_default' => 0,
            'color' => '#22C55E',
        ];

        $this->graphQL(
            '
            mutation createLeadStatus($input: LeadStatusInput!) {
                createLeadStatus(input: $input){
                    color,
                }
            }
            ',
            [
                'input' => $input,
            ]
        )->assertJson([
            'data' => [
                'createLeadStatus' => [
                    'color' => '#22C55E',
                ],
            ],
        ]);
    }

    public function testCreateLeadStatusRejectsAMalformedColor(): void
    {
        $response = $this->graphQL(
            '
            mutation createLeadStatus($input: LeadStatusInput!) {
                createLeadStatus(input: $input){
                    color,
                }
            }
            ',
            [
                'input' => [
                    'name' => fake()->word,
                    'is_default' => 0,
                    'color' => 'garbage',
                ],
            ]
        );

        $this->assertNotEmpty($response->json('errors'));
    }

    public function testUpdateLeadStatusRejectsMalformedColorBeforeSaving(): void
    {
        $input = ['name' => fake()->uuid(), 'is_default' => 0, 'color' => '#abcdef'];
        $id = $this->graphQL(<<<'GRAPHQL'
            mutation ($input: LeadStatusInput!) {
                createLeadStatus(input: $input) { id }
            }
            GRAPHQL, compact('input'))->assertGraphQLErrorFree()->json('data.createLeadStatus.id');

        $input['color'] = '#abc';
        $this->graphQL(<<<'GRAPHQL'
            mutation ($id: ID!, $input: LeadStatusInput!) {
                updateLeadStatus(id: $id, input: $input) { color }
            }
            GRAPHQL, compact('id', 'input'))->assertGraphQLValidationKeys(['input.color']);

        $this->assertDatabaseHas('leads_status', ['id' => $id, 'color' => '#abcdef'], 'crm');
    }

    public function testBothGlobalLeadStatusColorsArePersisted(): void
    {
        foreach (['Active' => '#22C55E', 'Inactive' => '#9CA3AF'] as $name => $color) {
            $this->assertDatabaseHas('leads_status', [
                'apps_id' => 0,
                'companies_id' => 0,
                'name' => $name,
                'color' => $color,
            ], 'crm');
        }
    }

    public function testCreateLeadStatusWithoutColorIsNull(): void
    {
        $this->graphQL(
            '
            mutation createLeadStatus($input: LeadStatusInput!) {
                createLeadStatus(input: $input){
                    color,
                }
            }
            ',
            [
                'input' => [
                    'name' => fake()->word,
                    'is_default' => 0,
                ],
            ]
        )->assertJson([
            'data' => [
                'createLeadStatus' => [
                    'color' => null,
                ],
            ],
        ]);
    }

    public function testUpdateLeadStatusColor(): void
    {
        $id = $this->graphQL(
            '
            mutation createLeadStatus($input: LeadStatusInput!) {
                createLeadStatus(input: $input){
                    id,
                }
            }
            ',
            [
                'input' => [
                    'name' => fake()->word,
                    'is_default' => 0,
                    'color' => '#9CA3AF',
                ],
            ]
        )->json('data.createLeadStatus.id');

        $this->graphQL(
            '
            mutation updateLeadStatus($id: ID!, $input: LeadStatusInput!) {
                updateLeadStatus(id: $id, input: $input){
                    color,
                }
            }
            ',
            [
                'id' => $id,
                'input' => [
                    'name' => fake()->word,
                    'is_default' => 0,
                    'color' => '#EF4444',
                ],
            ]
        )->assertJson([
            'data' => [
                'updateLeadStatus' => [
                    'color' => '#EF4444',
                ],
            ],
        ]);
    }

    public function testGlobalDefaultStatusesHaveAColor(): void
    {
        $this->graphQL(
            '
            {
                leadStatuses(where: { column: NAME, operator: EQ, value: "Active" }) {
                    data {
                        name
                        color
                    }
                }
            }
            '
        )->assertJson([
            'data' => [
                'leadStatuses' => [
                    'data' => [
                        ['name' => 'Active', 'color' => '#22C55E'],
                    ],
                ],
            ],
        ]);
    }

    public function testUpdateLeadStatus(): void
    {
        $input = [
            'name' => fake()->word,
            'is_default' => (int) fake()->boolean,
            'is_open' => false,
        ];
        $response = $this->graphQL(
            '
            mutation createLeadStatus($input: LeadStatusInput!) {
                createLeadStatus(input: $input){
                    id,
                    name,
                    is_default,
                    is_open,
                }
            }
            ',
            [
                'input' => $input,
            ]
        );

        $id = $response->json('data.createLeadStatus.id');
        $input = [
            'name' => fake()->word,
            'is_default' => (int) fake()->boolean,
            'is_open' => true,
        ];
        $this->graphQL(
            '
            mutation updateLeadStatus($id: ID!, $input: LeadStatusInput!) {
                updateLeadStatus(id: $id, input: $input){
                    name,
                    is_default,
                    is_open,
                }
            }
            ',
            [
                'id' => $id,
                'input' => $input,
            ]
        )->assertJson([
            'data' => [
                'updateLeadStatus' => [
                    'name' => $input['name'],
                    'is_default' => $input['is_default'],
                    'is_open' => true,
                ],
            ],
        ]);
    }

    public function testUpdateLeadStatusWithoutIsOpenKeepsIt(): void
    {
        $id = $this->graphQL(
            '
            mutation createLeadStatus($input: LeadStatusInput!) {
                createLeadStatus(input: $input){
                    id,
                }
            }
            ',
            [
                'input' => [
                    'name' => 'Open-' . fake()->unique()->uuid(),
                    'is_default' => 0,
                    'is_open' => true,
                ],
            ]
        )->json('data.createLeadStatus.id');

        $this->graphQL(
            '
            mutation updateLeadStatus($id: ID!, $input: LeadStatusInput!) {
                updateLeadStatus(id: $id, input: $input){
                    is_open,
                }
            }
            ',
            [
                'id' => $id,
                'input' => [
                    'name' => 'Renamed-' . fake()->unique()->uuid(),
                    'is_default' => 0,
                ],
            ]
        )->assertJson([
            'data' => [
                'updateLeadStatus' => [
                    'is_open' => true,
                ],
            ],
        ]);
    }

    public function testDeleteLeadStatus(): void
    {
        $input = [
            'name' => fake()->word,
            'is_default' => (int) fake()->boolean,
        ];
        $response = $this->graphQL(
            '
            mutation createLeadStatus($input: LeadStatusInput!) {
                createLeadStatus(input: $input){
                    id,
                    name,
                    is_default,
                }
            }
            ',
            [
                'input' => $input,
            ]
        );

        $id = $response->json('data.createLeadStatus.id');
        $this->graphQL(
            '
            mutation deleteLeadStatus($id: ID!) {
                deleteLeadStatus(id: $id)
            }
            ',
            [
                'id' => $id,
            ]
        )->assertJson([
            'data' => [
                'deleteLeadStatus' => true,
            ],
        ]);
    }

    public function testLeadStatus(): void
    {
        $this->graphQL(
            '
                {
                    leadStatuses {
                        data {
                            id,
                            name,
                            is_default,
                            is_open,
                        }
                    }
                }
            '
        )->assertJsonStructure([
            'data' => [
                'leadStatuses' => [
                    'data' => [
                        '*' => [
                            'id',
                            'name',
                            'is_default',
                            'is_open',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testGlobalLeadStatusesAreVisible(): void
    {
        $this->graphQL(
            '
                {
                    leadStatuses {
                        data {
                            id
                            name
                            is_default
                        }
                    }
                }
            '
        )->assertJsonStructure([
            'data' => [
                'leadStatuses' => [
                    'data' => [],
                ],
            ],
        ])->assertSuccessful();
    }

    public function testLeadStatusesCanBeOrderedByIsDefault(): void
    {
        $this->createLeadStatus('StatusDefault-' . fake()->unique()->uuid(), 1);
        $this->createLeadStatus('StatusRegular-' . fake()->unique()->uuid(), 0);

        $query = '
            query leadStatuses($orderBy: [QueryLeadStatusesOrderByOrderByClause!]) {
                leadStatuses(orderBy: $orderBy) {
                    data {
                        name
                        is_default
                    }
                }
            }
        ';

        $descending = $this->graphQL($query, [
            'orderBy' => [['column' => 'IS_DEFAULT', 'order' => 'DESC']],
        ])->assertOk()->json('data.leadStatuses.data');

        $ascending = $this->graphQL($query, [
            'orderBy' => [['column' => 'IS_DEFAULT', 'order' => 'ASC']],
        ])->assertOk()->json('data.leadStatuses.data');

        $this->assertSame(1, $descending[0]['is_default']);
        $this->assertSame(0, $ascending[0]['is_default']);
    }

    protected function createLeadStatus(string $name, int $isDefault): void
    {
        $this->graphQL(
            '
            mutation createLeadStatus($input: LeadStatusInput!) {
                createLeadStatus(input: $input) {
                    id
                }
            }
            ',
            [
                'input' => [
                    'name' => $name,
                    'is_default' => $isDefault,
                ],
            ]
        )->assertOk();
    }
}
