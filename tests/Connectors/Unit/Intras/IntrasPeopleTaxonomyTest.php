<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\Intras;

use Kanvas\Connectors\Intras\Support\IntrasPeopleTaxonomy;
use Kanvas\Guild\Customers\Classification\DataTransferObject\PeopleTaxonomy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IntrasPeopleTaxonomyTest extends TestCase
{
    /**
     * @return array<string, array{string, ?string, ?string}>
     */
    public static function titles(): array
    {
        return [
            'fixed case: comprador' => ['Comprador Sr', 'NIVEL 4', 'COMPRAS'],
            'contralor with another title' => ['Contralora Financiera', 'NIVEL 3', 'FINANZAS'],
            'contralor alone' => ['Contralor', 'NIVEL 1', 'FINANZAS'],
            'contralor general' => ['Contralor General', 'NIVEL 1', 'FINANZAS'],
            'senior next to a role word' => ['Gerente senior de planificación y análisis financiero', 'NIVEL 2', 'PLANIFICACION'],
            'vp' => ['VP de Gestión de Talento y Cultura', 'NIVEL 1', 'RECURSOS HUMANOS'],
            'first role word decides' => ['Asistente del Gerente General', 'NIVEL 4', null],
            'gerente general' => ['GERENTE GENERAL', 'NIVEL 1', null],
            'abogado socio' => ['Abogado Socio', 'NIVEL 1', 'DERECHO'],
            'abogado' => ['Abogada', 'NIVEL 2', 'DERECHO'],
            'auditor interno' => ['Auditor Interno', 'NIVEL 2', 'AUDITORIA'],
            'auditor' => ['Auditora', 'NIVEL 4', 'AUDITORIA'],
            'senior alone' => ['Diseñador Sr.', 'NIVEL 2', null],
            'senior before a role word' => ['Sr. Supervisor de Ventas', 'NIVEL 3', 'VENTAS'],
            'subgerente' => ['Subgerente de Compras', 'NIVEL 3', 'COMPRAS'],
            'gerente jr' => ['Gerente Jr. de Mercadeo', 'NIVEL 3', 'MERCADEO'],
            'superintendente alone' => ['Superintendente', 'NIVEL 1', null],
            'superintendente with another title' => ['Superintendente de Planta', 'NIVEL 2', 'PRODUCCION'],
            'consejero' => ['Miembro del Consejo', 'VIP', null],
            'area with a comma' => ['Coordinadora de Clima y Cultura', 'NIVEL 3', 'RELACIONES LABORALES, CLIMA Y CULTURA'],
            'no role word' => ['Médico', null, 'ADMINISTRACION'],
            'nothing' => ['Estudiante', null, null],
        ];
    }

    #[DataProvider('titles')]
    public function test_the_rules_follow_the_lineamientos(string $title, ?string $level, ?string $area): void
    {
        $this->assertSame(['level' => $level, 'area' => $area], $this->taxonomy()->classifyByRules($title));
    }

    public function test_every_rule_answers_a_value_of_the_taxonomy_and_compiles(): void
    {
        $taxonomy = $this->taxonomy();

        foreach (IntrasPeopleTaxonomy::VALUE['rules']['levels'] as $rule) {
            $this->assertTrue($taxonomy->hasLevel($rule['value']), $rule['value']);
            $this->assertNotFalse(preg_match('~' . $rule['pattern'] . '~u', ''), $rule['pattern']);
        }

        foreach (IntrasPeopleTaxonomy::VALUE['rules']['areas'] as $rule) {
            $this->assertTrue($taxonomy->hasArea($rule['value']), $rule['value']);
            $this->assertNotFalse(preg_match('~' . $rule['pattern'] . '~u', ''), $rule['pattern']);
        }
    }

    public function test_no_tag_contains_a_comma(): void
    {
        foreach ($this->taxonomy()->allTags() as $tag) {
            $this->assertStringNotContainsString(',', $tag);
        }
    }

    public function test_a_rules_edit_changes_the_hash_so_people_are_reclassified(): void
    {
        $edited = IntrasPeopleTaxonomy::VALUE;
        $edited['rules']['levels'][0]['value'] = 'NIVEL 2';

        $this->assertNotSame($this->taxonomy()->hash(), PeopleTaxonomy::fromSetting($edited)->hash());
    }

    public function test_a_rule_answering_a_value_outside_the_taxonomy_answers_nothing(): void
    {
        $edited = IntrasPeopleTaxonomy::VALUE;
        unset($edited['levels']['NIVEL 4']);

        $this->assertNull(PeopleTaxonomy::fromSetting($edited)->classifyByRules('Comprador')['level']);
    }

    private function taxonomy(): PeopleTaxonomy
    {
        return PeopleTaxonomy::fromSetting(IntrasPeopleTaxonomy::VALUE);
    }
}
