<?php

declare(strict_types=1);

namespace Kanvas\Connectors\EchoPay\Enums;

use Baka\Support\Str;

enum DominicanProvinceEnum: string
{
    case DISTRITO_NACIONAL = '01';
    case AZUA = '02';
    case BAHORUCO = '03';
    case BARAHONA = '04';
    case DAJABON = '05';
    case DUARTE = '06';
    case ELIAS_PINA = '07';
    case EL_SEIBO = '08';
    case ESPAILLAT = '09';
    case INDEPENDENCIA = '10';
    case LA_ALTAGRACIA = '11';
    case LA_ROMANA = '12';
    case LA_VEGA = '13';
    case MARIA_TRINIDAD_SANCHEZ = '14';
    case MONTE_CRISTI = '15';
    case PEDERNALES = '16';
    case PERAVIA = '17';
    case PUERTO_PLATA = '18';
    case HERMANAS_MIRABAL = '19';
    case SAMANA = '20';
    case SAN_CRISTOBAL = '21';
    case SAN_JUAN = '22';
    case SAN_PEDRO_DE_MACORIS = '23';
    case SANCHEZ_RAMIREZ = '24';
    case SANTIAGO = '25';
    case SANTIAGO_RODRIGUEZ = '26';
    case VALVERDE = '27';
    case MONSENOR_NOUEL = '28';
    case MONTE_PLATA = '29';
    case HATO_MAYOR = '30';
    case SAN_JOSE_DE_OCOA = '31';
    case SANTO_DOMINGO = '32';

    private const array ALIASES = [
        'dn' => self::DISTRITO_NACIONAL,
        'santo domingo de guzman' => self::DISTRITO_NACIONAL,
        'santo domingo dn' => self::DISTRITO_NACIONAL,
        'santo domingo distrito nacional' => self::DISTRITO_NACIONAL,
        'sd' => self::SANTO_DOMINGO,
        'santo domingo este' => self::SANTO_DOMINGO,
        'santo domingo oeste' => self::SANTO_DOMINGO,
        'santo domingo norte' => self::SANTO_DOMINGO,
        'baoruco' => self::BAHORUCO,
        'el seybo' => self::EL_SEIBO,
        'montecristi' => self::MONTE_CRISTI,
        'salcedo' => self::HERMANAS_MIRABAL,
    ];

    private const array DOMINICAN_COUNTRIES = ['', 'do', 'dom', 'republica dominicana', 'dominican republic'];

    public static function fromName(string $name): ?self
    {
        $code = trim($name);

        if (preg_match('/^\d{1,2}$/', $code)) {
            return self::tryFrom(str_pad($code, 2, '0', STR_PAD_LEFT));
        }

        $key = self::normalize($name);
        $key = preg_replace('/^provincia (de )?/', '', $key);

        if (preg_match('/^\d+$/', $key)) {
            return null;
        }

        if (isset(self::ALIASES[$key])) {
            return self::ALIASES[$key];
        }

        foreach (self::cases() as $case) {
            if (str_replace('_', ' ', strtolower($case->name)) === $key) {
                return $case;
            }
        }

        return null;
    }

    public static function billingStateFor(mixed $state, mixed $country): string
    {
        $state = trim(self::scalarToString($state));

        if (! self::isDominicanCountry($country)) {
            return $state;
        }

        return self::fromName($state)?->value ?? $state;
    }

    private static function isDominicanCountry(mixed $country): bool
    {
        return in_array(self::normalize(self::scalarToString($country)), self::DOMINICAN_COUNTRIES, true);
    }

    private static function scalarToString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function normalize(string $value): string
    {
        return Str::slug($value, ' ');
    }
}
