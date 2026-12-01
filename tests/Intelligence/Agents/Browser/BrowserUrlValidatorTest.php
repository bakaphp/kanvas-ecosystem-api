<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Browser;

use Kanvas\Intelligence\Agents\Neuron\Browser\BrowserErrorCode;
use Kanvas\Intelligence\Agents\Neuron\Browser\BrowserToolException;
use Kanvas\Intelligence\Agents\Neuron\Browser\BrowserUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCaseUnit;

class BrowserUrlValidatorTest extends TestCaseUnit
{
    #[DataProvider('unsafeUrls')]
    public function testItRejectsUnsafeUrls(string $url): void
    {
        $validator = new class () extends BrowserUrlValidator {
            protected function resolveAddresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        };

        try {
            $validator->validate($url);
            $this->fail('Expected an INVALID_URL exception.');
        } catch (BrowserToolException $exception) {
            $this->assertSame(BrowserErrorCode::INVALID_URL, $exception->errorCode);
        }
    }

    #[DataProvider('nonPublicAddresses')]
    public function testItRejectsAHostnameThatResolvesToANonPublicAddress(string $address): void
    {
        $validator = new class ($address) extends BrowserUrlValidator {
            public function __construct(private readonly string $address)
            {
                parent::__construct();
            }

            protected function resolveAddresses(string $host): array
            {
                return [$this->address];
            }
        };

        $this->expectException(BrowserToolException::class);
        $validator->validate('https://public-looking.example/path');
    }

    public function testItAllowsAnExplicitFixtureHost(): void
    {
        $validator = new BrowserUrlValidator(['browser-fixture']);

        $this->assertSame(
            'http://browser-fixture/',
            $validator->validate('http://browser-fixture/'),
        );
    }

    public function testItAllowsPublicHttpAndHttpsUrls(): void
    {
        $validator = new class () extends BrowserUrlValidator {
            protected function resolveAddresses(string $host): array
            {
                return ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'];
            }
        };

        $this->assertSame('https://example.com/', $validator->validate('https://example.com/'));
    }

    public static function unsafeUrls(): array
    {
        return [
            ['file:///etc/passwd'],
            ['javascript:alert(1)'],
            ['data:text/plain,hello'],
            ['http://localhost/private'],
            ['http://user:password@example.com/'],
            ['http://100.64.0.1/'],
        ];
    }

    public static function nonPublicAddresses(): array
    {
        return [
            'rfc1918' => ['10.0.0.25'],
            'cgnat' => ['100.64.0.1'],
            'benchmarking' => ['198.18.0.1'],
            'nat64 embeds metadata' => ['64:ff9b::a9fe:a9fe'],
            '6to4 embeds metadata' => ['2002:a9fe:a9fe::1'],
            'teredo' => ['2001:0:a9fe:a9fe::1'],
        ];
    }
}
