<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Intras\Support;

/**
 * INTRAS's own classification: its "Lineamientos creación ejecutivos y empresas" (Nov 2, 2026),
 * answered in SIPGO's Nivel and Área catalog values. It reaches the classifier as the
 * people_classification_taxonomy app setting, so this is only what the setup command writes there.
 *
 * Patterns run against PeopleTaxonomy::normalizeTitle() output: lower case, no accents, single spaces.
 * Longer phrases sit before shorter ones they contain, and a lookahead rule before its plain twin,
 * because ties at the same place and length go by list order.
 */
final class IntrasPeopleTaxonomy
{
    /** A word and its feminine / plural forms: "gerente" also matches "gerentes". */
    private const string FORMS = '(?:a|as|o|os|es|s)?\b';

    /** Followed by another word: "Contralor Financiero", not "Contralor". */
    private const string MORE = '(?= )';

    public const array VALUE = [
        'levels' => [
            'NIVEL 1' => [
                'label' => 'NIVEL 1',
                'tag' => 'Nivel: NIVEL 1',
            ],
            'NIVEL 2' => [
                'label' => 'NIVEL 2',
                'tag' => 'Nivel: NIVEL 2',
            ],
            'NIVEL 3' => [
                'label' => 'NIVEL 3',
                'tag' => 'Nivel: NIVEL 3',
            ],
            'NIVEL 4' => [
                'label' => 'NIVEL 4',
                'tag' => 'Nivel: NIVEL 4',
            ],
            'VIP' => [
                'label' => 'VIP',
                'tag' => 'Nivel: VIP',
            ],
            'VIP PLUS' => [
                'label' => 'VIP PLUS',
                'tag' => 'Nivel: VIP PLUS',
            ],
        ],
        'areas' => [
            'ADMINISTRACION' => [
                'label' => 'ADMINISTRACION',
                'tag' => 'Área: ADMINISTRACION',
            ],
            'AUDITORIA' => [
                'label' => 'AUDITORIA',
                'tag' => 'Área: AUDITORIA',
            ],
            'CALIDAD' => [
                'label' => 'CALIDAD',
                'tag' => 'Área: CALIDAD',
            ],
            'CAPACITACION Y DESARROLLO' => [
                'label' => 'CAPACITACION Y DESARROLLO',
                'tag' => 'Área: CAPACITACION Y DESARROLLO',
            ],
            'COLEGIOS' => [
                'label' => 'COLEGIOS',
                'tag' => 'Área: COLEGIOS',
            ],
            'COMPENSACION Y BENEFICIOS' => [
                'label' => 'COMPENSACION Y BENEFICIOS',
                'tag' => 'Área: COMPENSACION Y BENEFICIOS',
            ],
            'COMPRAS' => [
                'label' => 'COMPRAS',
                'tag' => 'Área: COMPRAS',
            ],
            'COMUNICACION INTERNA' => [
                'label' => 'COMUNICACION INTERNA',
                'tag' => 'Área: COMUNICACION INTERNA',
            ],
            'CREDITOS Y COBROS' => [
                'label' => 'CREDITOS Y COBROS',
                'tag' => 'Área: CREDITOS Y COBROS',
            ],
            'CUENTAS POR PAGAR' => [
                'label' => 'CUENTAS POR PAGAR',
                'tag' => 'Área: CUENTAS POR PAGAR',
            ],
            'DERECHO' => [
                'label' => 'DERECHO',
                'tag' => 'Área: DERECHO',
            ],
            'DISTRIBUCION & LOGISTICA' => [
                'label' => 'DISTRIBUCION & LOGISTICA',
                'tag' => 'Área: DISTRIBUCION & LOGISTICA',
            ],
            'FINANZAS' => [
                'label' => 'FINANZAS',
                'tag' => 'Área: FINANZAS',
            ],
            'INFORMATICA-SISTEMAS' => [
                'label' => 'INFORMATICA-SISTEMAS',
                'tag' => 'Área: INFORMATICA-SISTEMAS',
            ],
            'INNOVACION' => [
                'label' => 'INNOVACION',
                'tag' => 'Área: INNOVACION',
            ],
            'INVESTIGACION DE MERCADOS' => [
                'label' => 'INVESTIGACION DE MERCADOS',
                'tag' => 'Área: INVESTIGACION DE MERCADOS',
            ],
            'LOGISTICA' => [
                'label' => 'LOGISTICA',
                'tag' => 'Área: LOGISTICA',
            ],
            'MANTENIMIENTO' => [
                'label' => 'MANTENIMIENTO',
                'tag' => 'Área: MANTENIMIENTO',
            ],
            'MERCADEO' => [
                'label' => 'MERCADEO',
                'tag' => 'Área: MERCADEO',
            ],
            'MERCHANDISING' => [
                'label' => 'MERCHANDISING',
                'tag' => 'Área: MERCHANDISING',
            ],
            'OPERACIONES' => [
                'label' => 'OPERACIONES',
                'tag' => 'Área: OPERACIONES',
            ],
            'PLANIFICACION' => [
                'label' => 'PLANIFICACION',
                'tag' => 'Área: PLANIFICACION',
            ],
            'PRENSA' => [
                'label' => 'PRENSA',
                'tag' => 'Área: PRENSA',
            ],
            'PRODUCCION' => [
                'label' => 'PRODUCCION',
                'tag' => 'Área: PRODUCCION',
            ],
            'PROMOCION' => [
                'label' => 'PROMOCION',
                'tag' => 'Área: PROMOCION',
            ],
            'PROPIETARIOS' => [
                'label' => 'PROPIETARIOS',
                'tag' => 'Área: PROPIETARIOS',
            ],
            'PROYECTOS' => [
                'label' => 'PROYECTOS',
                'tag' => 'Área: PROYECTOS',
            ],
            'PUBLICIDAD' => [
                'label' => 'PUBLICIDAD',
                'tag' => 'Área: PUBLICIDAD',
            ],
            'RECLUTAMIENTO Y SELECCION' => [
                'label' => 'RECLUTAMIENTO Y SELECCION',
                'tag' => 'Área: RECLUTAMIENTO Y SELECCION',
            ],
            'RECURSOS HUMANOS' => [
                'label' => 'RECURSOS HUMANOS',
                'tag' => 'Área: RECURSOS HUMANOS',
            ],
            'REGISTRO Y CONTROL' => [
                'label' => 'REGISTRO Y CONTROL',
                'tag' => 'Área: REGISTRO Y CONTROL',
            ],
            // Tag::normalizeNames splits on commas.
            'RELACIONES LABORALES, CLIMA Y CULTURA' => [
                'label' => 'RELACIONES LABORALES, CLIMA Y CULTURA',
                'tag' => 'Área: RELACIONES LABORALES / CLIMA Y CULTURA',
            ],
            'RELACIONES PUBLICAS' => [
                'label' => 'RELACIONES PUBLICAS',
                'tag' => 'Área: RELACIONES PUBLICAS',
            ],
            'SALUD Y SEGURIDAD OCUPACIONAL' => [
                'label' => 'SALUD Y SEGURIDAD OCUPACIONAL',
                'tag' => 'Área: SALUD Y SEGURIDAD OCUPACIONAL',
            ],
            'SEGURIDAD DE BIENES' => [
                'label' => 'SEGURIDAD DE BIENES',
                'tag' => 'Área: SEGURIDAD DE BIENES',
            ],
            'SERVICIO AL CLIENTE' => [
                'label' => 'SERVICIO AL CLIENTE',
                'tag' => 'Área: SERVICIO AL CLIENTE',
            ],
            'SOSTENIBILIDAD Y RESPONSABILIDAD SOCIAL' => [
                'label' => 'SOSTENIBILIDAD Y RESPONSABILIDAD SOCIAL',
                'tag' => 'Área: SOSTENIBILIDAD Y RESPONSABILIDAD SOCIAL',
            ],
            'VENTAS' => [
                'label' => 'VENTAS',
                'tag' => 'Área: VENTAS',
            ],
        ],
        'rules' => [
            'levels' => [
                // The document's fixed cases.
                [
                    'pattern' => '\b(?:abogado socio|abogada socia)' . self::FORMS,
                    'value' => 'NIVEL 1',
                ],
                [
                    'pattern' => '\b(?:auditor interno|auditora interna)' . self::FORMS,
                    'value' => 'NIVEL 2',
                ],
                [
                    'pattern' => '\b(?:abogado|abogada)' . self::FORMS,
                    'value' => 'NIVEL 2',
                ],
                [
                    'pattern' => '\b(?:auditor|comprador|contador|recepcionista|secretari|tesorer|vendedor)' . self::FORMS,
                    'value' => 'NIVEL 4',
                ],
                // "Contralor" alone or "Contralor General" is NIVEL 1; with any other title NIVEL 3.
                [
                    'pattern' => '\bcontralor' . self::FORMS . self::MORE . '(?! general\b)',
                    'value' => 'NIVEL 3',
                ],
                [
                    'pattern' => '\bcontralor' . self::FORMS,
                    'value' => 'NIVEL 1',
                ],
                [
                    'pattern' => '\bsubcontralor' . self::FORMS,
                    'value' => 'NIVEL 2',
                ],
                [
                    'pattern' => '\b(?:administrador|administradora|gerente|director|directora) (?:general|nacional|pais|country)\b',
                    'value' => 'NIVEL 1',
                ],
                [
                    'pattern' => '\bprimer(?:a)? gerente\b',
                    'value' => 'NIVEL 1',
                ],
                [
                    'pattern' => '\b(?:country|general) manager\b|\bmanaging director\b',
                    'value' => 'NIVEL 1',
                ],
                [
                    'pattern' => '\b(?:vicepresidente|vicepresidenta|presidente|presidenta|propietari|socio|socia|dueno|duena|fundador|owner|founder)' . self::FORMS,
                    'value' => 'NIVEL 1',
                ],
                [
                    'pattern' => '\b(?:vp|svp|evp|avp|ceo|cfo|coo|cio|cto|cmo|chro|cco|cro|cdo|chief)\b',
                    'value' => 'NIVEL 1',
                ],
                [
                    'pattern' => '\b(?:director|directora)' . self::FORMS,
                    'value' => 'NIVEL 1',
                ],
                // "Superintendente" alone is NIVEL 1; with another title NIVEL 2.
                [
                    'pattern' => '\bsuperintendente' . self::FORMS . self::MORE,
                    'value' => 'NIVEL 2',
                ],
                [
                    'pattern' => '\bsuperintendente' . self::FORMS,
                    'value' => 'NIVEL 1',
                ],
                [
                    'pattern' => '\b(?:accionista|miembro del consejo|consejer[oa])s?\b',
                    'value' => 'VIP',
                ],
                [
                    'pattern' => '\bgerente (?:jr|junior)\b',
                    'value' => 'NIVEL 3',
                ],
                [
                    'pattern' => '\b(?:subgerente|sub gerente)' . self::FORMS,
                    'value' => 'NIVEL 3',
                ],
                [
                    'pattern' => '\b(?:subadministrador|subencargad)' . self::FORMS,
                    'value' => 'NIVEL 4',
                ],
                [
                    'pattern' => '\b(?:subdirector|subdirectora|sub director)' . self::FORMS,
                    'value' => 'NIVEL 2',
                ],
                [
                    'pattern' => '\b(?:gerente|manager|jefe|jefa|head)' . self::FORMS,
                    'value' => 'NIVEL 2',
                ],
                [
                    'pattern' => '\b(?:administrador|administradora|asesor|consultor|coordinador|coordinadora|ejecutivo|ejecutiva|encargad|especialista|generalista|gestor|gestora|ingenier|lider|planificador|planificadora|responsable|supervisor|supervisora|lead|leader|specialist|coordinator|engineer|consultant|advisor)' . self::FORMS,
                    'value' => 'NIVEL 3',
                ],
                [
                    'pattern' => '\b(?:agente|analista|asistente|auxiliar|cajer|conserje|digitador|digitadora|facilitador|facilitadora|oficial|operador|operadora|pasante|programador|programadora|promotor|promotora|representante|soporte|tecnic|trainee|analyst|assistant|officer|intern)' . self::FORMS,
                    'value' => 'NIVEL 4',
                ],
                // "Diseñador Sr." is NIVEL 2, but "Sr. Supervisor" is a supervisor.
                [
                    'pattern' => '\b(?:senior|sr)\b',
                    'value' => 'NIVEL 2',
                    'fallback' => true,
                ],
            ],
            'areas' => [
                [
                    'pattern' => '\bcuentas por pagar\b',
                    'value' => 'CUENTAS POR PAGAR',
                ],
                [
                    'pattern' => '\bcomunicacion(?:es)? interna',
                    'value' => 'COMUNICACION INTERNA',
                ],
                [
                    'pattern' => '\binvestigacion de mercado',
                    'value' => 'INVESTIGACION DE MERCADOS',
                ],
                [
                    'pattern' => '\binteligencia comercial\b',
                    'value' => 'MERCADEO',
                ],
                [
                    'pattern' => '\b(?:servicio|atencion|experiencia) al cliente|\bexperiencia del cliente|\bcustomer|\bcrm\b|\bcall center\b|\bcontact center\b',
                    'value' => 'SERVICIO AL CLIENTE',
                ],
                [
                    'pattern' => '\bsalud (?:y seguridad )?ocupacional|\bseguridad (?:y salud )?ocupacional|\bseguridad industrial|\bsso\b|\bhse\b|\bsst\b',
                    'value' => 'SALUD Y SEGURIDAD OCUPACIONAL',
                ],
                [
                    'pattern' => '\bciberseguridad|\bseguridad de (?:la )?informacion|\bseguridad informatica',
                    'value' => 'INFORMATICA-SISTEMAS',
                ],
                [
                    'pattern' => '\bseguridad\b|\bprevencion de perdidas',
                    'value' => 'SEGURIDAD DE BIENES',
                ],
                [
                    'pattern' => '\brelaciones laborales|\bclima\b|\bcultura\b',
                    'value' => 'RELACIONES LABORALES, CLIMA Y CULTURA',
                ],
                [
                    'pattern' => '\brelaciones publicas|\bcomunicacion|\basuntos (?:corporativos|publicos)',
                    'value' => 'RELACIONES PUBLICAS',
                ],
                [
                    'pattern' => '\bresponsabilidad social|\bsostenibilidad|\brse\b',
                    'value' => 'SOSTENIBILIDAD Y RESPONSABILIDAD SOCIAL',
                ],
                [
                    'pattern' => '\bcompensacion|\bbeneficios\b',
                    'value' => 'COMPENSACION Y BENEFICIOS',
                ],
                [
                    'pattern' => '\breclutamiento|\bseleccion\b|\badquisicion de talento|\btalent acquisition',
                    'value' => 'RECLUTAMIENTO Y SELECCION',
                ],
                [
                    'pattern' => '\bcapacitacion|\bformacion\b|\bentrenamiento|\baprendizaje|\bdesarrollo organizacional|\bdesarrollo humano|\btraining\b',
                    'value' => 'CAPACITACION Y DESARROLLO',
                ],
                [
                    'pattern' => '\brecursos humanos|\bgestion humana|\btalento humano|\brrhh\b|\brr hh\b|\bnomina|\bpersonal\b|\bpeople\b|\bhr\b|\bgestion del talento|\btalento\b',
                    'value' => 'RECURSOS HUMANOS',
                ],
                [
                    'pattern' => '\bcobros?\b|\bcreditos?\b|\bfacturacion|\bcobranza',
                    'value' => 'CREDITOS Y COBROS',
                ],
                [
                    'pattern' => '\bfinanz|\bfinancier|\bcontabilidad|\bcontador|\bcontable|\btesor|\bcontralor|\bcontroller|\bpresupuesto|\bimpuestos|\bfiscal\b|\bfinance',
                    'value' => 'FINANZAS',
                ],
                [
                    'pattern' => '\bauditor|\bcumplimiento|\briesgo|\bcompliance|\bcontrol interno',
                    'value' => 'AUDITORIA',
                ],
                [
                    'pattern' => '\blegal\b|\bjuridic|\babogad|\bderecho\b|\blegales\b',
                    'value' => 'DERECHO',
                ],
                [
                    'pattern' => '\binformatica|\bsistemas\b|\btecnologia|\bti\b|\bit\b|\bsoftware|\bdatos\b|\bdata\b|\bdigital\b|\binfraestructura|\bprogramador|\bdesarrollador|\bdevops|\bredes\b|\bbase de datos',
                    'value' => 'INFORMATICA-SISTEMAS',
                ],
                [
                    'pattern' => '\bmercadeo|\bmarketing|\bmarca\b|\bmarcas\b|\bbrand',
                    'value' => 'MERCADEO',
                ],
                [
                    'pattern' => '\bpublicidad',
                    'value' => 'PUBLICIDAD',
                ],
                [
                    'pattern' => '\bmerchandising',
                    'value' => 'MERCHANDISING',
                ],
                [
                    'pattern' => '\bpromocion',
                    'value' => 'PROMOCION',
                ],
                [
                    'pattern' => '\bventas?\b|\bcomercial|\bnegocios?\b|\btelemarketing|\bvendedor|\bpromotor|\bsales\b|\bcuentas clave|\bkey account|\bbusiness development',
                    'value' => 'VENTAS',
                ],
                [
                    'pattern' => '\bcompras?\b|\bcomprador|\bprocurement|\badquisiciones|\bsourcing',
                    'value' => 'COMPRAS',
                ],
                [
                    'pattern' => '\bcalidad|\bquality|\bprocesos\b|\bmejora continua',
                    'value' => 'CALIDAD',
                ],
                [
                    'pattern' => '\bproyectos?\b|\bpmo\b|\bproject',
                    'value' => 'PROYECTOS',
                ],
                [
                    'pattern' => '\bplanificacion|\bplaneacion|\bplanificador|\bestrategi|\bplanning',
                    'value' => 'PLANIFICACION',
                ],
                [
                    'pattern' => '\binnovacion|\binnovation',
                    'value' => 'INNOVACION',
                ],
                [
                    'pattern' => '\bproduccion|\bmanufactura|\bplanta\b|\bproduction',
                    'value' => 'PRODUCCION',
                ],
                [
                    'pattern' => '\bmantenimiento|\bmaintenance',
                    'value' => 'MANTENIMIENTO',
                ],
                [
                    'pattern' => '\bdistribucion|\binventario|\bsupply chain|\bcadena de suministro|\btransporte|\btransportacion|\btrafico',
                    'value' => 'DISTRIBUCION & LOGISTICA',
                ],
                [
                    'pattern' => '\blogistica|\balmacen|\blogistics|\bwarehouse',
                    'value' => 'LOGISTICA',
                ],
                [
                    'pattern' => '\boperaciones|\boperacional|\baduana|\bexportacion|\bimportacion|\boperations',
                    'value' => 'OPERACIONES',
                ],
                [
                    'pattern' => '\bprensa\b|\bperiodista|\beditor\b|\beditora\b|\bredaccion',
                    'value' => 'PRENSA',
                ],
                [
                    'pattern' => '\bcolegio|\bdocente|\bprofesor|\bacademic|\bmaestr[oa]\b|\beducacion',
                    'value' => 'COLEGIOS',
                ],
                [
                    'pattern' => '\bregistro\b',
                    'value' => 'REGISTRO Y CONTROL',
                ],
                [
                    'pattern' => '\bpropietari|\bdueno|\bduena|\bsocio\b|\bsocia\b|\baccionista|\bfundador|\bowner|\bfounder',
                    'value' => 'PROPIETARIOS',
                ],
                [
                    'pattern' => '\badministracion|\badministrativ|\bsucursal|\bmedic[oa]\b|\boficina\b',
                    'value' => 'ADMINISTRACION',
                ],
            ],
        ],
    ];
}
