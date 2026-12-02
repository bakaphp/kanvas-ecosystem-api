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
        'default' => ['address' => '165, 178 & 181 New County Rd, Thomaston, ME 04861'],
        'toyota' => [
            'name' => 'Shepard Toyota',
            'address' => "181 New County Rd\nThomaston, ME 04861",
            'phone' => '12075948424',
            'website' => 'https://www.shepardtoyota.com/',
        ],
        'select' => [
            'name' => 'Shepard Select',
            'phone' => '207-593-8966',
            'website' => 'shepardselectcars.com',
        ],
    ];

    public function testTheLeadsTagPicksTheLot(): void
    {
        $signature = CompanyEmailSignature::for($this->company(self::LOTS), $this->signer(), ['hot-lead', 'toyota', 'select']);

        $this->assertSame('toyota', $signature->lot);
        $this->assertSame('Shepard Toyota', $signature->companyName);
        $this->assertSame("181 New County Rd\nThomaston, ME 04861", $signature->address);
        $this->assertSame(['207-594-8424'], $signature->phones);
        $this->assertSame(['https://www.shepardtoyota.com/'], $signature->websites);
        $this->assertSame('Jane Rep', $signature->name);
        $this->assertSame('Internet Sales', $signature->title);
        $this->assertSame('Cheers,', $signature->signoff);
    }

    public function testAValueTheLotLacksFallsToTheDefaultThenTheCompany(): void
    {
        $signature = CompanyEmailSignature::for($this->company(self::LOTS), $this->signer(), ['select']);

        $this->assertSame('select', $signature->lot);
        $this->assertSame('165, 178 & 181 New County Rd, Thomaston, ME 04861', $signature->address);
        $this->assertSame(['207-593-8966'], $signature->phones);

        $onlyDefault = CompanyEmailSignature::for($this->company(['default' => []]), $this->signer());

        $this->assertSame('Shepard Auto', $onlyDefault->companyName);
        $this->assertSame("1 Main St\nThomaston, ME 04861", $onlyDefault->address);
        $this->assertSame(['207-555-0100'], $onlyDefault->phones);
    }

    public function testWithNoLotMatchedTheDefaultListsEveryLotsPhoneAndWebsite(): void
    {
        $signature = CompanyEmailSignature::for($this->company(self::LOTS), $this->signer(signoff: null), ['cdjr']);

        $this->assertNull($signature->lot);
        $this->assertSame('Shepard Auto', $signature->companyName);
        $this->assertSame(['207-594-8424', '207-593-8966'], $signature->phones);
        $this->assertSame(['https://www.shepardtoyota.com/', 'shepardselectcars.com'], $signature->websites);
        $this->assertSame(CompanyEmailSignature::DEFAULT_SIGNOFF, $signature->signoff);
    }

    public function testAMatchedLotWithNoPhoneFallsToTheCompanysNotToEveryLots(): void
    {
        $lots = self::LOTS + ['cdjr' => ['name' => 'Shepard CDJR']];
        $signature = CompanyEmailSignature::for($this->company($lots), $this->signer(), ['cdjr']);

        $this->assertSame('Shepard CDJR', $signature->companyName);
        $this->assertSame(['207-555-0100'], $signature->phones);
        $this->assertSame(['https://www.shepardauto.com'], $signature->websites);
    }

    public function testACompanyWithoutTheMapSignsWithItsOwnData(): void
    {
        foreach ([null, 'not json', []] as $setting) {
            $signature = CompanyEmailSignature::for($this->company($setting), $this->signer(), ['toyota']);

            $this->assertNull($signature->lot);
            $this->assertSame('Jane Rep', $signature->name);
            $this->assertSame('Shepard Auto', $signature->companyName);
            $this->assertSame("1 Main St\nThomaston, ME 04861", $signature->address);
            $this->assertSame(['207-555-0100'], $signature->phones);
            $this->assertSame(['https://www.shepardauto.com'], $signature->websites);
        }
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
        $this->assertStringContainsString('181 New County Rd<br>Thomaston, ME 04861', $html);
        $this->assertStringContainsString('href="tel:2075948424"', $html);
        $this->assertStringContainsString('href="https://www.shepardtoyota.com/"', $html);
        $this->assertStringContainsString('>shepardtoyota.com</a>', $html);
        $this->assertStringContainsString('src="https://example.com/jane.png"', $html);
        $this->assertStringNotContainsString("\n", $html);
    }

    public function testNoPhotoOmitsImageAndDividerAndAnUnschemedWebsiteIsLinkedOverHttps(): void
    {
        $html = CompanyEmailSignature::for($this->company(self::LOTS), $this->signer(), ['select'])->toHtml();

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('background-color: #dddddd', $html);
        $this->assertStringContainsString('href="https://shepardselectcars.com"', $html);
    }

    public function testThePlainTextPartCarriesTheSameLines(): void
    {
        $text = CompanyEmailSignature::for($this->company(self::LOTS), $this->signer(), ['toyota'])->toText();

        $this->assertSame(
            "Cheers,\nJane Rep\nInternet Sales\nShepard Toyota\n181 New County Rd\nThomaston, ME 04861\n"
            . "Sales: 207-594-8424\nhttps://www.shepardtoyota.com/",
            $text
        );
    }

    private function company(mixed $setting): Companies
    {
        $company = Mockery::mock(Companies::class)->makePartial();
        $company->setRawAttributes([
            'name' => 'Shepard Auto',
            'phone' => '+1 (207) 555-0100',
            'website' => 'https://www.shepardauto.com',
            'address' => '1 Main St',
            'city' => 'Thomaston',
            'state' => 'ME',
            'zip' => '04861',
        ]);
        $company->shouldReceive('get')->with(CompanyEmailSignature::SETTING)->andReturn($setting);

        return $company;
    }

    private function signer(?string $signoff = 'Cheers,', ?string $photoUrl = null): Users
    {
        $photo = null;

        if ($photoUrl !== null) {
            $file = new Filesystem();
            $file->url = $photoUrl;
            $photo = new FilesystemEntities();
            $photo->setRelation('filesystem', $file);
        }

        $user = Mockery::mock(Users::class);
        $user->shouldReceive('get')->with(CompanyEmailSignature::SIGNOFF_SETTING)->andReturn($signoff);
        $user->shouldReceive('get')->with(CompanyEmailSignature::TITLE_SETTING)->andReturn('Internet Sales');
        $user->shouldReceive('fullName')->andReturn('Jane Rep');
        $user->shouldReceive('getFileByName')->with('photo')->andReturn($photo);
        $user->shouldNotReceive('getPhoto');

        return $user;
    }
}
