<?php

declare(strict_types=1);

namespace Kanvas\Templates\Support;

use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Notifications\Support\MarkdownEmailRenderer;
use League\CommonMark\Util\RegexHelper;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Error\SyntaxError;
use Twig\Extension\CoreExtension;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\Binary\RangeBinary;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\Expression\Variable\ContextVariable;
use Twig\Node\Node;
use Twig\Runtime\EscaperRuntime;
use Twig\Sandbox\SecurityPolicy;
use Twig\Source;
use Twig\TemplateWrapper;
use Twig\TwigFilter;

/**
 * Renders tenant-written text (agent roles, prompt overrides, stage messages, twig email templates)
 * with Twig in sandbox mode. Stored text written for Blade is translated expression by expression,
 * never evaluated.
 * The context is flattened by PlainData first.
 */
class TemplateSandbox
{
    private const array FILTERS = [
        'capitalize',
        'date',
        'date_modify',
        'default',
        'e',
        'escape',
        'first',
        'join',
        'json_encode',
        'keys',
        'last',
        'length',
        'lower',
        'nl2br',
        'number_format',
        'replace',
        'round',
        'slice',
        'split',
        'striptags',
        'title',
        'trim',
        'upper',
        'url_encode',
    ];

    private const array HTML_FILTERS = ['raw', 'markdown'];

    private const array ADDRESS_ATTRIBUTES = ['href', 'src', 'action', 'formaction', 'background', 'poster'];

    private const array TESTS = ['defined', 'empty', 'null', 'none', 'iterable'];

    private const string PATH = '\$[A-Za-z_]\w*(?:(?:\??->)[A-Za-z_]\w*|\[\s*(?:\'[^\'"\\\\]*\'|"[^\'"\\\\$]*"|\d+)\s*\])*';

    /**
     * Plain-text mode for LLM prompts and chat messages. On a template that does not parse or breaks
     * the sandbox the text comes back unrendered, which degrades better than an exception there.
     */
    public static function render(string $template, array $context = []): string
    {
        if (! str_contains($template, '{')) {
            return $template;
        }

        try {
            return self::compile($template, html: false)->render(PlainData::from($context));
        } catch (TwigError $e) {
            Log::warning('Template sandbox refused a template', [
                'error' => $e->getRawMessage(),
                'line' => $e->getTemplateLine(),
            ]);

            return $template;
        }
    }

    /**
     * HTML mode for email, push and PDF templates: values are escaped like Blade's `{{ }}`, and a
     * failure throws, because mailing the template source to a customer is worse than not sending.
     */
    public static function renderHtml(string $template, array $context = []): string
    {
        return self::compile($template, html: true)->render(PlainData::from($context));
    }

    /**
     * A message someone wrote with tags in it, filled in for one customer. The plain-text rules apply
     * (no raw output), but a tag that cannot be read throws: a customer must never get the tag itself.
     */
    public static function renderMessage(string $message, array $context = []): string
    {
        try {
            return self::compileMessage($message)->render(PlainData::from($context));
        } catch (TwigError $e) {
            throw self::invalidMessage($e);
        }
    }

    /**
     * renderMessage() as an email body: the author's Markdown is converted, the filled-in values are
     * not. A customer types their own name, so one written as a link must not become a link in mail the
     * company sends. Each value is a token while the text is converted and put back escaped after.
     */
    public static function renderMessageHtml(string $message, array $context = []): string
    {
        $values = [];
        $prefix = 'kv' . bin2hex(random_bytes(8)) . 'n';
        $tokenize = static function (mixed $value) use (&$values, $prefix): string {
            $value = self::stringify($value);
            if ($value === '') {
                return '';
            }

            $token = $prefix . count($values) . 'x';
            $values[$token] = $value;

            return $token;
        };

        try {
            $markdown = self::compileMessage($message, $tokenize)->render(PlainData::from($context));
        } catch (TwigError $e) {
            throw self::invalidMessage($e);
        }

        return self::putValuesIn(MarkdownEmailRenderer::toEmailHtml($markdown), $prefix, $values);
    }

    /**
     * @param array<string, string> $values
     */
    private static function putValuesIn(string $html, string $prefix, array $values): string
    {
        if ($values === []) {
            return $html;
        }

        $html = preg_replace_callback(
            '/<[a-z](?:[^<>"\']|"[^"]*"|\'[^\']*\')*+>/i',
            static fn (array $tag): string => str_contains($tag[0], $prefix)
                ? self::putValuesInTag($tag[0], $prefix, $values)
                : $tag[0],
            $html
        ) ?? throw new ValidationException('The message could not be filled in.');

        return strtr(
            $html,
            array_map(static fn (string $value): string => nl2br(self::escapeHtml($value), false), $values)
        );
    }

    /**
     * A value may only fill an attribute the author wrote, never add one, so each is written back
     * quoted and on one line, and a value outside any attribute is dropped. In an address it is part of
     * the author's link: the converter checked the scheme while the value was still a token, so it is
     * checked again.
     *
     * @param array<string, string> $values
     */
    private static function putValuesInTag(string $tag, string $prefix, array $values): string
    {
        $tag = preg_replace_callback(
            '/([^\s"\'<>\/=]+)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'<>]+)/',
            static function (array $match) use ($prefix, $values): string {
                [$attribute, $name, $written] = $match;
                if (! str_contains($written, $prefix)) {
                    return $attribute;
                }

                // Escaping cannot make a value safe where the browser runs or parses what the attribute holds.
                if (preg_match('/^(on.*|srcdoc)$/i', $name) === 1) {
                    return '';
                }

                $value = strtr(html_entity_decode(trim($written, '"\''), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $values);
                if (! in_array(strtolower($name), self::ADDRESS_ATTRIBUTES, true)) {
                    return $name . '="' . self::escapeHtml(Str::squish($value)) . '"';
                }

                $url = str_replace(["\t", "\n", "\r", ' '], ['', '', '', '%20'], trim($value));

                return RegexHelper::isLinkPotentiallyUnsafe($url) ? '' : $name . '="' . self::escapeHtml($url) . '"';
            },
            $tag
        ) ?? throw new ValidationException('The message could not be filled in.');

        return strtr($tag, array_fill_keys(array_keys($values), ''));
    }

    public static function validateMessage(string $message): void
    {
        try {
            self::compileMessage($message);
        } catch (TwigError $e) {
            throw self::invalidMessage($e);
        }
    }

    /**
     * What a message's tags read, each as its path: `{{ people.firstname }}` is `['people', 'firstname']`.
     *
     * @return list<list<string>>
     */
    public static function messageVariables(string $message): array
    {
        $twig = self::environment(html: false, messageEscaper: self::stringify(...));
        $paths = [];

        try {
            self::collectPaths(
                $twig->parse($twig->tokenize(new Source(self::translateBlade($message, html: false), 'message'))),
                $paths
            );
        } catch (TwigError $e) {
            throw self::invalidMessage($e);
        }

        return array_values($paths);
    }

    /**
     * @param array<string, list<string>> $paths
     */
    private static function collectPaths(Node $node, array &$paths): void
    {
        $path = self::pathOf($node);
        if ($path !== null) {
            $paths[implode("\0", $path)] = $path;

            return;
        }

        foreach ($node as $child) {
            self::collectPaths($child, $paths);
        }
    }

    /**
     * @return list<string>|null
     */
    private static function pathOf(Node $node): ?array
    {
        if ($node instanceof ContextVariable) {
            return [(string) $node->getAttribute('name')];
        }

        if (! $node instanceof GetAttrExpression || ! $node->getNode('attribute') instanceof ConstantExpression) {
            return null;
        }

        $parent = self::pathOf($node->getNode('node'));

        return $parent === null ? null : [...$parent, (string) $node->getNode('attribute')->getAttribute('value')];
    }

    private static function compileMessage(string $message, ?Closure $escaper = null): TemplateWrapper
    {
        if (str_contains(self::translateBlade($message, html: false), '{% verbatim %}')) {
            throw new SyntaxError('only a value such as {{ people.firstname }} can be used');
        }

        return self::compile($message, html: false, messageEscaper: $escaper ?? self::stringify(...));
    }

    private static function invalidMessage(TwigError $e): ValidationException
    {
        return new ValidationException('The message has a tag that cannot be filled in: ' . $e->getRawMessage());
    }

    /**
     * Run when a template is saved, so a template the sandbox refuses never reaches a render.
     */
    public static function validate(string $template): void
    {
        try {
            self::compile($template, html: true);
        } catch (TwigError $e) {
            throw new ValidationException('Invalid template: ' . $e->getRawMessage());
        }
    }

    private static function compile(string $template, bool $html, ?Closure $messageEscaper = null): TemplateWrapper
    {
        $source = self::translateBlade($template, $html);
        $twig = self::environment($html, $messageEscaper);

        // `a..b` compiles straight to PHP's range(), which the sandbox does not see; a large one
        // exhausts the worker's memory.
        self::assertNoRange($twig->parse($twig->tokenize(new Source($source, 'template'))));

        $template = $twig->createTemplate($source);

        // The sandbox checks tags, filters and tests when a template first renders; run it now so a
        // refused template fails when it is saved, not when it is sent.
        $template->unwrap()->checkSecurity();

        return $template;
    }

    private static function assertNoRange(Node $node): void
    {
        if ($node instanceof RangeBinary) {
            throw new SyntaxError('The range operator is not allowed.', $node->getTemplateLine());
        }

        foreach ($node as $child) {
            self::assertNoRange($child);
        }
    }

    /**
     * Blade echoes become Twig expressions when they are a variable path with an optional `??`
     * default, or `json_encode(path, FLAGS)`. Anything else is kept as literal text.
     */
    private static function translateBlade(string $template, bool $html): string
    {
        $template = preg_replace('/\{\{--.*?--\}\}/s', '', $template) ?? $template;

        return preg_replace_callback(
            '/\{!!(.*?)!!\}|\{\{(.*?)\}\}/s',
            function (array $match) use ($html): string {
                $isRaw = ($match[2] ?? '') === '';
                $expression = trim($isRaw ? $match[1] : $match[2]);

                if (! str_contains($expression, '$')) {
                    return $match[0];
                }

                $twig = self::translateExpression($expression);

                if ($twig === null) {
                    return '{% verbatim %}' . $match[0] . '{% endverbatim %}';
                }

                return '{{ ' . $twig . ($html && $isRaw ? '|raw' : '') . ' }}';
            },
            $template
        ) ?? $template;
    }

    private static function translateExpression(string $expression): ?string
    {
        if (preg_match('/^json_encode\(\s*(' . self::PATH . ')\s*(?:,\s*([A-Z_|\s]+))?\)$/', $expression, $m)) {
            $flags = self::jsonFlags($m[2] ?? '');

            return $flags === null ? null : self::translatePath($m[1]) . '|json_encode(' . $flags . ')';
        }

        $default = '(?:\'[^\'\\\\]*\'|"[^\'"\\\\$#]*"|-?\d+(?:\.\d+)?|null|' . self::PATH . ')';

        if (! preg_match('/^(' . self::PATH . ')(?:\s*\?\?\s*(' . $default . '))?$/', $expression, $m)) {
            return null;
        }

        $twig = self::translatePath($m[1]);

        if (isset($m[2])) {
            $fallback = $m[2];
            $twig .= ' ?? ' . match (true) {
                str_starts_with($fallback, '$') => self::translatePath($fallback),
                str_starts_with($fallback, '"') => "'" . substr($fallback, 1, -1) . "'",
                default => $fallback,
            };
        }

        return $twig;
    }

    /**
     * `$lead?->leadStatus['name']` → `lead.lead_status['name']`. Property segments are snake-cased
     * because that is how a model's loaded relations are keyed once it is flattened to an array.
     */
    private static function translatePath(string $path): string
    {
        preg_match_all('/^\$([A-Za-z_]\w*)|\??->([A-Za-z_]\w*)|\[\s*(\'[^\']*\'|"[^"]*"|\d+)\s*\]/', $path, $segments, PREG_SET_ORDER);

        $twig = '';

        foreach ($segments as $segment) {
            $twig .= match (true) {
                ($segment[1] ?? '') !== '' => $segment[1],
                ($segment[2] ?? '') !== '' => '.' . Str::snake($segment[2]),
                default => "['" . trim($segment[3], '\'"') . "']",
            };
        }

        return $twig;
    }

    private static function jsonFlags(string $flags): ?int
    {
        $value = 0;

        foreach (array_filter(array_map('trim', explode('|', $flags))) as $name) {
            if (! str_starts_with($name, 'JSON_') || ! defined($name)) {
                return null;
            }

            $value |= constant($name);
        }

        return $value;
    }

    private static function environment(bool $html, ?Closure $messageEscaper = null): Environment
    {
        $twig = new Environment(new ArrayLoader(), [
            // Its own name for a message: Twig reuses a compiled text by its strategy, and a message's
            // date filters are not the ones a template with the same text was compiled with.
            'autoescape' => match (true) {
                $messageEscaper !== null => 'message',
                $html => 'markup',
                default => 'prompt',
            },
            'strict_variables' => false,
            'cache' => false,
        ]);

        $escaper = $twig->getRuntime(EscaperRuntime::class);
        $escaper->setEscaper('prompt', fn (mixed $value): string => self::stringify($value));
        $escaper->setEscaper(
            'markup',
            fn (mixed $value): string => self::escapeHtml(self::stringify($value))
        );

        if ($messageEscaper !== null) {
            $escaper->setEscaper('message', $messageEscaper);
            self::leaveEmptyDatesBlank($twig);
        }

        $filters = self::FILTERS;

        if ($html) {
            $twig->addFilter(new TwigFilter(
                'markdown',
                fn (mixed $value): string => MarkdownEmailRenderer::toEmailHtml((string) $value, allowHtml: false),
                ['is_safe' => ['all']]
            ));
            $filters = array_merge($filters, self::HTML_FILTERS);
        }

        $twig->addExtension(new SandboxExtension(
            new SecurityPolicy(
                allowedTags: $html ? ['if', 'for', 'set'] : ['if'],
                allowedFilters: $filters,
                allowedTests: self::TESTS,
            ),
            true
        ));

        return $twig;
    }

    /**
     * Twig reads an empty date as now. In a message to a customer that prints today as their birthday,
     * so there it prints nothing. Saved templates keep Twig's reading.
     */
    private static function leaveEmptyDatesBlank(Environment $twig): void
    {
        $core = $twig->getExtension(CoreExtension::class);

        $twig->addFilter(new TwigFilter(
            'date',
            static fn (mixed $date, ?string $format = null, mixed $timezone = null): string => blank($date)
                ? ''
                : $core->formatDate($date, $format, $timezone)
        ));
        $twig->addFilter(new TwigFilter(
            'date_modify',
            static fn (mixed $date, string $modifier): mixed => blank($date) ? '' : $core->modifyDate($date, $modifier)
        ));
    }

    private static function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function stringify(mixed $value): string
    {
        return is_array($value)
            ? (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : (string) $value;
    }
}
