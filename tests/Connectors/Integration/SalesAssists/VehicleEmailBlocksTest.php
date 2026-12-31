<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\SalesAssists;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Channels\Email\EmailComposer;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\ChromeData\Enums\ConfigurationEnum;
use Kanvas\Connectors\SalesAssist\Enums\ConfigurationEnum as SalesAssistConfigurationEnum;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Connectors\SalesAssist\Services\VehicleEmailBlocks;
use Kanvas\Connectors\ShortIo\Enums\ConfigurationEnum as ShortIoConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Inventory\Attributes\Models\Attributes;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\ProductsTypes\Models\ProductsTypes;
use Kanvas\Inventory\Support\Setup as InventorySetup;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Models\VariantsChannels;
use Kanvas\Inventory\Variants\Models\VariantsWarehouses;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Notifications\Templates\Blank;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

final class VehicleEmailBlocksTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'inventory', 'workflow', 'crm', 'social', 'intelligence'];

    private const string LETTER = "Hi Sarah,\n\nHere it is.\n\n[REQUESTED VEHICLE]\n\n[SIMILAR VEHICLES]\n\nTalk soon,\nMia";

    private Apps $kanvasApp;
    private Companies $company;
    private Users $user;
    private string $body;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'sync']);
        Notification::fake();

        $this->kanvasApp = app(Apps::class);
        $this->user = auth()->user();
        $this->company = $this->user->getCurrentCompany();
        // The company is shared by the whole run: a body of its own keeps other tests' cars out.
        $this->body = 'Sedan ' . Str::random(8);

        new InventorySetup($this->kanvasApp, $this->user, $this->company)->run();
    }

    public function testTheEmailShowsTheRequestedVehicleWhereItsPlaceholderWas(): void
    {
        $vehicle = $this->vehicle('C-Class', 12958, photos: 5);

        $html = $this->emailTo($this->lead($vehicle), self::LETTER);

        $this->assertStringContainsString('2018 Mercedes-Benz C-Class C 300', $html);
        $this->assertStringContainsString('50,000 miles', $html);
        $this->assertStringContainsString('Lunar Blue', $html);
        $this->assertStringContainsString($this->photo('C-Class', 0), $html);
        $this->assertStringContainsString('<p>Here it is.</p>', $html, 'the text around it keeps its paragraphs');
        $this->assertStringNotContainsString('[REQUESTED VEHICLE]', $html);
        $this->assertStringNotContainsString('12,958', $html, 'no price is shown');
    }

    public function testTheEmailShowsEveryPhotoOfTheRequestedVehicleAndOneOfEachSimilarOne(): void
    {
        $lead = $this->lead($this->vehicle('C-Class', 12958, photos: 5));
        $this->vehicle('Civic', 18998, photos: 6);

        $html = $this->emailTo($lead, self::LETTER);

        $timesShown = fn (string $model, int $photos): array => array_map(
            fn (int $index): int => preg_match_all(
                '#<img src="[^"]*/' . preg_quote(basename($this->photo($model, $index)), '#') . '"#',
                $html
            ),
            range(0, $photos - 1)
        );
        $this->assertSame([1, 1, 1, 1, 1], $timesShown('C-Class', 5));
        $this->assertSame([1, 0, 0, 0, 0, 0], $timesShown('Civic', 6));
    }

    public function testRequestedVehicleOmitsPhotosWithUnsafeSchemes(): void
    {
        $vehicle = $this->vehicle('C-Class', 12958, photos: 0);
        $vehicle->addFileFromUrl('javascript:alert(1)//x.jpg', 'photo-0', $this->kanvasApp);
        $vehicle->addFileFromUrl('ftp://photos.example.com/y.jpg', 'photo-1', $this->kanvasApp);

        $html = $this->emailTo($this->lead($vehicle), self::LETTER);

        $this->assertStringContainsString('2018 Mercedes-Benz C-Class C 300', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('ftp://', $html);
    }

    public function testEveryPhotoOfTheRequestedVehicleOpensAtFullSize(): void
    {
        $html = $this->emailTo($this->lead($this->vehicle('C-Class', 12958, photos: 5)), self::LETTER);

        preg_match_all('#<a href="([^"]+)" target="_blank"[^>]*><img src="([^"]+)" alt="([^"]+)"#', $html, $links, PREG_SET_ORDER);
        $photos = array_map(fn (int $index): string => $this->photo('C-Class', $index), range(0, 4));
        $small = fn (string $photo): string => str_replace('1024x1024', '400x400', $photo);
        $title = '2018 Mercedes-Benz C-Class C 300';

        $this->assertSame([
            [$photos[0], $photos[0], $title],
            [$photos[1], $small($photos[1]), $title . ', photo 2'],
            [$photos[2], $small($photos[2]), $title . ', photo 3'],
            [$photos[3], $small($photos[3]), $title . ', photo 4'],
            [$photos[4], $small($photos[4]), $title . ', photo 5'],
        ], array_map(fn (array $link): array => array_slice($link, 1), $links));
    }

    public function testEveryCarLinksToItsPageOnTheCustomerSite(): void
    {
        $vehicle = $this->vehicle('C-Class', 12958);
        $civic = $this->vehicle('Civic', 18998);
        $lead = $this->lead($vehicle);
        $page = fn (Variants $car): string => 'href="https://cars.example.com/vehicle/' . $car->sku
            . '?dealer=' . Channels::getDefault($this->company, $this->kanvasApp)->uuid . '"';

        $this->company->set(ShortIoConfigurationEnum::LINK_PAGE_BASE_URL->value, 'https://cars.example.com/');

        try {
            $html = $this->emailTo($lead, self::LETTER);
            $this->assertStringContainsString($page($vehicle), $html);
            $this->assertStringContainsString($page($civic), $html);

            VariantsChannels::where('products_variants_id', $vehicle->getId())->update(['is_published' => 0]);
            $html = $this->emailTo($lead, self::LETTER);
            $this->assertStringContainsString('2018 Mercedes-Benz C-Class C 300', $html);
            $this->assertStringNotContainsString($page($vehicle), $html, 'its page would say it is gone');
        } finally {
            $this->company->del(ShortIoConfigurationEnum::LINK_PAGE_BASE_URL->value);
        }
    }

    public function testADealerWithItsOwnSiteHasItsCarsLinkedThere(): void
    {
        $vehicle = $this->vehicle('C-Class', 12958);
        $civic = $this->vehicle('Civic', 18998);
        $lead = $this->lead($vehicle);
        $page = fn (Variants $car): string => 'https://www.dealer.example.com/inventory/' . $car->sku . '/';

        $this->company->set(ShortIoConfigurationEnum::LINK_PAGE_BASE_URL->value, 'https://cars.example.com');
        $this->company->set(
            SalesAssistConfigurationEnum::VEHICLE_PAGE_URL->value,
            'https://www.dealer.example.com/inventory/{vin}/'
        );

        try {
            $html = $this->emailTo($lead, self::LETTER);
            $blocks = new VehicleEmailBlocks()->blocksFor($lead, self::LETTER);

            $this->assertStringContainsString('href="' . $page($vehicle) . '"', $html);
            $this->assertStringContainsString('href="' . $page($civic) . '"', $html);
            $this->assertStringNotContainsString('cars.example.com', $html);
            $this->assertStringEndsWith(': ' . $page($vehicle), $blocks['[REQUESTED VEHICLE]']['text']);

            $this->company->set(
                SalesAssistConfigurationEnum::VEHICLE_PAGE_URL->value,
                'https://www.dealer.example.com/{color}/{stock_number}?vin={vin}'
            );
            $this->assertStringContainsString(
                'href="https://www.dealer.example.com/Lunar%20Blue/A1234?vin=' . $vehicle->sku . '"',
                $this->emailTo($lead, self::LETTER)
            );

            $unusable = [
                'https://www.dealer.example.com' => 'every car would open the same page',
                'https://www.dealer.example.com/{site_id}/{vin}' => 'the car has no such value',
                'http://www.dealer.example.com/{vin}' => 'not https',
            ];

            foreach ($unusable as $template => $why) {
                $this->company->set(SalesAssistConfigurationEnum::VEHICLE_PAGE_URL->value, $template);
                $this->assertStringContainsString(
                    ': https://cars.example.com/vehicle/' . $vehicle->sku,
                    new VehicleEmailBlocks()->blocksFor($lead, self::LETTER)['[REQUESTED VEHICLE]']['text'],
                    $why
                );
            }
        } finally {
            $this->company->del(SalesAssistConfigurationEnum::VEHICLE_PAGE_URL->value);
            $this->company->del(ShortIoConfigurationEnum::LINK_PAGE_BASE_URL->value);
        }
    }

    #[Group('serial')]
    public function testWithNoCustomerSiteTheCarsHaveNoLink(): void
    {
        $lead = $this->lead($this->vehicle('C-Class', 12958));
        $this->vehicle('Civic', 18998);
        $site = $this->kanvasApp->get(ShortIoConfigurationEnum::APP_LINK_PAGE_BASE_URL->value);
        $this->kanvasApp->del(ShortIoConfigurationEnum::APP_LINK_PAGE_BASE_URL->value);

        try {
            $this->assertStringNotContainsString('/vehicle/', $this->emailTo($lead, self::LETTER));
        } finally {
            if ($site !== null) {
                $this->kanvasApp->set(ShortIoConfigurationEnum::APP_LINK_PAGE_BASE_URL->value, $site);
            }
        }
    }

    public function testTheRequestedVehicleShowsTheDealersCommentsAsPlainText(): void
    {
        $vehicle = $this->vehicle('C-Class', 12958);
        $vehicle->description = '<p>MOONROOF &amp; LEATHER</p><p>Call 555-0100 <script>now</script></p>';
        $vehicle->saveOrFail();
        $similar = $this->vehicle('Civic', 18998);
        $similar->description = 'Comments of the similar one';
        $similar->saveOrFail();
        $lead = $this->lead($vehicle);

        $html = $this->emailTo($lead, self::LETTER);

        $this->assertStringContainsString('Comments</div>', $html);
        $this->assertStringContainsString('MOONROOF &amp; LEATHER<br />', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('Comments of the similar one', $html);

        $vehicle->description = null;
        $vehicle->saveOrFail();

        $this->assertStringNotContainsString('Comments</div>', $this->emailTo($lead, self::LETTER));
    }

    public function testTheRequestedVehicleListsItsOptionsAndLeavesWithoutThemWhenTheyCannotBeRead(): void
    {
        $vehicle = $this->vehicle('C-Class', 12958);
        $lead = $this->lead($vehicle);
        $this->vehicle('Civic', 18998);
        $cacheKey = 'chromedata:vin:' . $vehicle->sku;

        $this->assertStringNotContainsString('Options', $this->emailTo($lead, self::LETTER), 'the dealer has no ChromeData');

        $lead->company->set(ConfigurationEnum::ACCOUNT_NUMBER->value, 'test_account');
        $lead->company->set(ConfigurationEnum::ACCOUNT_SECRET->value, 'test_secret');

        try {
            Redis::setex($cacheKey, 60, json_encode([
                'engine' => null,
                'basePrice' => null,
                'equipment' => ['Safety' => ['Back-Up Camera'], 'Exterior' => ['LED <Brakelights>']],
            ]));
            $html = $this->emailTo($lead, self::LETTER);

            $this->assertSame(1, substr_count($html, 'Back-Up Camera'), 'only the requested vehicle has the list');
            $this->assertStringContainsString('LED &lt;Brakelights&gt;', $html);

            Redis::del($cacheKey);
            $lead->company->set(ConfigurationEnum::WSDL_URL->value, '/no/such/service.wsdl');
            $html = $this->emailTo($lead, self::LETTER);

            $this->assertStringContainsString('2018 Mercedes-Benz C-Class C 300', $html);
            $this->assertStringNotContainsString('Options', $html);
        } finally {
            Redis::del($cacheKey);
            foreach ([ConfigurationEnum::ACCOUNT_NUMBER, ConfigurationEnum::ACCOUNT_SECRET, ConfigurationEnum::WSDL_URL] as $setting) {
                $lead->company->del($setting->value);
            }
        }
    }

    public function testACardHoldsNoLineBreakATemplateCouldTurnIntoSpace(): void
    {
        $blocks = new VehicleEmailBlocks()->blocksFor(
            $this->lead($this->vehicle('C-Class', 12958, photos: 5)),
            '[REQUESTED VEHICLE]'
        );

        $this->assertStringNotContainsString("\n", $blocks['[REQUESTED VEHICLE]']['html']);
    }

    public function testEachBlockSaysWhichCarsItShowsWithAllTheirPhotos(): void
    {
        $lead = $this->lead($this->vehicle('C-Class', 12958, photos: 5));
        $this->vehicle('Civic', 18998);

        $blocks = new VehicleEmailBlocks()->blocksFor($lead, self::LETTER);
        $item = fn (string $model, int $photos): array => [
            'title' => "2018 Mercedes-Benz {$model} C 300",
            'photo' => str_replace('1024x1024', '400x400', $this->photo($model, 0)),
            'photos' => array_map(fn (int $index): string => $this->photo($model, $index), range(0, $photos - 1)),
        ];

        $this->assertSame([$item('C-Class', 5)], $blocks['[REQUESTED VEHICLE]']['items']);
        $this->assertSame([$item('Civic', 1)], $blocks['[SIMILAR VEHICLES]']['items']);
    }

    public function testTheFourClosestInPriceOfTheSameBodyAreShown(): void
    {
        $lead = $this->lead($this->vehicle('C-Class', 12958));
        $this->vehicle('Camry', 24712);
        $this->vehicle('Civic', 18998);
        $this->vehicle('Crown', 32227);
        $this->vehicle('Corolla', 19998);
        $this->vehicle('Sentra', 9000);

        $this->assertSame(['Sentra', 'Civic', 'Corolla', 'Camry'], $this->similarModels($lead));
    }

    public function testACarListedFromTwoWarehousesIsSuggestedOnce(): void
    {
        $lead = $this->lead($this->vehicle('C-Class', 12958));
        $civic = $this->vehicle('Civic', 18998);
        $this->vehicle('Corolla', 19998);

        $listing = VariantsChannels::where('products_variants_id', $civic->getId())->firstOrFail();
        $stock = VariantsWarehouses::findOrFail($listing->product_variants_warehouse_id);
        $warehouse = Warehouses::findOrFail($stock->warehouses_id)->replicate(['uuid']);
        $warehouse->forceFill(['name' => 'Second lot', 'is_default' => 0])->saveOrFail();
        $secondStock = $stock->replicate()->forceFill(['warehouses_id' => $warehouse->getId()]);
        $secondStock->saveOrFail();
        VariantsChannels::create([
            'product_variants_warehouse_id' => $secondStock->getId(),
            'channels_id' => $listing->channels_id,
            'products_variants_id' => $civic->getId(),
            'warehouses_id' => $warehouse->getId(),
            'price' => 18999,
            'discounted_price' => 0,
            'is_published' => 1,
        ]);

        $this->assertSame(['Civic', 'Corolla'], $this->similarModels($lead));
    }

    public function testACarThatCannotBeSoldFromAPictureIsNotSuggested(): void
    {
        $lead = $this->lead($this->vehicle('C-Class', 12958));
        $this->vehicle('No Price', 0);
        $this->vehicle('No Photo', 13000, photos: 0);
        $this->vehicle('Unpublished', 13000, published: false);
        $this->vehicle('Other Body', 13000, body: 'Truck ' . Str::random(8));
        $catalogue = $this->vehicle('Catalogue Picture', 13000, photos: 0);
        $catalogue->addFileFromUrl('http://media.chromedata.com/stockPhotos/1.jpg', 'photo', $this->kanvasApp);
        $this->vehicle('Civic', 18998);

        $this->assertSame(['Civic'], $this->similarModels($lead));
    }

    public function testARequestedVehicleWithNoPriceIsFollowedByTheNewestArrivals(): void
    {
        $lead = $this->lead($this->vehicle('C-Class', 0));
        $this->vehicle('Older', 9000);
        $this->vehicle('Newer', 40000);

        $this->assertSame(['Newer', 'Older'], $this->similarModels($lead));
    }

    /**
     * Imports store a value plain or per language, and both are in the same table.
     */
    public function testAValueReadsTheSameHoweverTheImportStoredIt(): void
    {
        $vehicle = $this->vehicle('C-Class', 12958);
        $plain = $this->vehicle('Civic', 18998);
        $stored = fn (Variants $variant) => DB::connection('inventory')->table('products_variants_attributes')
            ->where('products_variants_id', $variant->getId())
            ->whereIn('attributes_id', $variant->attributes()->whereIn('attributes.slug', ['body', 'color'])->pluck('attributes.id'));
        $stored($vehicle)->update(['value' => json_encode(['en' => $this->body])]);
        $stored($plain)->update(['value' => $this->body]);

        $blocks = new VehicleEmailBlocks()->blocksFor($this->lead($vehicle), self::LETTER);

        $this->assertSame("2018 Mercedes-Benz C-Class C 300, 50,000 miles, {$this->body}", $blocks['[REQUESTED VEHICLE]']['text']);
        $this->assertStringContainsString("- 2018 Mercedes-Benz Civic C 300, 50,000 miles, {$this->body}", $blocks['[SIMILAR VEHICLES]']['text']);
    }

    public function testAVehicleGoneFromTheLotWithNoneOfItsModelLeavesNoTrace(): void
    {
        $lead = $this->lead($this->vehicle('C-Class', 12958, published: false));
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, $this->interest('Nothing Like It'));
        $this->vehicle('Civic', 18998);

        $html = $this->emailTo($lead, self::LETTER);

        $this->assertStringContainsString('<p>Here it is.</p>', $html);
        $this->assertStringContainsString('Talk soon,', $html);
        $this->assertStringNotContainsString('VEHICLE', $html);
        $this->assertStringNotContainsString('Civic', $html);
    }

    public function testAVehicleGoneFromTheLotIsFollowedByOthersOfItsModelFirst(): void
    {
        $model = 'Tacoma ' . Str::random(6);
        $lead = $this->lead(null);
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, $this->interest($model . ' 4WD', 'WDDGONE0000001234'));
        $this->vehicle($model, 30000);
        $this->vehicle('Near', 31000);
        $this->vehicle('Far', 90000);

        $blocks = new VehicleEmailBlocks()->blocksFor($lead, self::LETTER);

        $this->assertArrayNotHasKey('[REQUESTED VEHICLE]', $blocks, 'the car itself cannot be shown');
        $this->assertSame([$model, 'Near', 'Far'], $this->similarModels($lead));
    }

    public function testALeadWithNoVinIsMatchedToTheNearestYearOfItsModel(): void
    {
        $model = 'Corolla ' . Str::random(6);
        $lead = $this->lead(null);
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, $this->interest($model, year: 2024));
        $this->vehicle($model, 10000, year: 2012);
        $this->vehicle($model, 0, year: 2024);
        $this->vehicle($model, 24000, year: 2023);
        $this->vehicle($model, 24500, year: 2024)->attributeValues()
            ->whereIn('attributes_id', Attributes::where('slug', 'body')->pluck('id'))->delete();
        $this->vehicle('Near The 2023', 25000);
        $this->vehicle('Near The 2012', 9000);

        $this->assertSame([$model, 'Near The 2023', $model, 'Near The 2012'], $this->similarModels($lead));
    }

    public function testALeadThatNamesNoVehicleGetsNoSuggestions(): void
    {
        $this->vehicle('Civic', 18998);

        $this->assertSame([], $this->similarModels($this->lead(null)));
    }

    public function testAnEmailOfNothingButUnfilledPlaceholdersIsNotSent(): void
    {
        $result = new SendMessageToLeadAction($this->lead(null))->execute(
            channel: 'email',
            message: "[REQUESTED VEHICLE]\n\n[SIMILAR VEHICLES]",
            title: 'Your vehicle'
        );

        $this->assertFalse($result['success']);
        $this->assertSame('validation_failed', $result['classification']);
        $this->assertFalse($result['retryable']);
        Notification::assertNothingSent();
    }

    public function testThePlaceholderNeverReachesTheSubject(): void
    {
        $lead = $this->lead($this->vehicle('C-Class', 12958));

        new SendMessageToLeadAction($lead)->execute(
            channel: 'email',
            message: self::LETTER,
            title: 'About your [REQUESTED VEHICLE] visit'
        );

        $this->assertSame('About your visit', $this->lastDelivery()->request->content['subject']);
    }

    public function testThePlainTextOfTheEmailNamesTheVehicles(): void
    {
        $lead = $this->lead($this->vehicle('C-Class', 12958));
        $this->vehicle('Civic', 18998);
        $this->emailTo($lead, self::LETTER);
        $delivery = $this->lastDelivery();

        $text = new EmailComposer($delivery, Content::fromArray($delivery->request->content))->plainText();

        $this->assertStringContainsString('2018 Mercedes-Benz C-Class C 300, 50,000 miles, Lunar Blue', $text);
        $this->assertStringContainsString("Similar vehicles you may like\n- 2018 Mercedes-Benz Civic C 300", $text);
        $this->assertStringNotContainsString('<table', $text);
    }

    public function testAnotherDealersCarsAreNeverSuggested(): void
    {
        $lead = $this->lead($this->vehicle('C-Class', 12958));
        $foreign = $this->vehicle('Foreign', 13000);
        Variants::withoutSyncingToSearch(fn () => $foreign->forceFill(['companies_id' => $this->company->getId() + 1])->saveQuietly());

        $this->assertSame([], $this->similarModels($lead));
    }

    private function lastDelivery(): Delivery
    {
        return Delivery::query()->where('to_address', 'prospect@example.com')->latest('id')->firstOrFail();
    }

    private function emailTo(Lead $lead, string $message): string
    {
        $html = '';
        new SendMessageToLeadAction($lead)->execute(channel: 'email', message: $message, title: 'Your vehicle');

        Notification::assertSentOnDemand(
            Blank::class,
            function (Blank $notification, array $channels, AnonymousNotifiable $notifiable) use (&$html): bool {
                $html = $notification->getEmailContent();

                return true;
            }
        );

        return $html;
    }

    /**
     * @return list<string>
     */
    private function similarModels(Lead $lead): array
    {
        $blocks = new VehicleEmailBlocks()->blocksFor($lead, '[SIMILAR VEHICLES]');
        preg_match_all('/- \d{4} Mercedes-Benz (.+?) C 300/', $blocks['[SIMILAR VEHICLES]']['text'] ?? '', $models);

        return $models[1];
    }

    /**
     * @return array<string, mixed>
     */
    private function interest(string $model, string $vin = '', int $year = 2018): array
    {
        return ['make' => 'Mercedes-Benz', 'model' => $model, 'year' => $year, 'vin' => $vin];
    }

    private function photo(string $model, int $index): string
    {
        return 'https://photos.example.com/resize/1024x1024/' . Str::slug($model . ' ' . $this->body) . "-{$index}.jpg";
    }

    private function lead(?Variants $vehicle): Lead
    {
        /** @var Lead $lead */
        $lead = Lead::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();

        $lead->people->contacts()
            ->whereIn('contacts_types_id', [
                ContactTypeEnum::PRIMARY_EMAIL->value,
                ContactTypeEnum::EMAIL->value,
                ContactTypeEnum::SECONDARY_EMAIL->value,
            ])
            ->delete();
        $lead->people->addEmail('prospect@example.com');

        if ($vehicle !== null) {
            $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, ['make' => 'Mercedes-Benz', 'vin' => $vehicle->sku]);
        }

        return $lead->refresh();
    }

    private function vehicle(
        string $model,
        float $price,
        int $photos = 1,
        bool $published = true,
        ?string $body = null,
        int $year = 2018
    ): Variants {
        // Not its factory: that one creates a company, whose counter every parallel test waits on.
        $product = new Products()->forceFill([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->company->users_id,
            'products_types_id' => ProductsTypes::fromApp($this->kanvasApp)->fromCompany($this->company)->firstOrFail()->getId(),
            'name' => 'Vehicle',
            'is_published' => 1,
        ]);
        Products::withoutSyncingToSearch(fn () => $product->saveOrFail());

        /** @var Variants $variant */
        $variant = Variants::withoutSyncingToSearch(fn () => Variants::factory()
            ->withProductId($product->getId())
            ->create(['sku' => 'WDD' . strtoupper(substr(uniqid(), -10)) . '1234', 'is_published' => $published]));

        $warehouse = Warehouses::fromApp($this->kanvasApp)->fromCompany($this->company)->firstOrFail();
        $listing = VariantsWarehouses::updateOrCreate(
            ['products_variants_id' => $variant->getId(), 'warehouses_id' => $warehouse->getId()],
            ['quantity' => 1, 'price' => $price, 'sku' => $variant->sku, 'position' => 1, 'is_default' => 1],
        );
        VariantsChannels::updateOrCreate(
            [
                'product_variants_warehouse_id' => $listing->getId(),
                'channels_id' => Channels::getDefault($this->company, $this->kanvasApp)->getId(),
            ],
            [
                'products_variants_id' => $variant->getId(),
                'warehouses_id' => $warehouse->getId(),
                'price' => $price,
                'discounted_price' => 0,
                'is_published' => 1,
            ],
        );

        $variant->addAttributes($this->user, [
            ['name' => 'year', 'value' => $year],
            ['name' => 'make', 'value' => 'Mercedes-Benz'],
            ['name' => 'model', 'value' => $model],
            ['name' => 'series', 'value' => 'C 300'],
            ['name' => 'body', 'value' => $body ?? $this->body],
            ['name' => 'odometer', 'value' => 50000],
            ['name' => 'color', 'value' => 'Lunar Blue'],
            ['name' => 'stock_number', 'value' => 'A1234'],
        ]);

        for ($index = 0; $index < $photos; $index++) {
            $variant->addFileFromUrl($this->photo($model, $index), 'photo-' . $index, $this->kanvasApp);
        }

        return $variant->refresh();
    }
}
