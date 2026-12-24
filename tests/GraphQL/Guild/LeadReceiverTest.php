<?php

declare(strict_types=1);

namespace Tests\GraphQL\Guild;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Models\LeadRotation;
use Kanvas\Guild\Leads\Models\LeadSource;
use Kanvas\Guild\Leads\Models\LeadType;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LeadReceiverTest extends TestCase
{
    use DatabaseTransactions;

    // Receivers are written on `crm`; leaked rows push the asserted ones off page 1.
    protected $connectionsToTransact = [null, 'crm'];

    public function testCreateLeadReceiver(): void
    {
        $leadRotation = LeadRotation::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'name' => 'Lead Rotation',
            'hits' => 1,
            'leads_rotations_email' => '',
        ]);
        $leadType = LeadType::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'name' => 'Lead Type',
            'description' => 'Lead Type Description',
            'is_active' => true,
            'uuid' => Str::uuid(),
        ]);
        $leadSource = LeadSource::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'name' => 'Lead Source',
            'description' => 'Lead Source Description',
            'is_active' => true,
            'uuid' => Str::uuid(),
            'leads_types_id' => $leadType->getId(),
        ]);
        $input = [
            'name' => fake()->word,
            'agents_id' => auth()->user()->getId(),
            'is_default' => true,
            'rotations_id' => $leadRotation->getId(),
            'source_name' => 'source',
            'lead_sources_id' => $leadSource->getId(),
            'lead_types_id' => $leadType->getId(),
            'template' => 'template',
        ];
        $this->graphQL(
            'mutation createLeadReceiver($input: LeadReceiverInput!) {
                createLeadReceiver(input: $input){
                    name,
                    agent{
                        id
                    },
                    is_default,
                    source_name,
                    leadSource{
                        id
                    },
                    leadType{
                        id
                    },
                    template
                }
            }',
            [
                'input' => $input,
            ]
        )->assertJson([
            'data' => [
                'createLeadReceiver' => [
                    'name' => $input['name'],
                    'agent' => [
                        'id' => $input['agents_id'],
                    ],
                    'is_default' => $input['is_default'],
                    'source_name' => $input['source_name'],
                    'leadSource' => [
                        'id' => $input['lead_sources_id'],
                    ],
                    'leadType' => [
                        'id' => $input['lead_types_id'],
                    ],
                    'template' => 'template',
                ],
            ],
        ]);
        $input = [
            'name' => fake()->word,
            'agents_id' => auth()->user()->getId(),
            'is_default' => true,
            'source_name' => 'source',
            'lead_sources_id' => $leadSource->getId(),
            'lead_types_id' => $leadType->getId(),
            'template' => 'template',
        ];
        $this->graphQL(
            'mutation createLeadReceiver($input: LeadReceiverInput!) {
                createLeadReceiver(input: $input){
                    name,
                    agent{
                        id
                    },
                    is_default,
                    source_name,
                    leadSource{
                        id
                    },
                    leadType{
                        id
                    },
                    template
                }
            }',
            [
                'input' => $input,
            ]
        )->assertJson([
            'data' => [
                'createLeadReceiver' => [
                    'name' => $input['name'],
                    'agent' => [
                        'id' => $input['agents_id'],
                    ],
                    'is_default' => $input['is_default'],
                    'source_name' => $input['source_name'],
                    'leadSource' => [
                        'id' => $input['lead_sources_id'],
                    ],
                    'leadType' => [
                        'id' => $input['lead_types_id'],
                    ],
                    'template' => 'template',
                ],
            ],
        ]);
    }

    public function testUpdateLeadReceiver(): void
    {
        $input = [
            'name' => fake()->word,
            'agents_id' => auth()->user()->getId(),
            'is_default' => true,
            'rotations_id' => $this->rotationId(),
            'source_name' => 'source',
            'lead_sources_id' => 0,
            'lead_types_id' => 0,
            'template' => 'template',
        ];
        $response = $this->graphQL(
            'mutation createLeadReceiver($input: LeadReceiverInput!) {
                createLeadReceiver(input: $input){
                    id
                }
            }',
            [
                'input' => $input,
            ]
        );
        $id = $response->json('data.createLeadReceiver.id');
        $input['name'] = 'new name';
        $input['template'] = 'new template';
        $this->graphQL(
            'mutation updateLeadReceiver($id: ID!, $input: LeadReceiverInput!) {
                updateLeadReceiver(id: $id, input: $input){
                    name,
                    agent{
                        id
                    },
                    is_default,
                    source_name,
                    template
                }
            }',
            [
                'id' => $id,
                'input' => $input,
            ]
        )->assertJson([
            'data' => [
                'updateLeadReceiver' => [
                    'name' => $input['name'],
                    'agent' => [
                        'id' => $input['agents_id'],
                    ],
                    'is_default' => $input['is_default'],
                    'source_name' => $input['source_name'],
                    'template' => $input['template'],
                ],
            ],
        ]);
        unset($input['rotations_id']);
        $this->graphQL(
            'mutation updateLeadReceiver($id: ID!, $input: LeadReceiverInput!) {
                updateLeadReceiver(id: $id, input: $input){
                    name,
                    agent{
                        id
                    },
                    is_default,
                    source_name,
                    template
                }
            }',
            [
                'id' => $id,
                'input' => $input,
            ]
        )->assertJson([
            'data' => [
                'updateLeadReceiver' => [
                    'name' => $input['name'],
                    'agent' => [
                        'id' => $input['agents_id'],
                    ],
                    'is_default' => $input['is_default'],
                    'source_name' => $input['source_name'],
                    'template' => $input['template'],
                ],
            ],
        ]);
    }

    public static function notificationEmailUpdateProvider(): array
    {
        return [
            'an omitted key keeps the stored address' => [false, 'ofertas@example.com,contacto@example.com'],
            'an explicit null clears it' => [true, null],
        ];
    }

    #[DataProvider('notificationEmailUpdateProvider')]
    public function testUpdateLeadReceiverNotificationEmail(bool $sendNull, ?string $expected): void
    {
        $input = [
            'name' => fake()->word,
            'agents_id' => auth()->user()->getId(),
            'is_default' => true,
            'rotations_id' => $this->rotationId(),
            'source_name' => 'source',
            'notification_email' => 'ofertas@example.com,contacto@example.com',
            'lead_sources_id' => 0,
            'lead_types_id' => 0,
        ];
        $id = $this->graphQL(
            'mutation createLeadReceiver($input: LeadReceiverInput!) {
                createLeadReceiver(input: $input){
                    id
                    notification_email
                }
            }',
            ['input' => $input]
        )->assertJson([
            'data' => [
                'createLeadReceiver' => [
                    'notification_email' => $input['notification_email'],
                ],
            ],
        ])->json('data.createLeadReceiver.id');

        if ($sendNull) {
            $input['notification_email'] = null;
        } else {
            unset($input['notification_email']);
        }

        $this->graphQL(
            'mutation updateLeadReceiver($id: ID!, $input: LeadReceiverInput!) {
                updateLeadReceiver(id: $id, input: $input){
                    notification_email
                }
            }',
            [
                'id' => $id,
                'input' => $input,
            ]
        )->assertJson([
            'data' => [
                'updateLeadReceiver' => [
                    'notification_email' => $expected,
                ],
            ],
        ]);
    }

    public function testDeleteLeadReceiver(): void
    {
        $input = [
            'name' => fake()->word,
            'agents_id' => auth()->user()->getId(),
            'is_default' => true,
            'rotations_id' => $this->rotationId(),
            'source_name' => 'source',
            'lead_sources_id' => 0,
            'lead_types_id' => 0,
        ];
        $response = $this->graphQL(
            'mutation createLeadReceiver($input: LeadReceiverInput!) {
                createLeadReceiver(input: $input){
                    id
                }
            }',
            [
                'input' => $input,
            ]
        );
        $id = $response->json('data.createLeadReceiver.id');
        $this->graphQL(
            'mutation deleteLeadReceiver($id: ID!) {
                deleteLeadReceiver(id: $id)
            }',
            [
                'id' => $id,
            ]
        )->assertJson([
            'data' => [
                'deleteLeadReceiver' => true,
            ],
        ]);
    }

    public function testGetLeadReceivers(): void
    {
        $input = [
            'name' => fake()->word,
            'agents_id' => auth()->user()->getId(),
            'is_default' => true,
            'rotations_id' => $this->rotationId(),
            'source_name' => 'source',
            'lead_sources_id' => 0,
            'lead_types_id' => 0,
        ];
        $response = $this->graphQL(
            'mutation createLeadReceiver($input: LeadReceiverInput!) {
                createLeadReceiver(input: $input){
                    id
                }
            }',
            [
                'input' => $input,
            ]
        );
        $id = $response->json('data.createLeadReceiver.id');
        $this->graphQL(
            '{
                leadReceivers{
                    data {
                        id
                    }   
                }
            }'
        )->assertJsonStructure([
            'data' => [
                'leadReceivers' => [
                    'data' => [
                        '*' => [
                            'id',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testSearchLeadReceivers()
    {
        $leadRotation = LeadRotation::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'name' => 'Lead Rotation',
            'hits' => 1,
            'leads_rotations_email' => '',
        ]);
        $leadType = LeadType::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'name' => 'Lead Type',
            'description' => 'Lead Type Description',
            'is_active' => true,
            'uuid' => Str::uuid(),
        ]);
        $leadSource = LeadSource::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'name' => 'Lead Source',
            'description' => 'Lead Source Description',
            'is_active' => true,
            'uuid' => Str::uuid(),
            'leads_types_id' => $leadType->getId(),
        ]);
        $name = 'LeadReceiver-' . fake()->unique()->uuid();
        $input = [
            'name' => $name,
            'agents_id' => auth()->user()->getId(),
            'is_default' => true,
            'rotations_id' => $leadRotation->getId(),
            'source_name' => 'source',
            'lead_sources_id' => $leadSource->getId(),
            'lead_types_id' => $leadType->getId(),
            'template' => 'template',
        ];
        $this->graphQL(
            'mutation createLeadReceiver($input: LeadReceiverInput!) {
                createLeadReceiver(input: $input){
                    id
                }
            }',
            [
                'input' => $input,
            ]
        );
        $response = $this->graphQL(
            'query leadReceivers($search: String){ leadReceivers(search:$search){ data { name } } }',
            ['search' => $name]
        )->assertJsonStructure(['data' => ['leadReceivers' => ['data' => ['*' => ['name']]]]])
            ->decodeResponseJson()->json;
        $names = array_column(json_decode($response, true)['data']['leadReceivers']['data'], 'name');
        $this->assertContains($name, $names);
    }

    public function testLeadReceiversCanBeOrderedByIsDefault(): void
    {
        $this->createReceiver('ReceiverDefault-' . fake()->unique()->uuid(), true);
        $this->createReceiver('ReceiverRegular-' . fake()->unique()->uuid(), false);

        $query = '
            query leadReceivers($orderBy: [QueryLeadReceiversOrderByOrderByClause!]) {
                leadReceivers(orderBy: $orderBy) {
                    data {
                        name
                        is_default
                    }
                }
            }
        ';

        $descending = $this->graphQL($query, [
            'orderBy' => [['column' => 'IS_DEFAULT', 'order' => 'DESC']],
        ])->assertOk()->json('data.leadReceivers.data');

        $ascending = $this->graphQL($query, [
            'orderBy' => [['column' => 'IS_DEFAULT', 'order' => 'ASC']],
        ])->assertOk()->json('data.leadReceivers.data');

        $this->assertTrue($descending[0]['is_default']);
        $this->assertFalse($ascending[0]['is_default']);
    }

    protected function createReceiver(string $name, bool $isDefault): void
    {
        $this->graphQL(
            'mutation createLeadReceiver($input: LeadReceiverInput!) {
                createLeadReceiver(input: $input) {
                    id
                }
            }',
            [
                'input' => [
                    'name' => $name,
                    'agents_id' => auth()->user()->getId(),
                    'is_default' => $isDefault,
                    'rotations_id' => $this->rotationId(),
                    'source_name' => 'source',
                    'lead_sources_id' => 0,
                    'lead_types_id' => 0,
                ],
            ]
        )->assertOk();
    }

    private function rotationId(): int
    {
        return LeadRotation::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'name' => 'Lead Rotation',
            'hits' => 1,
            'leads_rotations_email' => '',
        ])->getId();
    }
}
