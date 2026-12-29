<?php

declare(strict_types=1);

namespace Kanvas\Workflow\Rules\Models;

use Baka\Traits\DynamicSearchableTrait;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;
use Kanvas\AdminLinks\Enums\AdminLinkSectionEnum;
use Kanvas\AdminLinks\Traits\HasAdminLink;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Concerns\HidesOtherCompanies;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Exceptions\ValidationException;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Workflow\Models\BaseModel;
use Kanvas\Workflow\Rules\Actions\EnsureAppDefaultRulesAction;
use Kanvas\Workflow\Rules\Factories\RuleFactory;
use Kanvas\Workflow\Rules\Support\SafeExpression;
use Override;
use Throwable;

/**
 * @param int $id
 * @param int $systems_modules_id
 * @param int $companies_id
 * @param int $apps_id
 * @param int $rules_types_id
 * @param string $name
 * @param string $description
 * @param string $pattern
 * @param array $params
 * @param bool $is_async
 */
class Rule extends BaseModel
{
    use HasAdminLink;
    use HidesOtherCompanies;
    use DynamicSearchableTrait {
        search as public traitSearch;
    }

    protected $table = 'rules';

    protected $guarded = [];

    protected $casts = [
        'params' => 'array',
        'is_async' => 'boolean',
    ];

    #[Override]
    public function adminLinkSection(): AdminLinkSectionEnum
    {
        return AdminLinkSectionEnum::RULE;
    }

    public function searchableAs(): string
    {
        $app = $this->app ?? app(Apps::class);

        return config('scout.prefix') . ($app->get('app_custom_rule_index') ?? 'rule_index');
    }

    public function toSearchableArray(): array
    {
        return [
            'objectID' => (string) $this->id,
            'id' => (string) $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'apps_id' => $this->apps_id,
            'companies_id' => $this->companies_id,
        ];
    }

    public function typesenseCollectionSchema(): array
    {
        return [
            'name' => $this->searchableAs(),
            'fields' => [
                [
                    'name' => 'objectID',
                    'type' => 'string',
                ],
                [
                    'name' => 'id',
                    'type' => 'string',
                ],
                [
                    'name' => 'name',
                    'type' => 'string',
                ],
                [
                    'name' => 'description',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'apps_id',
                    'type' => 'int64',
                ],
                [
                    'name' => 'companies_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
            ],
        ];
    }

    public static function search($query = '', $callback = null)
    {
        $query = self::traitSearch($query, $callback)->where('apps_id', app(Apps::class)->getId());
        $user = auth()->user();

        $locationCompany = $user instanceof UserInterface ? LocationContext::readableCompany(static::class, $user) : null;

        if ($locationCompany !== null) {
            $query->where('companies_id', $locationCompany->getId());
        } elseif ($user instanceof UserInterface && ! $user->isAppOwner()) {
            $query->where('companies_id', $user->getCurrentCompany()->getId());
        }

        if ($query->model->isTypesense()) {
            $query->options(['query_by' => 'name,description']);
        }

        return $query;
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(RuleType::class, 'rules_types_id', 'id');
    }

    public function systemModule(): BelongsTo
    {
        return $this->belongsTo(SystemModules::class, 'systems_modules_id', 'id');
    }

    /**
     * Installed for every company of an app by EnsureAppDefaultRulesAction; a company's own rule for
     * the same activity replaces it (RuleRepository).
     */
    public function isAppDefault(): bool
    {
        return (int) $this->companies_id === 0
            && (bool) (($this->params ?? [])[EnsureAppDefaultRulesAction::PARAM] ?? false);
    }

    /**
     * A step is retired by soft-deleting its row while the rule stays for its other steps, so a
     * deleted row is not a step: the run, the copy command and the API all read this.
     */
    public function workflowActivities(): HasMany
    {
        return $this->hasMany(RuleAction::class, 'rules_id', 'id')
            ->where('rules_actions.is_deleted', 0)
            ->orderBy('weight', 'ASC');
    }

    public function getRulesConditions(): HasMany
    {
        return $this->hasMany(RuleCondition::class, 'rules_id', 'id');
    }

    public function runAsync(): bool
    {
        return $this->is_async;
    }

    #[Override]
    protected static function booted(): void
    {
        static::saving(function (self $rule): void {
            if (! preg_match('/^[\d\s()]*(?:(?:and|or)[\d\s()]*)*$/i', (string) $rule->pattern)) {
                throw new ValidationException('A rule pattern can only combine condition numbers with and, or and parentheses.');
            }
        });
    }

    /**
     * Whether this rule's condition holds for the entity and the event params. Evaluated before a
     * stored workflow is created for it, so a rule that does not apply costs no row.
     */
    public function matches(Model $entity, array $params = []): bool
    {
        ['expression' => $expression, 'values' => $values] = $this->getExpressionCondition();

        $values = array_merge(
            $values,
            $entity->toArray(),
            [
                'entity' => $entity,
                strtolower(class_basename($entity)) => $entity,
            ],
            $params
        );

        try {
            return (bool) SafeExpression::evaluate($expression, $values);
        } catch (Throwable $e) {
            Log::debug('Rule expression evaluation failed; treating as non-match', [
                'rule_id' => $this->getId(),
                'expression' => $expression,
                'entity' => $entity::class,
                'entity_id' => $entity->getKey(),
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    #[Override]
    protected static function newFactory()
    {
        return RuleFactory::new();
    }

    /**
     * Get the expression conditional to run the rule.
     *
     * [expression] => id > 0 and order.items.count() > 2
     * [value] => Array (empty since values are resolved dynamically)
     */
    public function getExpressionCondition(): array
    {
        $conditions = $this->getRulesConditions()->get();
        $pattern = (string) $this->pattern;
        $values = [];

        foreach ($conditions as $key => $conditionModel) {
            $attribute = trim($conditionModel->attribute_name);
            $operator = trim($conditionModel->operator);
            $value = $conditionModel->value;

            // Detect if the attribute is an array key
            if (strpos($attribute, '[') !== false && strpos($attribute, ']') !== false) {
                $attribute = preg_replace_callback('/\[(.*?)\]/', function ($matches) {
                    return "['" . trim($matches[1], "'\"") . "']";
                }, $attribute);
            }

            // `in` / `not in` require an array on the right side. The stored value has no cast,
            // so an array saved as `[1, 2]` comes back as the string "[1,2]" — normalize both
            // shapes into an expression array literal so Symfony's in_array() gets an array.
            if (is_array($value) || in_array(strtolower($operator), ['in', 'not in'], true)) {
                $condition = sprintf('%s %s [%s]', $attribute, $operator, $this->formatArrayValue($value));
            } else {
                $formattedValue = $this->formatValue($value);
                $condition = sprintf('%s %s %s', $attribute, $operator, $formattedValue);
            }

            // Use word boundary regex to replace only complete tokens
            $placeholder = (string) ($key + 1);
            $pattern = preg_replace('/\b' . preg_quote($placeholder, '/') . '\b/', $condition, $pattern);
            // This becomes: preg_replace('/\b1\b/', "message_types_id == '572'", "1 or 2")
        }

        $pattern = str_ireplace(['AND', 'OR'], ['and', 'or'], $pattern);

        return [
            'expression' => $pattern,
            'values' => $values,
        ];
    }

    /**
     * Build the comma-separated inner body of an expression array literal (`[...]`) from a value
     * that may already be a PHP array or a stored string such as "[1, 2]", "1,2" or "'a','b'".
     * Each element is run through formatValue so numerics stay unquoted (strict in_array matching)
     * and strings are quoted.
     */
    private function formatArrayValue(mixed $value): string
    {
        if (is_array($value)) {
            $elements = $value;
        } else {
            $normalized = trim((string) $value);
            $normalized = trim($normalized, '[]');

            $elements = $normalized === ''
                ? []
                : array_map(
                    fn (string $item) => trim(trim($item), "'\""),
                    explode(',', $normalized)
                );
        }

        return implode(', ', array_map(fn ($item) => $this->formatValue($item), $elements));
    }

    /**
     * Format value for expression based on its type
     */
    private function formatValue(string|int|float|bool|null $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        $lower = strtolower(trim($value));
        if ($lower === 'true' || $lower === 'false' || $lower === 'null') {
            return $lower;
        }

        if (is_numeric($value)) {
            return $value;
        }

        return "'" . addslashes($value) . "'";
    }
}
