<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Classification\DataTransferObject;

use Baka\Support\Str;

/**
 * @phpstan-type TitleRule array{pattern: string, value: string, fallback?: bool}
 */
final readonly class PeopleTaxonomy
{
    /**
     * @param array<string, array{label: string, keywords?: list<string>, tag?: string}> $levels
     * @param array<string, array{label: string, keywords?: list<string>, tag?: string}> $areas
     * @param array{levels?: list<TitleRule>, areas?: list<TitleRule>} $rules
     */
    public function __construct(public array $levels, public array $areas, public array $rules = [])
    {
    }

    public static function fromSetting(mixed $value): ?self
    {
        $value = Str::jsonToArray($value);

        if (! is_array($value) || empty($value['levels']) || empty($value['areas'])) {
            return null;
        }

        return new self((array) $value['levels'], (array) $value['areas'], (array) ($value['rules'] ?? []));
    }

    public function hash(): string
    {
        return sha1((string) json_encode([$this->levels, $this->areas, $this->rules]));
    }

    /**
     * A taxonomy with rules is classified by them alone, never by the model: a tenant's own written
     * guidelines (INTRAS's) are exact, and a model only approximates them.
     */
    public function hasRules(): bool
    {
        return ! empty($this->rules['levels']) || ! empty($this->rules['areas']);
    }

    /**
     * @return array{level: ?string, area: ?string}
     */
    public function classifyByRules(string $title): array
    {
        $title = self::normalizeTitle($title);
        $level = $this->firstRuleMatch($this->rules['levels'] ?? [], $title);
        $area = $this->firstRuleMatch($this->rules['areas'] ?? [], $title);

        return [
            'level' => $this->hasLevel($level) ? $level : null,
            'area' => $this->hasArea($area) ? $area : null,
        ];
    }

    /**
     * "Gerente  de Compras, Sr." becomes "gerente de compras sr": what the rule patterns are written against.
     */
    public static function normalizeTitle(string $title): string
    {
        return trim((string) preg_replace('/[^a-z0-9&]+/', ' ', strtolower(Str::ascii($title))));
    }

    public function hasLevel(?string $code): bool
    {
        return $code !== null && isset($this->levels[$code]);
    }

    public function hasArea(?string $code): bool
    {
        return $code !== null && isset($this->areas[$code]);
    }

    public function levelLabel(?string $code): ?string
    {
        return $this->levels[$code ?? '']['label'] ?? null;
    }

    public function areaLabel(?string $code): ?string
    {
        return $this->areas[$code ?? '']['label'] ?? null;
    }

    /**
     * @return list<string>
     */
    public function tagsFor(?string $level, ?string $area): array
    {
        return array_values(array_filter([
            $this->hasLevel($level) ? $this->tagOf($this->levels[$level]) : null,
            $this->hasArea($area) ? $this->tagOf($this->areas[$area]) : null,
        ]));
    }

    /**
     * @return list<string>
     */
    public function allTags(): array
    {
        return array_map(
            fn (array $entry): string => $this->tagOf($entry),
            [...array_values($this->levels), ...array_values($this->areas)],
        );
    }

    public function promptSection(): string
    {
        return "Seniority levels:\n" . $this->promptLines($this->levels)
            . "\n\nFunctional areas:\n" . $this->promptLines($this->areas);
    }

    /**
     * The title's first role word decides ("Asistente del Gerente General" is an assistant), so the
     * earliest match wins, then the longest at the same place ("gerente general" over "gerente"), then
     * list order. A fallback rule counts only when no other rule matched.
     *
     * @param list<TitleRule> $rules
     */
    private function firstRuleMatch(array $rules, string $title): ?string
    {
        if ($title === '') {
            return null;
        }

        $best = null;

        foreach ([false, true] as $fallbackPass) {
            foreach ($rules as $rule) {
                if ((bool) ($rule['fallback'] ?? false) !== $fallbackPass) {
                    continue;
                }

                preg_match_all('~' . $rule['pattern'] . '~u', $title, $matches, PREG_OFFSET_CAPTURE);

                foreach ($matches[0] as [$text, $at]) {
                    $length = strlen($text);

                    $earlier = $best === null
                        || $at < $best['at']
                        || ($at === $best['at'] && $length > $best['length']);

                    if ($earlier) {
                        $best = [
                            'at' => $at,
                            'length' => $length,
                            'value' => $rule['value'],
                        ];
                    }
                }
            }

            if ($best !== null) {
                return $best['value'];
            }
        }

        return null;
    }

    /**
     * @param array{label: string, keywords?: list<string>, tag?: string} $entry
     */
    private function tagOf(array $entry): string
    {
        return $entry['tag'] ?? $entry['label'];
    }

    /**
     * @param array<string, array{label: string, keywords?: list<string>, tag?: string}> $entries
     */
    private function promptLines(array $entries): string
    {
        $lines = [];

        foreach ($entries as $code => $entry) {
            $lines[] = sprintf(
                '- %s (%s): %s',
                $code,
                $entry['label'],
                implode(', ', $entry['keywords'] ?? []),
            );
        }

        return implode("\n", $lines);
    }
}
