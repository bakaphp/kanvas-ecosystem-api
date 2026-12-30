<?php

declare(strict_types=1);

namespace Tests\GraphQL\Guild;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Tests\TestCase;

class LeadCampaignTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = [null, 'crm'];

    private function campaign(Companies $company, string $subject): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = app(Apps::class)->getId();
        $campaign->companies_id = $company->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'email';
        $campaign->subject = $subject;
        $campaign->message = 'Batch body';
        $campaign->status = CampaignStatusEnum::SENT->value;
        $campaign->total_recipients = 2;
        $campaign->sent_count = 2;
        $campaign->opened_count = 1;
        $campaign->saveOrFail();

        return $campaign;
    }

    public function testListsTheCompanysCampaignsWithTheirRecipientsAndOpens(): void
    {
        $company = auth()->user()->getCurrentCompany();
        $campaign = $this->campaign($company, 'Mine ' . uniqid());

        $opened = CampaignRecipient::pending($campaign, leadId: null, peopleId: null);
        $opened->status = CampaignRecipientStatusEnum::OPENED->value;
        $opened->destination = 'opened@example.com';
        $opened->sent_at = Carbon::now();
        $opened->opened_at = Carbon::now();
        $opened->open_count = 2;
        $opened->saveOrFail();

        $unopened = CampaignRecipient::pending($campaign, leadId: null, peopleId: null);
        $unopened->status = CampaignRecipientStatusEnum::SENT->value;
        $unopened->destination = 'unopened@example.com';
        $unopened->saveOrFail();

        $response = $this->graphQL('
            query($id: Mixed) {
                leadCampaigns(where: { column: ID, operator: EQ, value: $id }) {
                    data {
                        id
                        subject
                        sent_count
                        opened_count
                        recipients(where: { column: STATUS, operator: EQ, value: "opened" }) {
                            data { destination status opened_at open_count }
                            paginatorInfo { total }
                        }
                    }
                }
            }
        ', ['id' => $campaign->getId()])->assertSuccessful();

        $data = $response->json('data.leadCampaigns.data');
        $this->assertCount(1, $data, json_encode($response->json()));
        $this->assertSame($campaign->subject, $data[0]['subject']);
        $this->assertSame(1, $data[0]['opened_count']);
        $this->assertSame(1, $data[0]['recipients']['paginatorInfo']['total']);
        $this->assertSame('opened@example.com', $data[0]['recipients']['data'][0]['destination']);
        $this->assertSame(2, $data[0]['recipients']['data'][0]['open_count']);
        $this->assertNotNull($data[0]['recipients']['data'][0]['opened_at']);
    }

    public function testLegacyLeadAndTemplateOnlyUserCampaignsListTogetherWithTheirMessage(): void
    {
        $company = auth()->user()->getCurrentCompany();
        $legacy = $this->campaign($company, 'Legacy ' . uniqid());

        $userCampaign = $this->campaign($company, 'Users ' . uniqid());
        $userCampaign->message = '';
        $userCampaign->recipient_type = RecipientTypeEnum::USER;
        $userCampaign->saveOrFail();

        $recipient = CampaignRecipient::pending($userCampaign, leadId: null, peopleId: null);
        $recipient->recipient_type = RecipientTypeEnum::USER;
        $recipient->recipient_id = auth()->user()->getId();
        $recipient->destination = 'user@example.com';
        $recipient->status = CampaignRecipientStatusEnum::DELIVERED->value;
        $recipient->delivered_at = Carbon::now();
        $recipient->saveOrFail();

        $response = $this->graphQL('
            query($ids: Mixed) {
                leadCampaigns(where: { column: ID, operator: IN, value: $ids }, orderBy: [{ column: ID, order: ASC }]) {
                    data {
                        id
                        message
                        recipient_type
                        recipients {
                            data { delivered_at user { id } }
                        }
                    }
                }
            }
        ', ['ids' => [$legacy->getId(), $userCampaign->getId()]])->assertSuccessful();

        $data = $response->json('data.leadCampaigns.data');
        $this->assertCount(2, $data, json_encode($response->json()));
        $this->assertSame('Batch body', $data[0]['message']);
        $this->assertSame('lead', $data[0]['recipient_type']);
        $this->assertSame('', $data[1]['message']);
        $this->assertSame('user', $data[1]['recipient_type']);
        $this->assertNotNull($data[1]['recipients']['data'][0]['delivered_at']);
        $this->assertSame(
            (string) auth()->user()->getId(),
            (string) $data[1]['recipients']['data'][0]['user']['id']
        );
    }

    public function testAnotherCompanysCampaignIsNotListed(): void
    {
        $other = $this->campaign(Companies::factory()->create(), 'Theirs ' . uniqid());

        $response = $this->graphQL('
            query($id: Mixed) {
                leadCampaigns(where: { column: ID, operator: EQ, value: $id }) {
                    data { id }
                }
            }
        ', ['id' => $other->getId()])->assertSuccessful();

        $this->assertSame([], $response->json('data.leadCampaigns.data'), json_encode($response->json()));
    }

    public function testARecipientUserExposesOnlyItsNameAndEmail(): void
    {
        $response = $this->graphQL('
            query {
                leadCampaigns {
                    data { recipients { data { user { id firstname lastname email dob roles { name } } } } }
                }
            }
        ');

        $messages = implode(' ', array_column((array) $response->json('errors'), 'message'));
        $this->assertStringContainsString('dob', $messages);
        $this->assertStringContainsString('roles', $messages);
        $this->assertStringContainsString('LeadCampaignRecipientUser', $messages);
    }
}
