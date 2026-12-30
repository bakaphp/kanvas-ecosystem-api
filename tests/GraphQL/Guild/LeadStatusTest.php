<?php

namespace Tests\GraphQL\Guild;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class LeadStatusTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm'];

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
