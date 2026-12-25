<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Filesystem;

use Illuminate\Http\UploadedFile;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Support\BrowserActiveFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class BrowserActiveFileTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function codeProvider(): array
    {
        $svg = static fn (string $body, string $attributes = ''): string => '<svg xmlns="http://www.w3.org/2000/svg" '
            . 'xmlns:xlink="http://www.w3.org/1999/xlink" ' . $attributes . '>' . $body . '</svg>';

        return [
            'script' => [$svg('<script>alert(1)</script>'), 'a.svg'],
            'prefixed script' => ['<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script>1</s:script></s:svg>', 'a.svg'],
            'event attribute' => [$svg('<rect/>', 'onload="alert(1)"'), 'a.svg'],
            'link' => [$svg('<a xlink:href="java&#10;script:alert(1)"><rect/></a>'), 'a.svg'],
            'animated link' => [$svg('<a><set attributeName="href" to="javascript:alert(1)"/></a>'), 'a.svg'],
            'page inside' => [$svg('<foreignObject><iframe xmlns="http://www.w3.org/1999/xhtml"/></foreignObject>'), 'a.svg'],
            'entity' => ['<!DOCTYPE svg [<!ENTITY x "<script>1</script>">]>' . $svg('&x;'), 'a.svg'],
            'escaped entity' => ['<!DOCTYPE svg [<!ENTITY x "&#60;script>1&#60;/script>">]>' . $svg('&x;'), 'a.svg'],
            'outside entity' => ['<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/hostname">]>' . $svg('&x;'), 'a.svg'],
            'stylesheet' => ['<?xml-stylesheet href="https://example.com/a.xsl" type="text/xsl"?>' . $svg(''), 'a.svg'],
            'another extension' => [$svg('<script>alert(1)</script>'), 'a.png'],
            'empty file' => ['', 'a.svg'],
            'broken file' => ['<svg><script>', 'a.svg'],
        ];
    }

    #[DataProvider('codeProvider')]
    public function testAnSvgWithCodeIsRefused(string $content, string $name): void
    {
        $this->expectException(ValidationException::class);

        $this->file($content, $name)->assertSafe();
    }

    public function testADesignToolExportIsAccepted(): void
    {
        $file = $this->file(
            '<?xml version="1.0" encoding="utf-8"?>
            <!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [
                <!ENTITY ns_svg "http://www.w3.org/2000/svg">
            ]>
            <svg xmlns="&ns_svg;" viewBox="0 0 10 10">
                <style type="text/css">.a{fill:#fff}</style>
                <switch><foreignObject width="1" height="1"/><g class="a"><path d="M0 0h10"/></g></switch>
                <image href="data:image/png;base64,iVBORw0KGgo="/>
            </svg>',
            'logo.svg'
        );

        $file->assertSafe();
        $this->assertSame([], $file->storageOptions());
    }

    public function testAWebPageIsStoredAsADownload(): void
    {
        $page = '<!DOCTYPE html><html><body><script>1</script></body></html>';

        foreach (['page.html', 'page.txt', 'page.png'] as $name) {
            $this->assertSame('attachment', $this->file($page, $name)->storageOptions()['ContentDisposition'] ?? null, $name);
        }

        $this->assertArrayHasKey('ContentDisposition', $this->file('<a/>', 'feed.xml')->storageOptions());
        $this->assertArrayHasKey(
            'ContentDisposition',
            $this->file('<svg xmlns="http://www.w3.org/2000/svg"/>', 'drawing.html')->storageOptions()
        );
    }

    public function testOtherFilesAreUntouched(): void
    {
        $this->assertSame([], $this->file('%PDF-1.4', 'a.pdf')->storageOptions());
        $this->assertSame([], $this->file("sku,name\n1,Shoe", 'a.csv')->storageOptions());
        new BrowserActiveFile(UploadedFile::fake()->image('a.jpg'))->assertSafe();
    }

    private function file(string $content, string $name): BrowserActiveFile
    {
        return new BrowserActiveFile(UploadedFile::fake()->createWithContent($name, $content));
    }
}
