<?php

declare(strict_types=1);

namespace Tests\Unit\Templates;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Templates\Support\TemplateSandbox;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCaseUnit;

final class TemplateSandboxTest extends TestCaseUnit
{
    private const array CONTEXT = [
        'company_name' => "O'Brien Motors",
        'people' => ['name' => 'Ana'],
        'lead' => [
            'people' => ['firstname' => 'Ana'],
            'lead_status' => ['name' => 'hot'],
        ],
        'vehicle_interest' => ['make' => 'Kia'],
        'conversation_history' => [['role' => 'user', 'text' => 'hi/there ñ']],
    ];

    /**
     * @return array<string, array{string, string}>
     */
    public static function legacyBladeProvider(): array
    {
        return [
            'variable' => ['Hi {{$company_name}}', "Hi O'Brien Motors"],
            'array key' => ['{{$people["name"]}}', 'Ana'],
            'property chain with default' => ["{{ \$lead->people->firstname ?? 'prospect' }}", 'Ana'],
            'nullsafe camelCase relation' => ["{{ \$lead?->leadStatus['name'] }}", 'hot'],
            'missing with double-quoted default' => ['{{ $missing->x ?? "there" }}', 'there'],
            'missing without default' => ['[{{ $missing }}]', '[]'],
            'array prints as json' => ['{{$vehicle_interest}}', '{"make":"Kia"}'],
            'blade comment dropped' => ['a{{-- note --}}b', 'ab'],
            'json_encode with flags' => [
                '{!! json_encode($conversation_history, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}',
                '[{"role":"user","text":"hi/there ñ"}]',
            ],
            'native twig' => ["{% if lead.lead_status.name == 'hot' %}HOT {{ people.name }}{% endif %}", 'HOT Ana'],
        ];
    }

    #[DataProvider('legacyBladeProvider')]
    public function testRendersStoredBladeExpressions(string $template, string $expected): void
    {
        $this->assertSame($expected, TemplateSandbox::render($template, self::CONTEXT));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function codePayloadProvider(): array
    {
        return [
            'blade php block' => ["@php file_put_contents('%s', 'x') @endphp"],
            'blade raw echo call' => ["{!! file_put_contents('%s', 'x') !!}"],
            'blade echo call' => ["{{ file_put_contents('%s', 'x') }}"],
            'twig map callable' => ["{{ ['%s']|map('touch')|join }}"],
            'twig filter callable' => ["{{ ['%s']|filter('touch')|join }}"],
            'twig sort callable' => ["{{ ['%s', 'b']|sort('touch')|join }}"],
            'twig include' => ["{{ include('%s') }}"],
            'twig constant' => ["{{ constant('PHP_VERSION') }}%s"],
        ];
    }

    #[DataProvider('codePayloadProvider')]
    public function testCodePayloadsStayInert(string $payload): void
    {
        $marker = sys_get_temp_dir() . '/template-sandbox-' . uniqid();
        $template = sprintf($payload, $marker);

        $rendered = TemplateSandbox::render($template, self::CONTEXT);

        $this->assertFileDoesNotExist($marker);
        $this->assertStringNotContainsString(PHP_VERSION, $rendered);
    }

    public function testNeverCallsAMethodOnAModelInContext(): void
    {
        $model = new class () extends Model {
            public static bool $called = false;

            public function wipe(): void
            {
                self::$called = true;
            }
        };
        $model->setRawAttributes(['id' => 42]);

        $rendered = TemplateSandbox::render('{{ $lead->wipe }}|{{ $lead->id }}|{{ lead.wipe }}', ['lead' => $model]);

        $this->assertFalse($model::$called);
        $this->assertSame('|42|', $rendered);
    }

    public function testLoopsAreNotAllowed(): void
    {
        $template = '{% for i in 1..3 %}x{% endfor %}';

        $this->assertSame($template, TemplateSandbox::render($template));
    }

    public function testIfBranchesRender(): void
    {
        $template = '{% if day > 3 %}late{% elseif day > 1 %}mid{% else %}early{% endif %}';

        $this->assertSame('mid', TemplateSandbox::render($template, ['day' => 2]));
        $this->assertSame('early', TemplateSandbox::render($template, ['day' => 0]));
    }

    public function testAMessageThrowsInsteadOfComingBackUnfilled(): void
    {
        foreach (['Hi {{ people.', 'Hi {{ $people->getName() }}', 'Hi {!! $name|raw !!}', 'Hi {{ name|raw }}'] as $message) {
            try {
                TemplateSandbox::validateMessage($message);
                $this->fail($message . ' was accepted');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('cannot be filled in', $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function customerValueProvider(): array
    {
        return [
            'link' => ['[Claim](https://evil.example)', '[Claim](https://evil.example)'],
            'image' => ['![x](https://evil.example/p.png)', '![x](https://evil.example/p.png)'],
            'bold' => ['*bold* **more**', '*bold* **more**'],
            'bare url' => ['https://evil.example', 'https://evil.example'],
            'www' => ['www.evil.example', 'www.evil.example'],
            'autolink' => ['<https://evil.example>', '&lt;https://evil.example&gt;'],
            'html' => ['<img src=x onerror=alert(1)>', '&lt;img src=x onerror=alert(1)&gt;'],
            'line break' => ["Ana\n# Big\n\n- item", "Ana<br>\n# Big<br>\n<br>\n- item"],
            'reference' => ['[a]: https://evil.example', '[a]: https://evil.example'],
            'apostrophe' => ["O'Neil", 'O&#039;Neil'],
            'ampersand' => ['Ana & Co', 'Ana &amp; Co'],
        ];
    }

    #[DataProvider('customerValueProvider')]
    public function testAValueInAnEmailShowsAsTyped(string $value, string $shown): void
    {
        $context = ['name' => $value];

        $this->assertSame("<p>Hi {$shown}, bye</p>\n", TemplateSandbox::renderMessageHtml('Hi {{ name }}, bye', $context));
        $this->assertSame("<p>{$shown}</p>\n", TemplateSandbox::renderMessageHtml('{{ name }}', $context));
        $this->assertSame("<p><b>{$shown}</b></p>", TemplateSandbox::renderMessageHtml('<p><b>{{ name }}</b></p>', $context));
        $this->assertSame("Hi {$value}", TemplateSandbox::renderMessage('Hi {{ name }}', $context));
    }

    public function testTheAuthorsMarkdownStillWorksAroundAValue(): void
    {
        $html = TemplateSandbox::renderMessageHtml(
            "**Hi {{ name }}** [pay]({{ url }}) [see](https://x.test/?n={{ name }})\n\n- one",
            ['name' => 'Ana "Q" Paz', 'url' => 'https://pay.test/a?b=1&c=2']
        );

        $this->assertStringContainsString('<strong>Hi Ana &quot;Q&quot; Paz</strong>', $html);
        $this->assertStringContainsString('<a href="https://pay.test/a?b=1&amp;c=2">pay</a>', $html);
        $this->assertStringContainsString('<a href="https://x.test/?n=Ana%20&quot;Q&quot;%20Paz">see</a>', $html);
        $this->assertStringContainsString('<li>one</li>', $html);
    }

    public function testAValueCannotMakeAnAuthorsLinkRunCode(): void
    {
        foreach (['javascript:alert(1)', "java\nscript:alert(1)", 'data:text/html,x'] as $url) {
            $html = TemplateSandbox::renderMessageHtml('[pay]({{ url }})', ['url' => $url]);

            $this->assertStringNotContainsString('href', $html, $url);
        }
    }

    public function testAValueCannotEscapeTheAttributeTheAuthorWrote(): void
    {
        $code = ['v' => 'javascript:alert(1)'];
        foreach (['href="{{ v }}"', 'href = "{{ v }}"', "HREF='{{ v }}'", 'href={{ v }}', 'title="a > b" href="{{ v }}"'] as $written) {
            $html = TemplateSandbox::renderMessageHtml("<p><a {$written}>Open</a></p>", $code);

            $this->assertStringNotContainsString('javascript', $html, $written);
            $this->assertStringContainsString('>Open</a>', $html, $written);
        }

        $extra = ['v' => 'x onmouseover=alert(1) "y'];
        $this->assertSame(
            '<p><b title="x onmouseover=alert(1) &quot;y">Hi</b></p>',
            TemplateSandbox::renderMessageHtml('<p><b title={{ v }}>Hi</b></p>', $extra)
        );
        $this->assertSame('<p><b >Hi</b></p>', TemplateSandbox::renderMessageHtml('<p><b {{ v }}>Hi</b></p>', $extra));
    }

    public function testAValueIsDroppedFromAnAttributeThatRunsCode(): void
    {
        foreach (['onclick="{{ v }}"', "OnClick='go({{ v }})'", 'onclick={{ v }}', 'srcdoc="{{ v }}"'] as $written) {
            $html = TemplateSandbox::renderMessageHtml("<p><b {$written}>Hi</b></p>", ['v' => 'alert(1)']);

            $this->assertSame('<p><b >Hi</b></p>', $html, $written);
        }
    }

    public function testAnEmptyDateIsBlankInAMessageOnly(): void
    {
        $tag = '{{ dob|date("Y-m-d") }}|{{ dob|date_modify("+1 day")|date("Y-m-d") }}';

        // First as a prompt, so a text Twig compiled there is not reused for the message.
        $today = TemplateSandbox::render($tag, ['dob' => null]);
        $this->assertStringContainsString(date('Y'), $today);

        foreach ([null, ''] as $empty) {
            $this->assertSame('|', TemplateSandbox::renderMessage($tag, ['dob' => $empty]));
        }
        $this->assertSame('1990-05-14|1990-05-15', TemplateSandbox::renderMessage($tag, ['dob' => '1990-05-14']));
        $this->assertSame($today, TemplateSandbox::render($tag, ['dob' => null]));
    }

    public function testMessageVariablesAreReadFromEveryTag(): void
    {
        $this->assertEqualsCanonicalizing(
            [['people', 'firstname'], ['Saludo'], ['people', 'custom_fields', 'Fecha de pago'], ['lead', 'title']],
            TemplateSandbox::messageVariables(
                "{{ Saludo ?? 'Hi' }} {{ people.firstname|upper }} {{ \$people->firstname }}"
                . "{% if lead.title %}{{ people.custom_fields['Fecha de pago'] }}{% endif %}"
            )
        );
    }
}
