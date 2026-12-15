<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use PHPUnit\Framework\TestCase;

/**
 * El reparto de la puerta pública (`deploy/nginx/nginx.conf`) decide qué rutas contesta PHP y
 * cuáles pinta Nuxt. Es una línea, y equivocarse en ella no rompe ni la sintaxis ni la suite:
 * el producto instala y la ruta responde con el **404 de Nuxt** aunque PHP sepa servirla.
 *
 * Aquí no se levanta nginx (la suite no tiene contenedores); se comprueba la regla de verdad,
 * que es la que manda: se extrae la expresión regular del `location ~ ^/(…)$` del servidor
 * público y se le preguntan las rutas.
 *
 * Las tres preguntas, que son las tres formas de romperlo:
 *
 * 1. El recibo (`GET /recibos/<punch_uid>`, pieza 6) tiene que ir a PHP.
 * 2. Ninguna ruta que `App` sirva puede quedarse con Nuxt: se sacan de `src/Http/App.php`, así
 *    que una ruta nueva sin tocar nginx sale aquí y no en el navegador de quien instala.
 * 3. Y al revés: las que la interfaz necesita (`/entrar`, `/fichar`, `/api/estado`…) no pueden
 *    quedar tragadas por la regla de PHP.
 */
final class NginxRoutesTest extends TestCase
{
    /**
     * Rutas de la entrada pública que son de Nuxt **a propósito**: la interfaz las pinta y
     * reenvía al API interno (puerto 8081), donde todo va a PHP sin tabla de rutas.
     */
    private const DE_NUXT = ['/', '/entrar', '/salir', '/fichar', '/mis-marcas', '/api/estado'];

    /**
     * Rutas con identificador detrás. No son literales en `App` (las reconoce una expresión
     * regular), así que se piden a mano.
     */
    private const CON_UID = [
        '/recibos/7b02df09-a20c-4417-9607-32187c8dad84',
        '/admin/trabajadores/EMP-001/clave',
        '/admin/trabajadores/EMP-001/desactivar',
        '/admin/centros/CDMX-01/activar',
    ];

    public function testThePublicGateSendsTheReceiptRouteToPhp(): void
    {
        $patron = $this->patronDePhp();

        foreach (self::CON_UID as $ruta) {
            $this->assertSame(
                1,
                preg_match($patron, $ruta),
                sprintf('`%s` no está en la regla de PHP de nginx: por la puerta pública contestaría el 404 de Nuxt.', $ruta),
            );
        }
    }

    public function testNoRouteServedByPhpIsLeftToNuxt(): void
    {
        $patron = $this->patronDePhp();
        $fuente = (string) file_get_contents(dirname(__DIR__) . '/src/Http/App.php');

        $this->assertGreaterThanOrEqual(1, preg_match_all("#\\\$path === '(/[^']*)'#", $fuente, $coincidencias));
        $rutas = array_values(array_unique($coincidencias[1]));
        $this->assertContains('/panel', $rutas);
        $this->assertContains('/informe.csv', $rutas);

        $olvidadas = [];
        foreach ($rutas as $ruta) {
            if (in_array($ruta, self::DE_NUXT, true)) {
                continue;
            }
            if (preg_match($patron, $ruta) !== 1) {
                $olvidadas[] = $ruta;
            }
        }

        $this->assertSame(
            [],
            $olvidadas,
            'Estas rutas las sirve PHP pero nginx las manda a Nuxt (404 en la puerta pública): ' . implode(', ', $olvidadas),
        );
    }

    public function testTheRoutesTheInterfaceNeedsStayWithNuxt(): void
    {
        $patron = $this->patronDePhp();

        foreach (self::DE_NUXT as $ruta) {
            $this->assertSame(
                0,
                preg_match($patron, $ruta),
                sprintf('`%s` es de Nuxt en la entrada pública y la regla de PHP se la está tragando.', $ruta),
            );
        }
    }

    /** La expresión regular del `location ~ ^/(…)$` del servidor público, lista para `preg_match`. */
    private function patronDePhp(): string
    {
        $conf = (string) file_get_contents(dirname(__DIR__) . '/deploy/nginx/nginx.conf');

        $this->assertSame(
            1,
            preg_match('#^\s*location ~ (?<regla>\^/.*) \{$#m', $conf, $m),
            'No hay ninguna regla `location ~ ^/(…)` en deploy/nginx/nginx.conf: se cambió la forma de la tabla.',
        );

        return '#' . $m['regla'] . '#';
    }
}
