<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;

/**
 * AGPL §13 en el paquete: el servicio en red ofrece el código que corre.
 *
 * Se comprueban las tres cosas que puede romper el empaquetado sin que nadie lo note:
 *
 * 1. `LICENSE` está en la raíz y es la AGPL-3.0 (no un fichero vacío ni otra licencia).
 * 2. Todas las pantallas que sirve PHP llevan un enlace visible al código fuente.
 * 3. Ese enlace se puede reapuntar sin tocar el código (`OPENCLOCKIN_SOURCE_URL`): quien
 *    instala y modifica el programa tiene que poder ofrecer SU copia, no la de origen.
 */
final class AgplSourceLinkTest extends LedgerTestCase
{
    private string $tituloDeLicencia = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->database->seedAdmin('admin@ixaya.test', 'clave-de-prueba');

        $previa = getenv('OPENCLOCKIN_SOURCE_URL');
        $this->tituloDeLicencia = $previa === false ? '' : $previa;
        putenv('OPENCLOCKIN_SOURCE_URL');
    }

    protected function tearDown(): void
    {
        if ($this->tituloDeLicencia === '') {
            putenv('OPENCLOCKIN_SOURCE_URL');
        } else {
            putenv('OPENCLOCKIN_SOURCE_URL=' . $this->tituloDeLicencia);
        }

        parent::tearDown();
    }

    public function testTheLicenceIsAgpl3AtTheRepositoryRoot(): void
    {
        $ruta = dirname(__DIR__) . '/LICENSE';

        self::assertFileExists($ruta, 'la raíz del repo tiene que llevar LICENSE');

        $texto = (string) file_get_contents($ruta);

        self::assertStringContainsString('GNU AFFERO GENERAL PUBLIC LICENSE', $texto);
        self::assertStringContainsString('Version 3, 19 November 2007', $texto);
        self::assertStringContainsString('13. Remote Network Interaction', $texto);
    }

    public function testEveryPhpScreenOffersTheSourceOfTheRunningVersion(): void
    {
        // El pie vive en `Views::layout()`, que envuelve **todas** las pantallas que sirve
        // PHP; se comprueba en la que se sirve sin sesión (`/entrar`), que es la que ve
        // cualquiera que llegue al servicio por red — justo el supuesto de §13.
        $response = $this->app()->handle(new Request('GET', '/entrar'));

        self::assertSame(200, $response->status);
        self::assertStringContainsString(
            'https://pm.ixaya.com/plugins/git/ixaya/openclockin',
            $response->body,
            '/entrar no lleva enlace al código fuente',
        );
        self::assertStringContainsString('Código fuente de esta versión', $response->body);
        self::assertStringContainsString('rel="noopener noreferrer"', $response->body);
        self::assertStringContainsString('<footer class="pie">', $response->body);
    }

    public function testTheSourceUrlCanBeRepointedWithoutTouchingCode(): void
    {
        putenv('OPENCLOCKIN_SOURCE_URL=https://git.example.mx/nuestra-copia-de-openclockin');

        $response = $this->app()->handle(new Request('GET', '/entrar'));

        self::assertStringContainsString(
            'https://git.example.mx/nuestra-copia-de-openclockin',
            $response->body,
            'quien instala tiene que poder ofrecer su propia copia',
        );
        self::assertStringNotContainsString('pm.ixaya.com/plugins/git/ixaya/openclockin', $response->body);
    }

    private function app(): App
    {
        return new App($this->database->pdo());
    }
}
