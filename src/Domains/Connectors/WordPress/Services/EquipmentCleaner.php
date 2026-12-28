<?php

declare(strict_types=1);

namespace Kanvas\Connectors\WordPress\Services;

/**
 * WordPress supplies flat strings, so the inline cut (step b) covers rule 1.1's sub-item explanations.
 * The keyword patterns are a starting point: tune the private constants in first-match order.
 */
class EquipmentCleaner
{
    private const array OUTPUT_ORDER = ['Mechanical', 'Safety', 'Entertainment', 'Exterior', 'Interior', 'Miscellaneous'];
    private const array QUOTA_ORDER = ['Safety', 'Mechanical', 'Entertainment', 'Interior', 'Exterior'];

    private const array RULES = [
        ['Miscellaneous', '\b(package|pkg|preferred equipment group|equipment group|edition)\b'],
        ['Safety', 'tire pressure monitor|\bTPMS\b'],
        ['Safety', '\bABS\b|traction control|stability control|brake assist|brake force distribution'],
        ['Safety', 'adaptive cruise|dynamic radar cruise'],
        ['Mechanical', 'trailer sway control|trailer brake controller'],
        ['Mechanical', '\btow\b|towing|trailer hitch|trailering|receiver hitch|tow package|trailer wiring'],
        ['Interior', 'steering wheel|volante'],
        ['Exterior', 'window trim|window molding|moldura de ventanas|chrome|black window surround'],
        ['Exterior', 'tinted|privacy glass|tinted glass|vidrio tintado'],
        ['Interior', 'power windows|vidrios eléctricos|power window'],
        ['Interior', 'interior light|ambient|map light|dome light|courtesy light|reading light|iluminación interior'],
        ['Exterior', 'heated mirror|power-folding mirror|power folding mirror|auto-dimming mirror|auto dimming mirror'
            . '|side mirror|exterior mirror|espejo exterior'],
        ['Interior', 'rear-view mirror|rearview mirror|espejo retrovisor'],
        ['Exterior', 'alloy wheel|aluminum wheel|alloy|aluminum wheels|\brin\b|rines|wheel size|\d+"'],
        ['Mechanical', 'tire|tires|all-season|spare tire'],
        ['Mechanical', 'disc brake|brakes|brake type'],
        ['Interior', 'cruise control'],
        ['Mechanical', 'power steering|electric power steering|steering ratio'],
        ['Mechanical', 'start-stop|start stop'],
        ['Interior', 'push-button start|push button start|keyless|remote start|proximity key'],
        ['Safety', 'anti-theft|alarm|immobilizer|OnStar|\bSOS\b|emergency assistance'],
        ['Entertainment', 'head-up display|head up display|wireless charging|Wi-Fi hotspot|\bUSB\b'],
        ['Mechanical', 'engine|motor|\b(V6|V8|I4|hp|CVT|AWD|4WD|FWD|RWD|4x4|drive)\b|inline|turbo|turbocharged'
            . '|diesel|EcoBoost|Duramax|horsepower|torque|transmission|automatic|all-wheel drive|four-wheel drive'
            . '|suspension|brake|steering|fuel|tank|differential|locking differential|battery|alternator'],
        ['Safety', 'airbag|seat belt|seatbelt|traction|stability|\b(ABS|360)\b|brake assist|backup camera|rear camera'
            . '|reverse camera|parking sensor|parking assist|collision|automatic emergency braking|blind spot'
            . '|cross traffic|lane keep|lane departure|lane assist|tire pressure|alarm|anti-theft|LATCH|child safety lock'
            . '|child lock|safety lock'],
        ['Entertainment', 'radio|AM/FM|\b(AM|FM|USB)\b|SiriusXM|touchscreen|infotainment|screen|display|Bluetooth'
            . '|CarPlay|Android Auto|Wi-Fi|navigation|speaker|Bose|Harman Kardon|audio|wireless charging|charging port|sound'],
        ['Exterior', 'headlamp|headlight|taillamp|taillight|\b(LED|DRL|rims?)\b|fog light|fog lamp|mirror|wheel|grille'
            . '|bumper|glass|tinted|molding|roof|sunroof|moonroof|panoramic|roof rail|running board|tailgate|liftgate'
            . '|trunk|wiper|paint|exterior|chrome|spoiler|exhaust tip'],
        ['Interior', 'seat|steering wheel|climate|air conditioning|\bA/C\b|keyless|start button|power window|console'
            . '|floor mat|carpet|storage|cup holder|visor|interior|cruise'],
    ];

    private const string DISTINCTIVE = '~\b(CarPlay|Android Auto|navigation|SiriusXM|Bose|Harman Kardon|Apple|EcoBoost'
        . '|Duramax|Bluetooth|adaptive|Sport|LATCH|TPMS|OnStar)\b~iu';
    private const array GENERIC = ['power windows', 'floor mats', 'cup holders', 'power locks', 'cruise control'];

    /**
     * @param array<string, list<string>> $tabs
     * @return array{total_crudo: int, total_final: int, categorias: array<string, list<string>>, features_kanvas: string}
     */
    public function build(array $tabs): array
    {
        $pool = [];
        $packages = [];
        $options = [];
        foreach ($tabs as $name => $items) {
            $tab = strtolower((string) $name);
            if (in_array($tab, ['specs', 'processingdiscounts'], true)) {
                continue;
            }
            if ($tab === 'options') {
                array_push($options, ...$items);

                continue;
            }

            $cleaned = $this->cleanByKey($items);
            $pool += $cleaned;
            if ($tab === 'package') {
                $packages += $cleaned;
            }
        }

        $categories = array_fill_keys(self::OUTPUT_ORDER, []);
        foreach ($pool ?: $this->cleanByKey($options) as $key => $item) {
            $category = isset($packages[$key]) ? 'Miscellaneous' : $this->categorize($item);
            $categories[$category][] = $item;
        }

        $categories = $this->cap($categories);
        $final = array_merge(...array_values($categories));

        return [
            'total_crudo' => $this->countRawItems($tabs),
            'total_final' => count($final),
            'categorias' => $categories,
            'features_kanvas' => implode('|', $final),
        ];
    }

    /** Raw counts include blank strings and ignored tabs so drops remain measurable. */
    private function countRawItems(array $tabs): int
    {
        return array_sum(array_map('count', $tabs));
    }

    /**
     * @param list<string> $rawItems
     * @return list<string>
     */
    public function clean(array $rawItems): array
    {
        return array_values($this->cleanByKey($rawItems));
    }

    private function cleanByKey(array $rawItems): array
    {
        $unique = [];
        foreach ($rawItems as $raw) {
            $item = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
            $item = $this->cutInlineExplanation($item);
            if (mb_strlen($item) > 120) {
                continue;
            }

            $item = str_replace('|', '/', $item);
            $item = trim(preg_replace('/([^\p{L}\p{N} ])\1+/u', '$1', $item) ?? '');
            if ($item !== '') {
                $unique[mb_strtolower($item)] ??= $item;
            }
        }

        return $unique;
    }

    /**
     * OWNER ASSUMPTION (undecided): cut before the 120-character check so only the label counts.
     * Change the inline explanation policy here when the owner confirms it.
     */
    private function cutInlineExplanation(string $item): string
    {
        $offset = stripos($item, ' -inc');

        return $offset === false ? $item : trim(substr($item, 0, $offset));
    }

    public function categorize(string $item): string
    {
        foreach (self::RULES as [$category, $pattern]) {
            if (preg_match('~' . $pattern . '~iu', $item)) {
                return $category;
            }
        }

        return 'Interior';
    }

    /**
     * Remainders favor the last categories unless the quota cannot cover one per active category.
     * In that case the first categories in quota order get one each until the quota runs out.
     *
     * @param array<string, list<string>> $categorias
     * @return array<string, list<string>>
     */
    public function cap(array $categorias, int $max = 63): array
    {
        $counts = array_map('count', $categorias);
        if (array_sum($counts) <= $max) {
            return $categorias;
        }

        $limits = array_fill_keys(array_keys($categorias), 0);
        $limits['Miscellaneous'] = min(max(0, $max), $counts['Miscellaneous']);
        $quota = $max - $limits['Miscellaneous'];
        while ($quota > 0) {
            $active = array_values(array_filter(self::QUOTA_ORDER, fn ($name) => $counts[$name] > $limits[$name]));
            $n = count($active);
            $base = intdiv($quota, $n);
            $remainder = $quota % $n;
            foreach ($active as $i => $name) {
                $extra = $base === 0 ? $i < $remainder : $i >= $n - $remainder;
                $take = min($base + (int) $extra, $counts[$name] - $limits[$name]);
                $limits[$name] += $take;
                $quota -= $take;
            }
        }

        foreach ($categorias as $name => $items) {
            $categorias[$name] = $this->mostSpecific($items, $limits[$name]);
        }

        return $categorias;
    }

    private function mostSpecific(array $items, int $limit): array
    {
        if ($limit === 0) {
            return [];
        }
        if (count($items) <= $limit) {
            return $items;
        }

        $scores = array_map($this->specificity(...), $items);
        // PHP's stable sort breaks ties by input order; intersect against the input to restore display order.
        arsort($scores);

        return array_values(array_intersect_key($items, array_slice($scores, 0, $limit, true)));
    }

    private function specificity(string $item): int
    {
        return 2 * preg_match('/\d/u', $item)
            + 2 * preg_match(self::DISTINCTIVE, $item)
            + max(0, substr_count($item, ' ') - 1)
            - (in_array(mb_strtolower($item), self::GENERIC, true) ? 2 : 0);
    }
}
