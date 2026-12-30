<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\DataTransferObject;

final readonly class CampaignVariable
{
    public function __construct(
        public string $name,
        public string $label,
        public ?string $example = null,
        public bool $inMessage = true,
        public bool $inTemplate = true,
    ) {
    }

    /**
     * The path as an author types it: `people.custom_fields['Fecha de pago']`.
     *
     * @param list<string> $path
     */
    public static function nameOf(array $path): string
    {
        $name = array_shift($path);
        foreach ($path as $key) {
            $name .= preg_match('/^[A-Za-z_]\w*$/', $key) === 1 ? ".{$key}" : "['" . addcslashes($key, "\\'") . "']";
        }

        return $name;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'label' => $this->label,
            'example' => $this->example,
            'in_message' => $this->inMessage,
            'in_template' => $this->inTemplate,
        ];
    }
}
