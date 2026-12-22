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
 * Los textos de `STATEMENTS` son los que hoy imprime el recibo; los definitivos los redacta
 * `compliance` (ver `PENDING_REVIEW` al final). Mientras no lleguen, cada frase dice lo que
 * acredita y —cuando toca— lo que **no** acredita, porque callar eso es el defecto de producto
 * que esta pieza existe para evitar.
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
            'statement' => 'Constancia de conservación NOM-151: la emitió un prestador de servicios de certificación acreditado por la Secretaría de Economía (token RFC 3161).',
            'attests_third_party' => true,
        ],
        self::PUBLIC_ANCHOR => [
            'label' => 'anclaje público',
            // La frase que exige la tarjeta, palabra por palabra: acredita existencia y dice
            // expresamente que no es una constancia.
            'statement' => 'Anclaje público: acredita existencia desde la fecha de la prueba; no es una constancia NOM-151, porque no la emite un prestador acreditado.',
            'attests_third_party' => true,
        ],
        self::SELF_SIGNED => [
            'label' => 'sello propio',
            'statement' => 'Sello propio de la instalación: acredita que el documento no ha cambiado desde que se selló, pero no lo refrenda un tercero independiente.',
            'attests_third_party' => false,
        ],
        self::TEST => [
            'label' => 'sello de pruebas',
            'statement' => 'Sello de pruebas: lo emitió una autoridad de sellado de demostración. No acredita nada ante un tercero.',
            'attests_third_party' => false,
        ],
    ];

    /**
     * Textos pendientes de la redacción de `compliance`. Se dejan aquí, a la vista, en vez de
     * escondidos en el código: si una pantalla o un recibo usa uno de estos textos, este arreglo
     * es la lista de lo que falta por revisar.
     *
     * @var array<string, string>
     */
    public const PENDING_REVIEW = [
        'psc_nom151.statement' => 'compliance: frase definitiva de la constancia (hoy dice lo que acredita, en lenguaje llano).',
        'public_anchor.statement' => 'compliance: frase definitiva del anclaje; la negación «no es una constancia NOM-151» es requisito de producto y no se puede quitar.',
        'self_signed.statement' => 'compliance: frase definitiva del sello propio.',
        'test.statement' => 'compliance: frase definitiva del sello de pruebas.',
        'anchor.receipt_note' => 'compliance: nota que acompaña a la prueba dentro del recibo, junto al nivel.',
    ];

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
     * Lo que se le enseña al administrador cuando duda entre niveles: cuatro líneas, ni una
     * palabra más. Se usa en la pantalla de anclaje y en el mensaje de error de la activación.
     *
     * @return list<string>
     */
    public static function catalogue(): array
    {
        $lines = [];
        foreach (self::ALL as $level) {
            $lines[] = sprintf('%s — %s', self::STATEMENTS[$level]['label'], self::STATEMENTS[$level]['statement']);
        }

        return $lines;
    }
}
