<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Anchor;

use InvalidArgumentException;

/**
 * Los cuatro niveles de prueba que el producto declara, y lo que se puede decir de cada uno.
 *
 * Existen porque «sellada» a secas es una frase que miente por omisión: no es lo mismo un token
 * de un PSC acreditado por la Secretaría de Economía que una huella anclada en Bitcoin. Los dos
 * acreditan que el documento existía y no ha cambiado desde entonces; sólo el primero lo emite
 * un tercero acreditado, y sólo ése es una constancia de conservación NOM-151.
 *
 * El nivel **no** es un campo libre que alguien escriba: lo declara la implementación del
 * proveedor (`SealingProvider::level()`) y se copia a la evidencia al emitirla. Un recibo se lee
 * años después, cuando la configuración ya cambió, así que el nivel viaja con la prueba.
 *
 * Los textos de `STATEMENTS` y la nota del recibo los entregó `compliance` el 22-dic-2026
 * (tarjeta `t_e5b85244`; la entrega es la carpeta `openclockin-legal-v1.2-niveles-2026-12-22`).
 * Cada frase dice lo que acredita y —cuando toca— lo que **no** acredita, porque callar eso es
 * el defecto de producto que esta pieza existe para evitar. **Ninguna está revisada por un
 * abogado**: la revisión se pide con identificador desde esa entrega (`RL-NIV-…`) y hasta que
 * llegue, el estado de estos textos es «pendiente».
 */
final class SealLevel
{
    /** Token RFC 3161 de un PSC acreditado: es una constancia de conservación NOM-151. */
    public const PSC_NOM151 = 'psc_nom151';

    /** Huella anclada en una cadena pública o un registro abierto. NO es una constancia. */
    public const PUBLIC_ANCHOR = 'public_anchor';

    /** Sello propio de la instancia con la clave del cliente: acredita integridad, no tercero. */
    public const SELF_SIGNED = 'self_signed';

    /** Fixtures del demo: sirve para enseñar el producto, no para probar nada. */
    public const TEST = 'test';

    /**
     * La negación que acompaña a un sello propio cuando lo emite la TSA de la instancia
     * (`bin/tsa-serve`). No es un quinto nivel: es la frase que impide que «sello propio»
     * se lea como «constancia». La frase completa del nivel es de `compliance`
     * (`STATEMENTS`); esta nota es la declaración negativa que el recibo y la pantalla
     * tienen que poder enseñar sin reescribir ese texto.
     */
    public const SELF_SIGNED_NOTE = 'sello propio de la instancia: no es una constancia NOM-151';

    public const ALL = [self::PSC_NOM151, self::PUBLIC_ANCHOR, self::SELF_SIGNED, self::TEST];

    /**
     * Cómo se presenta cada nivel. `label` es la marca corta que va en la interfaz y en el
     * recibo; `statement` es la frase completa, la que no deja duda.
     *
     * @var array<string, array{label: string, statement: string, attests_third_party: bool}>
     */
    public const STATEMENTS = [
        self::PSC_NOM151 => [
            'label' => 'constancia de conservación NOM-151',
            'statement' => 'Constancia de conservación NOM-151: token de sellado de tiempo (RFC 3161) emitido por un prestador de servicios de certificación acreditado por la Secretaría de Economía. Acredita que este documento existía con este contenido desde la hora que indica y que no ha cambiado después. Que la persona estuviera en el centro a esa hora lo sostiene el registro del libro, no el token.',
            'attests_third_party' => true,
        ],
        self::PUBLIC_ANCHOR => [
            'label' => 'anclaje público',
            // La frase que exige la tarjeta: acredita existencia desde el instante del anclaje,
            // dice que no acredita la presencia de la persona y conserva la negación
            // «no es una constancia NOM-151», palabra por palabra (la protege una prueba).
            'statement' => 'Anclaje público: la huella SHA-256 de este documento está publicada en una cadena pública de bloques o en un registro de transparencia abierto. Acredita que el documento existía en el instante del anclaje y que no ha cambiado desde entonces. No acredita que la persona estuviera en el centro a la hora marcada —eso lo sostiene el registro del libro— y no es una constancia NOM-151, porque no la emite un prestador de servicios de certificación acreditado.',
            'attests_third_party' => true,
        ],
        self::SELF_SIGNED => [
            'label' => 'sello propio',
            'statement' => 'Sello propio: lo firmó esta instalación con la clave del cliente, así que no lo refrenda un tercero. Acredita que el documento no ha cambiado desde que se selló, siempre que se compruebe con la clave pública que el cliente haya publicado; la hora que marca es la del servidor y no la respalda nadie de fuera de la organización.',
            'attests_third_party' => false,
        ],
        self::TEST => [
            'label' => 'sello de pruebas',
            'statement' => 'Sello de pruebas: lo emitió la autoridad de sellado de la demostración, no un prestador de servicios de certificación. Sirve para enseñar el producto y comprobar la instalación; no acredita nada ante un tercero y no debe usarse como prueba.',
            'attests_third_party' => false,
        ],
    ];

    /**
     * La nota que acompaña a la prueba de anclaje dentro del recibo, junto al nivel
     * (`anchors[].note`). Dice lo que el lector puede hacer con el paquete —comprobarlo sin
     * confiar en nosotros— y qué significa que todavía no haya bloque.
     */
    public const RECEIPT_NOTE = 'Esta prueba lleva sólo la huella SHA-256 del documento —ningún dato de la persona— y se comprueba sin nuestro sistema y sin conexión. Mientras esté «pendiente de bloque», el anclaje ya se envió pero el instante todavía no se puede afirmar.';

    /**
     * Lo que queda pendiente sobre estos textos, a la vista.
     *
     * Los cuatro textos y la nota del recibo los entregó `compliance` el 22-dic-2026: no queda
     * ninguno por redactar. Lo que falta es la **revisión del abogado**, que se pide con
     * identificador (`RL-NIV-01` a `RL-NIV-10`) desde la entrega
     * `openclockin-legal-v1.2-niveles-2026-12-22/` (`PREGUNTAS-ABOGADO-v1.2.md`); tres
     * identificadores (`AC-NIV-01` a `AC-NIV-03`) son comprobaciones del equipo y una de ellas
     * bloquea esa revisión. Ninguna frase de esta clase está revisada por un abogado.
     *
     * @var array<string, string>
     */
    public const PENDING_REVIEW = [];

    /** @throws InvalidArgumentException si el nivel no es uno de los cuatro */
    public static function assertKnown(string $level): string
    {
        if (! in_array($level, self::ALL, true)) {
            throw new InvalidArgumentException(sprintf(
                'nivel de prueba desconocido: «%s» (los que existen: %s)',
                $level,
                implode(', ', self::ALL),
            ));
        }

        return $level;
    }

    /** @throws InvalidArgumentException */
    public static function label(string $level): string
    {
        return self::STATEMENTS[self::assertKnown($level)]['label'];
    }

    /** @throws InvalidArgumentException */
    public static function statement(string $level): string
    {
        return self::STATEMENTS[self::assertKnown($level)]['statement'];
    }

    /**
     * ¿La prueba la respalda un tercero independiente? Es la pregunta que de verdad se hace
     * quien mira un recibo, y la que un anclaje público sí contesta que sí y un sello propio no.
     *
     * @throws InvalidArgumentException
     */
    public static function attestsThirdParty(string $level): bool
    {
        return self::STATEMENTS[self::assertKnown($level)]['attests_third_party'];
    }

    /**
     * La nota que acompaña al nivel del sello dentro del recibo. Hoy sólo el sello propio
     * tiene algo que negar: lo demás ya lo dice su frase. Devuelve cadena vacía cuando no
     * hay nota, y el recibo omite la clave en ese caso (un campo vacío en un documento que
     * se firma es ruido que parece afirmación).
     */
    public static function note(string $level): string
    {
        return $level === self::SELF_SIGNED ? self::SELF_SIGNED_NOTE : '';
    }

    /**
     * La nota que acompaña a la prueba de anclaje dentro del recibo. No se repite por nivel:
     * es la misma para cualquier anclaje y no lleva datos de nadie.
     */
    public static function receiptNote(): string
    {
        return self::RECEIPT_NOTE;
    }

    /**
     * Lo que se le enseña al administrador cuando duda entre niveles: cuatro líneas, ni una
     * palabra más. Se usa en la pantalla de anclaje y en el mensaje de error de la activación.
     *
     * Cada frase empieza por el nombre del nivel, así que la línea no lo repite: decir
     * «sello de pruebas — Sello de pruebas: …» era ruido en la pantalla.
     *
     * @return list<string>
     */
    public static function catalogue(): array
    {
        $lines = [];
        foreach (self::ALL as $level) {
            $label = self::STATEMENTS[$level]['label'];
            $statement = self::STATEMENTS[$level]['statement'];
            $lines[] = stripos($statement, $label) === 0 ? $statement : sprintf('%s — %s', $label, $statement);
        }

        return $lines;
    }
}
