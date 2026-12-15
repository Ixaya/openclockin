<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Lo que viaja en el paquete y nadie ejecuta en una prueba de producto: el compose y la URL
 * de §13.
 *
 * Las dos cosas se rompieron en el ensayo de instalación por un tercero (`t_6ce3a756`) sin
 * que ninguna prueba se pusiera roja, así que se sujetan aquí, leyendo los ficheros que se
 * publican:
 *
 *  · G1 — un `name:` fijo en `docker-compose.yml` hace que una segunda instalación en el
 *    mismo host adopte el proyecto de la primera, recree sus contenedores y comparta su
 *    volumen. El nombre tiene que salir del directorio (o de `-p`).
 *  · G3 — la URL por omisión de §13 apuntaba a un repositorio que contesta con un login: el
 *    enlace existía y el código no se podía alcanzar.
 */
final class PackageConfigTest extends TestCase
{
    private const RAIZ = __DIR__ . '/..';
    private const REPO_PUBLICO = 'https://github.com/Ixaya/openclockin';

    public function testTheComposeProjectNameComesFromTheDirectoryAndNotFromTheFile(): void
    {
        $compose = $this->read('docker-compose.yml');

        self::assertDoesNotMatchRegularExpression(
            '/^name\s*:/m',
            $compose,
            'docker-compose.yml no debe fijar `name:`: una segunda instalación en el mismo host '
            . 'adoptaría el proyecto de la primera y recrearía sus contenedores (G1)',
        );
        self::assertMatchesRegularExpression(
            '/^services\s*:/m',
            $compose,
            'el compose del paquete sigue siendo el de los cuatro servicios',
        );
    }

    public function testTheReadmeExplainsHowToCoexistWithAnotherInstallation(): void
    {
        $readme = $this->read('README.md');

        self::assertStringContainsString(
            'docker compose -p ',
            $readme,
            'sin `name:` en el compose, el README tiene que decir con qué comando se levanta una '
            . 'segunda instalación en el mismo host (G1)',
        );
        self::assertStringContainsString(
            'openclockin-2_db-data',
            $readme,
            'el README tiene que enseñar que el volumen va con el nombre del proyecto',
        );
    }

    public function testTheSourceLinkDefaultIsThePublicRepository(): void
    {
        $sitios = [
            'docker-compose.yml' => 'NUXT_PUBLIC_SOURCE_URL',
            '.env.example' => 'OPENCLOCKIN_SOURCE_URL',
            'src/Http/Views.php' => 'OPENCLOCKIN_SOURCE_URL',
            'web/nuxt.config.ts' => 'NUXT_PUBLIC_SOURCE_URL',
        ];

        foreach ($sitios as $fichero => $variable) {
            $contenido = $this->read($fichero);

            self::assertStringContainsString(
                self::REPO_PUBLICO,
                $contenido,
                sprintf('%s no trae la URL por omisión de §13 (%s) al repositorio público', $fichero, $variable),
            );
            self::assertStringNotContainsString(
                'pm.ixaya.com',
                $contenido,
                sprintf('%s apunta a un repositorio que contesta con un login: §13 no se cumple (G3)', $fichero),
            );
        }
    }

    private function read(string $path): string
    {
        $ruta = self::RAIZ . '/' . $path;
        self::assertFileExists($ruta);

        return (string) file_get_contents($ruta);
    }
}
