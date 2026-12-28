<?php

declare(strict_types=1);

namespace Tests\Unit;

use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Notifications\Support\CompanyEmailSignature;
use Kanvas\Notifications\Support\UserEmailSignature;
use Kanvas\Users\Models\Users;
use Mockery;
use Tests\TestCaseUnit;

final class CompanyEmailSignatureTest extends TestCaseUnit
{
    private const array LOTS = [
        'default' => ['address' => '10, 20 & 30 Harbor Rd, Springfield, ME 04000'],
        'toyota' => [
            'name' => 'Example Toyota',
            'address' => "30 Harbor Rd\nSpringfield, ME 04000",
            'phone' => '12075550111',
            'website' => 'https://www.toyota.example.com/',
        ],
        'select' => [
            'name' => 'Example Select',
            'phone' => '207-555-0122',
            'website' => 'select.example.com',
        ],
    ];

    public function testTheLeadsTagPicksTheLot(): void
    {
        $signature = CompanyEmailSignature::for(
            $this->company(self::LOTS),
            $this->signer(),
            ['hot-lead', 'toyota', 'select']
        );

        $this->assertSame('toyota', $signature->lot);
        $this->assertSame('Example Toyota', $signature->companyName);
        $this->assertSame("30 Harbor Rd\nSpringfield, ME 04000", $signature->address);
        $this->assertSame(['207-555-0111'], $signature->phones);
        $this->assertSame(['https://www.toyota.example.com/'], $signature->websites);
        $this->assertSame('Jane Rep', $signature->name);
        $this->assertSame('Internet Sales', $signature->title);
        $this->assertSame('Cheers,', $signature->signoff);
    }

    public function testAValueTheLotLacksFallsToTheDefaultThenTheCompany(): void
    {
        $signature = CompanyEmailSignature::for($this->company(self::LOTS), $this->signer(), ['select']);

        $this->assertSame('select', $signature->lot);
        $this->assertSame('10, 20 & 30 Harbor Rd, Springfield, ME 04000', $signature->address);
        $this->assertSame(['207-555-0122'], $signature->phones);

        $onlyDefault = CompanyEmailSignature::for($this->company(['default' => []]), $this->signer());

        $this->assertSame('Example Auto', $onlyDefault->companyName);
        $this->assertSame("1 Main St\nSpringfield, ME 04000", $onlyDefault->address);
        $this->assertSame(['207-555-0100'], $onlyDefault->phones);
    }

    public function testWithNoLotMatchedTheDefaultListsEveryLotsPhoneAndWebsite(): void
    {
        $signature = CompanyEmailSignature::for($this->company(self::LOTS), $this->signer(signoff: null), ['cdjr']);

        $this->assertNull($signature->lot);
        $this->assertSame('Example Auto', $signature->companyName);
        $this->assertSame(['207-555-0111', '207-555-0122'], $signature->phones);
        $this->assertSame(['https://www.toyota.example.com/', 'select.example.com'], $signature->websites);
        $this->assertSame(CompanyEmailSignature::DEFAULT_SIGNOFF, $signature->signoff);
    }

    public function testAMatchedLotWithNoPhoneFallsToTheCompanysNotToEveryLots(): void
    {
        $lots = self::LOTS + ['cdjr' => ['name' => 'Example CDJR']];
        $signature = CompanyEmailSignature::for($this->company($lots), $this->signer(), ['cdjr']);

        $this->assertSame('Example CDJR', $signature->companyName);
        $this->assertSame(['207-555-0100'], $signature->phones);
        $this->assertSame(['https://www.example.com'], $signature->websites);
    }

    public function testACompanyWithoutTheMapSignsWithItsOwnData(): void
    {
        foreach ([null, 'not json', []] as $setting) {
            $signature = CompanyEmailSignature::for($this->company($setting), $this->signer(), ['toyota']);

            $this->assertNull($signature->lot);
            $this->assertSame('Jane Rep', $signature->name);
            $this->assertSame('Example Auto', $signature->companyName);
            $this->assertSame("1 Main St\nSpringfield, ME 04000", $signature->address);
            $this->assertSame(['207-555-0100'], $signature->phones);
            $this->assertSame(['https://www.example.com'], $signature->websites);
        }
    }

    public function testACompanyHasItsOwnDataWithAnAddressAPhoneOrAWebsite(): void
    {
        $this->assertTrue(CompanyEmailSignature::hasOwnDataFor($this->company(null)));

        $own = ['address' => '1 Main St', 'city' => 'Springfield', 'phone' => '207-555-0100', 'website' => 'example.com'];

        foreach ($own as $field => $value) {
            $company = new Companies();
            $company->setRawAttributes(['name' => 'Example Auto', $field => $value]);

            $this->assertTrue(CompanyEmailSignature::hasOwnDataFor($company), $field);
        }

        $bare = new Companies();
        $bare->setRawAttributes(['name' => 'Example Auto', 'phone' => '  ', 'website' => '']);

        $this->assertFalse(CompanyEmailSignature::hasOwnDataFor($bare));
    }

    public function testASendWithoutASignerBuildsNothing(): void
    {
        $this->assertNull(CompanyEmailSignature::for($this->company(self::LOTS), null, ['toyota']));
        $this->assertNull(CompanyEmailSignature::for($this->company(null), null));
        $this->assertFalse(CompanyEmailSignature::isConfiguredFor($this->company(null)));
        $this->assertTrue(CompanyEmailSignature::isConfiguredFor($this->company(json_encode(self::LOTS))));
    }

    public function testRendersTheSignatureEscapedOnOneLineWithTheMarker(): void
    {
        $lots = ['toyota' => ['name' => 'A & B <script>alert(1)</script>'] + self::LOTS['toyota']];
        $signature = CompanyEmailSignature::for(
            $this->company($lots),
            $this->signer(photoUrl: 'https://example.com/jane.png'),
            ['toyota']
        );
        $html = $signature->toHtml();

        $this->assertStringContainsString(UserEmailSignature::MARKER, $html);
        $this->assertStringContainsString('Cheers,', $html);
        $this->assertStringContainsString('Jane Rep', $html);
        $this->assertStringContainsString('Internet Sales', $html);
        $this->assertStringContainsString('A &amp; B &lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('30 Harbor Rd<br>Springfield, ME 04000', $html);
        $this->assertStringContainsString('href="tel:2075550111"', $html);
        $this->assertStringContainsString('href="https://www.toyota.example.com/"', $html);
        $this->assertStringContainsString('>toyota.example.com</a>', $html);
        $this->assertStringContainsString('src="https://example.com/jane.png"', $html);
        $this->assertStringNotContainsString("\n", $html);
    }

    public function testNoPhotoOmitsImageAndDividerAndAnUnschemedWebsiteIsLinkedOverHttps(): void
    {
        $html = CompanyEmailSignature::for($this->company(self::LOTS), $this->signer(), ['select'])->toHtml();

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('background-color: #dddddd', $html);
        $this->assertStringContainsString('href="https://select.example.com"', $html);
    }

    public function testThePlainTextPartCarriesTheSameLines(): void
    {
        $text = CompanyEmailSignature::for($this->company(self::LOTS), $this->signer(), ['toyota'])->toText();

        $this->assertSame(
            "Cheers,\nJane Rep\nInternet Sales\nExample Toyota\n30 Harbor Rd\nSpringfield, ME 04000\n"
            . "Sales: 207-555-0111\nhttps://www.toyota.example.com/",
            $text
        );
    }

    public function testAPersonSigningTheirOwnEmailShowsTheirPhoneBeforeTheCompanys(): void
    {
        $withPhone = $this->signer(phone: '+1 (207) 555-0199');

        foreach ([[self::LOTS, ['toyota']], [self::LOTS, []], [null, []]] as [$setting, $tags]) {
            $signature = CompanyEmailSignature::for($this->company($setting), $withPhone, $tags, signerPhoneFirst: true);

            $this->assertSame(['207-555-0199'], $signature->phones);
        }

        $this->assertStringContainsString(
            'href="tel:2075550199"',
            CompanyEmailSignature::for($this->company(null), $withPhone, signerPhoneFirst: true)->toHtml()
        );
    }

    public function testAPersonWithNoPhoneShowsTheCompanys(): void
    {
        foreach ([null, '', '   '] as $phone) {
            $signer = $this->signer(phone: $phone);

            $this->assertSame(
                ['207-555-0111'],
                CompanyEmailSignature::for($this->company(self::LOTS), $signer, ['toyota'], signerPhoneFirst: true)->phones
            );
            $this->assertSame(
                ['207-555-0100'],
                CompanyEmailSignature::for($this->company(null), $signer, signerPhoneFirst: true)->phones
            );
        }
    }

    public function testTheAgentsSignerKeepsTheCompanysPhone(): void
    {
        $signature = CompanyEmailSignature::for(
            $this->company(self::LOTS),
            $this->signer(phone: '207-555-0199'),
            ['toyota']
        );

        $this->assertSame(['207-555-0111'], $signature->phones);
    }

    private function company(mixed $setting): Companies
    {
        $company = Mockery::mock(Companies::class)->makePartial();
        $company->setRawAttributes([
            'name' => 'Example Auto',
            'phone' => '+1 (207) 555-0100',
            'website' => 'https://www.example.com',
            'address' => '1 Main St',
            'city' => 'Springfield',
            'state' => 'ME',
            'zip' => '04000',
        ]);
        $company->shouldReceive('get')->with(CompanyEmailSignature::SETTING)->andReturn($setting);

        return $company;
    }

    private function signer(?string $signoff = 'Cheers,', ?string $photoUrl = null, ?string $phone = null): Users
    {
        $photo = null;

        if ($photoUrl !== null) {
            $file = new Filesystem();
            $file->url = $photoUrl;
            $photo = new FilesystemEntities();
            $photo->setRelation('filesystem', $file);
        }

        $user = Mockery::mock(Users::class)->makePartial();
        $user->setRawAttributes(['phone_number' => $phone]);
        $user->shouldReceive('get')->with(CompanyEmailSignature::SIGNOFF_SETTING)->andReturn($signoff);
        $user->shouldReceive('get')->with(CompanyEmailSignature::TITLE_SETTING)->andReturn('Internet Sales');
        $user->shouldReceive('fullName')->andReturn('Jane Rep');
        $user->shouldReceive('getFileByName')->with('photo')->andReturn($photo);
        $user->shouldNotReceive('getPhoto');

        return $user;
    }
}
