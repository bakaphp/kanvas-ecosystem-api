<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Services\FileColumnReader;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\FindPeopleBulkTool;
use Kanvas\Users\Models\Users;
use Override;
use Tests\TestCase;
use Tests\Traits\MakesFilesystemRows;

final class FindPeopleBulkToolTest extends TestCase
{
    use DatabaseTransactions;
    use MakesFilesystemRows;

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem'];

    private Apps $currentApp;
    private Companies $currentCompany;
    private Users $actingUser;
    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currentApp = app(Apps::class);
        $this->actingUser = static::$cachedUser;
        $this->currentCompany = $this->actingUser->getCurrentCompany();
        $this->tag = 'Bulk' . uniqid();
    }

    public function test_resolves_a_whole_list_in_one_call_preserving_order(): void
    {
        $jorgelina = $this->makePerson('Jorgelina' . $this->tag, 'Duran' . $this->tag);
        $sandra = $this->makePerson('Sandra' . $this->tag, 'Pichardo' . $this->tag);

        $result = $this->tool()->__invoke(
            names: sprintf(
                'Jorgelina%1$s Duran%1$s, Sandra%1$s Pichardo%1$s, Noexiste%1$s Persona%1$s',
                $this->tag,
            ),
        );

        $this->assertSame(3, $result['searched']);
        $this->assertSame(2, $result['matched']);
        $this->assertCount(3, $result['results']);

        $this->assertTrue($result['results'][0]['found']);
        $this->assertSame((int) $jorgelina->getId(), $result['results'][0]['matches'][0]['person_id']);

        $this->assertTrue($result['results'][1]['found']);
        $this->assertSame((int) $sandra->getId(), $result['results'][1]['matches'][0]['person_id']);

        $this->assertFalse($result['results'][2]['found']);
        $this->assertSame([], $result['results'][2]['matches']);
        $this->assertContains('Noexiste' . $this->tag . ' Persona' . $this->tag, $result['not_found']);
    }

    /**
     * The CSV that triggered this tool carried accents and second surnames the CRM row does not
     * ("Madelin C. Álvarez del Jesús" vs a stored "Madelin Alvarez"), so matching folds accents and
     * scores on shared tokens rather than requiring the strings to be equal.
     */
    public function test_matches_across_accents_extra_surnames_and_word_order(): void
    {
        $person = $this->makePerson('Madelin' . $this->tag, 'Alvarez' . $this->tag);

        $result = $this->tool()->__invoke(
            names: sprintf('Madelin%1$s C. Álvarez%1$s del Jesús', $this->tag),
        );

        $this->assertTrue($result['results'][0]['found']);
        $this->assertSame((int) $person->getId(), $result['results'][0]['matches'][0]['person_id']);
    }

    public function test_a_single_shared_first_name_is_not_a_match(): void
    {
        $this->makePerson('Sandra' . $this->tag, 'Pichardo' . $this->tag);

        $result = $this->tool()->__invoke(names: 'Sandra' . $this->tag . ' Rodriguez' . $this->tag);

        $this->assertFalse($result['results'][0]['found']);
    }

    public function test_returns_contact_details_for_a_match(): void
    {
        $person = $this->makePerson('Camila' . $this->tag, 'Fermin' . $this->tag);
        $email = 'camila-' . uniqid() . '@x.test';
        $person->addEmail($email, 0, 0);

        $result = $this->tool()->__invoke(names: 'Camila' . $this->tag . ' Fermin' . $this->tag);

        $match = $result['results'][0]['matches'][0];
        $this->assertSame((int) $person->getId(), $match['person_id']);
        $this->assertSame($email, $match['email']);
        $this->assertSame(2, $match['matched_tokens']);
    }

    /**
     * Two contacts for one person, the older with only an email: asked for one match, the agent must
     * get the one it can call.
     */
    public function test_a_tie_puts_the_person_with_a_phone_first(): void
    {
        $emailOnly = $this->makePerson('Maximo' . $this->tag, 'Castro' . $this->tag);
        $emailOnly->addEmail('maximo-' . uniqid() . '@x.test');
        $withPhone = $this->makePerson('Maximo' . $this->tag, 'Castro' . $this->tag);
        $withPhone->addPhone('8095550177');

        $result = $this->tool()->__invoke(
            names: 'Maximo' . $this->tag . ' Castro' . $this->tag,
            max_matches_per_name: 1,
        );

        $this->assertSame((int) $withPhone->getId(), $result['results'][0]['matches'][0]['person_id']);
        $this->assertNotNull($result['results'][0]['matches'][0]['phone']);
    }

    public function test_a_tie_without_phones_puts_the_latest_updated_first(): void
    {
        $older = $this->makePerson('Maximo' . $this->tag, 'Castro' . $this->tag);
        $newer = $this->makePerson('Maximo' . $this->tag, 'Castro' . $this->tag);
        $older->forceFill(['updated_at' => now()->subDays(2)])->saveQuietly();
        $newer->forceFill(['updated_at' => now()->subDay()])->saveQuietly();

        $result = $this->tool()->__invoke(names: 'Maximo' . $this->tag . ' Castro' . $this->tag);

        $ids = array_column($result['results'][0]['matches'], 'person_id');
        $this->assertSame([(int) $newer->getId(), (int) $older->getId()], $ids);
    }

    public function test_a_better_match_still_wins_over_a_phone(): void
    {
        $exact = $this->makePerson('Maximo' . $this->tag, 'Castro' . $this->tag);
        $partial = $this->makePerson('Maximo' . $this->tag, 'Other' . $this->tag);
        $partial->addPhone('8095550178');

        $result = $this->tool()->__invoke(names: 'Maximo' . $this->tag . ' Castro' . $this->tag);

        $this->assertSame((int) $exact->getId(), $result['results'][0]['matches'][0]['person_id']);
    }

    public function test_does_not_leak_people_from_another_company(): void
    {
        $otherCompany = Companies::factory()->create();
        $foreign = People::factory()
            ->withAppId($this->currentApp->getId())
            ->withCompanyId($otherCompany->getId())
            ->withUserId($this->actingUser->getId())
            ->create(['firstname' => 'Foreign' . $this->tag, 'lastname' => 'Person' . $this->tag]);

        $result = $this->tool()->__invoke(names: 'Foreign' . $this->tag . ' Person' . $this->tag);

        $this->assertFalse($result['results'][0]['found']);
        $this->assertNotContains(
            (int) $foreign->getId(),
            array_column($result['results'][0]['matches'], 'person_id'),
        );
    }

    public function test_duplicate_names_collapse_to_one_lookup(): void
    {
        $this->makePerson('Repeated' . $this->tag, 'Contact' . $this->tag);

        $result = $this->tool()->__invoke(
            names: sprintf('Repeated%1$s Contact%1$s, repeated%1$s contact%1$s', $this->tag),
        );

        $this->assertSame(1, $result['searched']);
    }

    public function test_blank_input_returns_an_actionable_error(): void
    {
        $result = $this->tool()->__invoke(names: '  ,  , ');

        $this->assertSame(0, $result['searched']);
        $this->assertArrayHasKey('error', $result);
    }

    public function test_matches_by_email_whatever_its_case(): void
    {
        $person = $this->makePerson('Emailed' . $this->tag, 'Person' . $this->tag);
        $email = 'bulk-' . uniqid() . '@x.test';
        $person->addEmail($email, 0, 0);

        $result = $this->tool()->__invoke(names: strtoupper($email) . ', nobody-' . uniqid() . '@x.test');

        $this->assertSame(2, $result['searched']);
        $this->assertSame(1, $result['matched']);
        $this->assertSame((int) $person->getId(), $result['results'][0]['matches'][0]['person_id']);
        $this->assertSame('email', $result['results'][0]['matches'][0]['matched_on']);
        $this->assertFalse($result['results'][1]['found']);
    }

    public function test_matches_by_phone_with_or_without_formatting_and_country_code(): void
    {
        $person = $this->makePerson('Phoned' . $this->tag, 'Person' . $this->tag);
        $national = '809' . random_int(2000000, 9999999);
        $person->addPhone('+1' . $national, 1, 0);

        $formatted = sprintf('(%s) %s-%s', substr($national, 0, 3), substr($national, 3, 3), substr($national, 6));
        $result = $this->tool()->__invoke(names: $formatted);

        $this->assertTrue($result['results'][0]['found']);
        $this->assertSame((int) $person->getId(), $result['results'][0]['matches'][0]['person_id']);
        $this->assertSame('phone', $result['results'][0]['matches'][0]['matched_on']);
    }

    /** Compared on the last ten digits, as a contact is when it is stored, so no country code is special. */
    public function test_matches_a_phone_stored_with_a_country_code_that_is_not_one(): void
    {
        $person = $this->makePerson('Abroad' . $this->tag, 'Person' . $this->tag);
        $local = '6' . random_int(10000000, 99999999);
        $person->addPhone('34' . $local, 1, 0);

        $result = $this->tool()->__invoke(names: sprintf('+34 %s-%s', substr($local, 0, 3), substr($local, 3)));

        $this->assertTrue($result['results'][0]['found']);
        $this->assertSame((int) $person->getId(), $result['results'][0]['matches'][0]['person_id']);
    }

    /** The other file tests swap the bytes in; this one takes the real read as far as it goes without a bucket. */
    public function test_a_file_too_large_to_read_is_refused_by_the_real_reader(): void
    {
        $file = $this->makeFilesystemRow($this->currentCompany->getId(), 'huge.csv');
        $file->size = (string) (FileColumnReader::MAX_BYTES + 1);
        $file->saveOrFail();

        $result = $this->tool()->__invoke(filesystem_id: (int) $file->getId(), column: 'Email');

        $this->assertStringContainsString('larger than 10 MB', $result['error']);
    }

    public function test_a_mixed_list_matches_each_value_as_what_it_is(): void
    {
        $byName = $this->makePerson('Mixedname' . $this->tag, 'Person' . $this->tag);
        $byEmail = $this->makePerson('Mixedemail' . $this->tag, 'Person' . $this->tag);
        $email = 'mixed-' . uniqid() . '@x.test';
        $byEmail->addEmail($email, 0, 0);

        $result = $this->tool()->__invoke(
            names: sprintf('%s, Mixedname%2$s Person%2$s', $email, $this->tag),
        );

        $this->assertSame((int) $byEmail->getId(), $result['results'][0]['matches'][0]['person_id']);
        $this->assertSame((int) $byName->getId(), $result['results'][1]['matches'][0]['person_id']);
    }

    public function test_an_email_of_another_company_is_not_found(): void
    {
        $otherCompany = Companies::factory()->create();
        $foreign = People::factory()
            ->withAppId($this->currentApp->getId())
            ->withCompanyId($otherCompany->getId())
            ->withUserId($this->actingUser->getId())
            ->create(['firstname' => 'Foreign' . $this->tag, 'lastname' => 'Email' . $this->tag]);
        $email = 'foreign-' . uniqid() . '@x.test';
        $foreign->addEmail($email, 0, 0);

        $result = $this->tool()->__invoke(names: $email);

        $this->assertFalse($result['results'][0]['found']);
    }

    public function test_reads_the_list_from_a_column_of_an_attached_file(): void
    {
        $person = $this->makePerson('Fromfile' . $this->tag, 'Person' . $this->tag);
        $email = 'file-' . uniqid() . '@x.test';
        $person->addEmail($email, 0, 0);
        $missing = 'absent-' . uniqid() . '@x.test';

        $file = $this->makeFilesystemRow($this->currentCompany->getId(), 'pendientes.csv');
        $tool = $this->toolReading("Persona;\xC1rea;Email\nAna;Ventas;{$email}\nLuis;;\nEva;IT;{$missing}\n");

        $result = $tool->__invoke(filesystem_id: (int) $file->getId(), column: 'email');

        $this->assertSame(2, $result['searched']);
        $this->assertSame(1, $result['matched']);
        $this->assertSame((int) $person->getId(), $result['results'][0]['matches'][0]['person_id']);
        $this->assertSame([$missing], $result['not_found']);
    }

    /** The whole point of reading the file here: the model is told the totals, not handed the rows. */
    public function test_a_long_file_is_counted_in_full_but_listed_in_part(): void
    {
        $file = $this->makeFilesystemRow($this->currentCompany->getId(), 'long.csv');
        $rows = implode("\n", array_map(
            fn (int $i): string => sprintf('nobody-%s-%d@x.test', $this->tag, $i),
            range(1, 250),
        ));

        $result = $this->toolReading("Email\n" . $rows)
            ->__invoke(filesystem_id: (int) $file->getId(), column: 'Email');

        $this->assertSame(250, $result['searched']);
        $this->assertSame(250, $result['not_found_count']);
        $this->assertCount(100, $result['results']);
        $this->assertCount(100, $result['not_found']);
        $this->assertStringContainsString('export_records', $result['note']);
    }

    public function test_a_file_of_another_company_is_refused(): void
    {
        $foreign = $this->makeFilesystemRow(Companies::factory()->create()->getId(), 'theirs.csv');

        $result = $this->toolReading("Email\na@x.test\n")
            ->__invoke(filesystem_id: (int) $foreign->getId(), column: 'Email');

        $this->assertStringContainsString('No file with filesystem_id', $result['error']);
        $this->assertArrayNotHasKey('results', $result);
    }

    public function test_an_unknown_column_names_the_ones_the_file_has(): void
    {
        $file = $this->makeFilesystemRow($this->currentCompany->getId(), 'cols.csv');

        $result = $this->toolReading("Persona;Email\nAna;a@x.test\n")
            ->__invoke(filesystem_id: (int) $file->getId(), column: 'Correo');

        $this->assertStringContainsString('Persona, Email', $result['error']);
    }

    public function test_names_past_the_per_call_limit_are_reported_not_dropped(): void
    {
        $names = implode(',', array_map(
            fn (int $i): string => 'Overflow' . $this->tag . ' Number' . $i,
            range(1, 105),
        ));

        $result = $this->tool()->__invoke(names: $names);

        $this->assertSame(100, $result['searched']);
        $this->assertSame(5, $result['names_not_checked']);
        $this->assertStringContainsString('5 names were NOT looked up', $result['note']);
    }

    private function tool(): FindPeopleBulkTool
    {
        return new FindPeopleBulkTool()
            ->withContext($this->currentApp, $this->currentCompany, $this->actingUser);
    }

    private function toolReading(string $bytes): FindPeopleBulkTool
    {
        $tool = new class () extends FindPeopleBulkTool {
            public string $bytes = '';

            #[Override]
            protected function tenantFileBytes(Filesystem $file): string
            {
                return $this->bytes;
            }
        };
        $tool->bytes = $bytes;

        return $tool->withContext($this->currentApp, $this->currentCompany, $this->actingUser);
    }

    private function makePerson(string $first, string $last): People
    {
        return People::factory()
            ->withAppId($this->currentApp->getId())
            ->withCompanyId($this->currentCompany->getId())
            ->withUserId($this->actingUser->getId())
            ->create(['firstname' => $first, 'lastname' => $last]);
    }
}
