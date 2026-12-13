#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Regenera los vectores DER de `fixtures/` con OpenSSL 3.
 *
 * Los vectores se producen con una implementación independiente de RFC 3161 (`openssl ts`), no
 * a mano: así el test compara nuestro codificador contra otro codificador, no contra nosotros
 * mismos. La única pieza construida con nuestras clases es el TSTInfo con extensión desconocida
 * (OpenSSL no permite añadir extensiones a un TSTInfo); ese vector se valida después pidiéndole a
 * `openssl ts -reply -text` que lo lea, y el script falla si no ve la extensión.
 *
 * Uso:  composer fixtures      (requiere el binario `openssl` en el PATH)
 *
 * Ojo: `genTime` y las claves se generan al vuelo, así que una regeneración cambia los bytes.
 * Los tests afirman sobre los ficheros ya versionados; regenerarlos obliga a actualizar los
 * valores esperados en tests/. Es a propósito: preferimos vectores fijos y auditables.
 */

use OpenClockIn\Timestamp\DerElement;
use OpenClockIn\Timestamp\DerReader;
use OpenClockIn\Timestamp\DerWriter;
use OpenClockIn\Timestamp\DigestAlgorithm;
use OpenClockIn\Timestamp\TimeStampRequest;
use OpenClockIn\Timestamp\TimeStampResponse;

require __DIR__ . '/../vendor/autoload.php';

const PAYLOAD = 'marca-de-entrada-2026-12-13T08:00:00Z';
const POLICY = '1.2.3.4.1';
const UNKNOWN_EXTENSION_OID = '1.2.3.4.99';
const UNKNOWN_EXTENSION_VALUE = "\xDE\xAD\xBE\xEF\x00";

$fixturesDir = dirname(__DIR__) . '/fixtures';
$workDir = sys_get_temp_dir() . '/openclockin-fixtures-' . getmypid();

if (!is_dir($fixturesDir) && !mkdir($fixturesDir, 0775, true) && !is_dir($fixturesDir)) {
    fwrite(STDERR, "No puedo crear $fixturesDir\n");
    exit(1);
}

if (!mkdir($workDir, 0700, true) && !is_dir($workDir)) {
    fwrite(STDERR, "No puedo crear $workDir\n");
    exit(1);
}

try {
    step('Clave y certificado de la CA de pruebas');
    run(sprintf(
        'openssl req -x509 -newkey rsa:2048 -nodes -keyout ca.key -out ca.crt -days 3650 '
        . '-subj %s',
        escapeshellarg('/C=MX/O=OpenClockIn Test/CN=OpenClockIn Test CA'),
    ), $workDir);

    step('Certificado TSA con extendedKeyUsage=timeStamping (RFC 3161 §2.3)');
    run(sprintf(
        'openssl req -newkey rsa:2048 -nodes -keyout tsa.key -out tsa.csr -subj %s',
        escapeshellarg('/C=MX/O=OpenClockIn Test/CN=TSA de pruebas'),
    ), $workDir);
    file_put_contents($workDir . '/tsa.ext', implode("\n", [
        'basicConstraints=critical,CA:FALSE',
        'keyUsage=critical,digitalSignature,nonRepudiation',
        'extendedKeyUsage=critical,timeStamping',
        'subjectKeyIdentifier=hash',
        'authorityKeyIdentifier=keyid',
        '',
    ]));
    run(
        'openssl x509 -req -in tsa.csr -CA ca.crt -CAkey ca.key -CAcreateserial -out tsa.crt '
        . '-days 3650 -sha256 -extfile tsa.ext',
        $workDir,
    );
    run('cat tsa.crt ca.crt > tsa-chain.crt', $workDir);

    file_put_contents($workDir . '/tsa.cnf', implode("\n", [
        '[ tsa ]',
        'default_tsa = tsa_config1',
        '',
        '[ tsa_config1 ]',
        'dir = .',
        'serial = ./tsaserial',
        'crypto_device = builtin',
        'signer_cert = ./tsa.crt',
        // Sólo la CA: si el fichero incluye también al firmante, OpenSSL desordena los ESS cert ids
        // y su propio `ts -verify` falla con "ess cert id wrong order".
        'certs = ./ca.crt',
        'signer_key = ./tsa.key',
        'signer_digest = sha256',
        'default_policy = ' . POLICY,
        'other_policies = 1.2.3.4.2',
        'digests = sha256, sha384, sha512',
        'accuracy = secs:1',
        'ordering = yes',
        'tsa_name = no',
        'ess_cert_id_chain = yes',
        'ess_cert_id_alg = sha256',
        '',
    ]));

    file_put_contents($workDir . '/payload.bin', PAYLOAD);
    copy($workDir . '/payload.bin', $fixturesDir . '/payload.bin');

    $sha256 = run('openssl dgst -sha256 -r payload.bin', $workDir);
    $sha256Hex = explode(' ', trim($sha256))[0];
    step("Huella SHA-256 del payload: $sha256Hex");

    step('request-sha256.der: TimeStampReq con OpenSSL (sin nonce, certReq, política)');
    run(sprintf(
        'openssl ts -query -sha256 -digest %s -tspolicy %s -cert -no_nonce -out %s',
        escapeshellarg($sha256Hex),
        escapeshellarg(POLICY),
        escapeshellarg($fixturesDir . '/request-sha256.der'),
    ), $workDir);

    step('response-granted.der: respuesta concedida firmada por la TSA de pruebas');
    file_put_contents($workDir . '/tsaserial', "01AC\n");
    run(sprintf(
        'openssl ts -reply -config tsa.cnf -queryfile %s -out %s',
        escapeshellarg($fixturesDir . '/request-sha256.der'),
        escapeshellarg($fixturesDir . '/response-granted.der'),
    ), $workDir);

    step('token-granted.der: el TimeStampToken CMS aislado, para comprobar que no lo reescribimos');
    run(sprintf(
        'openssl ts -reply -in %s -token_out -out %s',
        escapeshellarg($fixturesDir . '/response-granted.der'),
        escapeshellarg($fixturesDir . '/token-granted.der'),
    ), $workDir);

    step('Verificación independiente de la firma del vector concedido');
    $verify = run(sprintf(
        'openssl ts -verify -in %s -data payload.bin -CAfile ca.crt -untrusted tsa.crt',
        escapeshellarg($fixturesDir . '/response-granted.der'),
    ), $workDir);
    echo '   ' . trim($verify) . "\n";

    step('response-rejection-policy.der: política no ofrecida por la TSA');
    $rejectionQuery = $workDir . '/query-bad-policy.der';
    run(sprintf(
        'openssl ts -query -sha256 -digest %s -tspolicy 1.2.3.4.99 -cert -no_nonce -out %s',
        escapeshellarg($sha256Hex),
        escapeshellarg($rejectionQuery),
    ), $workDir);
    run(sprintf(
        'openssl ts -reply -config tsa.cnf -queryfile %s -out %s',
        escapeshellarg($rejectionQuery),
        escapeshellarg($fixturesDir . '/response-rejection-policy.der'),
    ), $workDir);

    step('response-rejection-badalg.der: algoritmo de digestión no soportado por la TSA');
    $sha1Hex = explode(' ', trim(run('openssl dgst -sha1 -r payload.bin', $workDir)))[0];
    $badAlgQuery = $workDir . '/query-bad-alg.der';
    run(sprintf(
        'openssl ts -query -sha1 -digest %s -cert -no_nonce -out %s',
        escapeshellarg($sha1Hex),
        escapeshellarg($badAlgQuery),
    ), $workDir);
    run(sprintf(
        'openssl ts -reply -config tsa.cnf -queryfile %s -out %s',
        escapeshellarg($badAlgQuery),
        escapeshellarg($fixturesDir . '/response-rejection-badalg.der'),
    ), $workDir);

    step('response-unknown-extension.der: TSTInfo con una extensión [1] que el parser no conoce');
    buildUnknownExtensionFixture($fixturesDir, $workDir);

    step('Nuestra propia solicitud con nonce, aceptada y respondida por OpenSSL');
    validateOurRequestWithOpenSsl($workDir);

    step('Valores esperados derivados del vector concedido');
    $granted = TimeStampResponse::fromDer(file_get_contents($fixturesDir . '/response-granted.der'));
    $tstInfo = $granted->token();

    if ($tstInfo === null) {
        throw new RuntimeException('El vector concedido no trae TSTInfo');
    }

    printf(
        "   version=%d policy=%s alg=%s serial=%s genTime=%s sha256=%s\n",
        $tstInfo->version(),
        $tstInfo->policy(),
        $tstInfo->messageImprint()->algorithmOid(),
        $tstInfo->serialNumber(),
        $tstInfo->genTime()->format('Y-m-d\TH:i:s\Z'),
        strtolower($tstInfo->messageImprint()->hashedMessageHex()),
    );

    step('Huellas de los ficheros generados');
    foreach (glob($fixturesDir . '/*.der') as $file) {
        $hex = hash_file('sha256', $file);
        printf("   %-36s %6d B  %s\n", basename($file), filesize($file), $hex);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'FALLO: ' . $exception->getMessage() . "\n");
    exit(1);
} finally {
    run(sprintf('rm -rf %s', escapeshellarg($workDir)), null);
}

/**
 * Toma el TSTInfo real, le añade una extensión desconocida no crítica, lo vuelve a firmar como CMS
 * y lo envuelve en un TimeStampResp concedido. Falla si OpenSSL no puede leer el resultado.
 */
function buildUnknownExtensionFixture(string $fixturesDir, string $workDir): void
{
    $granted = TimeStampResponse::fromDer(file_get_contents($fixturesDir . '/response-granted.der'));
    $tstInfo = $granted->token();

    if ($tstInfo === null) {
        throw new RuntimeException('El vector concedido no trae TSTInfo');
    }

    $content = (new DerReader($tstInfo->raw()))->readExpected(DerElement::TAG_SEQUENCE)->value();
    $extension = DerWriter::sequence(
        DerWriter::oid(UNKNOWN_EXTENSION_OID) . DerWriter::octetString(UNKNOWN_EXTENSION_VALUE),
    );
    $tstInfoWithExtension = DerWriter::sequence($content . DerWriter::tlv(0xA1, $extension));
    file_put_contents($workDir . '/tstinfo-with-extension.der', $tstInfoWithExtension);

    run(sprintf(
        'openssl cms -sign -binary -nodetach -md sha256 -in %s '
        . '-signer tsa.crt -inkey tsa.key -certfile ca.crt '
        . '-econtent_type 1.2.840.113549.1.9.16.1.4 -outform DER -out token-with-extension.der',
        escapeshellarg($workDir . '/tstinfo-with-extension.der'),
    ), $workDir);

    $token = file_get_contents($workDir . '/token-with-extension.der');

    if ($token === false) {
        throw new RuntimeException('OpenSSL no produjo el token con extensión');
    }

    $response = DerWriter::sequence(
        DerWriter::sequence(DerWriter::integer(0)) . $token,
    );
    file_put_contents($fixturesDir . '/response-unknown-extension.der', $response);

    $text = run(sprintf(
        'openssl ts -reply -in %s -text',
        escapeshellarg($fixturesDir . '/response-unknown-extension.der'),
    ), $workDir);

    if (!str_contains($text, UNKNOWN_EXTENSION_OID)) {
        throw new RuntimeException('OpenSSL no ve la extensión desconocida: el TSTInfo quedó mal');
    }

    echo "   OpenSSL lee la extensión " . UNKNOWN_EXTENSION_OID . " dentro del vector\n";
}

function step(string $message): void
{
    echo "== $message\n";
}

/**
 * Toma un TimeStampReq construido por nuestro codigo (con nonce, que `openssl ts -query` no sabe
 * emitir) y comprueba que OpenSSL lo entiende: si la solicitud estuviera mal formada, `ts -reply`
 * la rechazaria sin token. Es la contraparte del vector byte a byte: alli comparamos bytes, aqui
 * preguntamos a la otra implementacion si nuestra estructura le sirve.
 */
function validateOurRequestWithOpenSsl(string $workDir): void
{
    $request = TimeStampRequest::forContent(PAYLOAD, POLICY, DigestAlgorithm::Sha256, '12648430', true);
    $path = $workDir . '/nuestra-solicitud.der';
    file_put_contents($path, $request->toDer());

    run(sprintf(
        'openssl ts -reply -config tsa.cnf -queryfile %s -out %s',
        escapeshellarg($path),
        escapeshellarg($workDir . '/respuesta-a-nuestra-solicitud.der'),
    ), $workDir);

    $text = run(sprintf(
        'openssl ts -reply -in %s -text',
        escapeshellarg($workDir . '/respuesta-a-nuestra-solicitud.der'),
    ), $workDir);

    if (!str_contains($text, 'Status: Granted.')) {
        throw new RuntimeException("OpenSSL no concedio nuestra solicitud:\n" . $text);
    }

    if (!str_contains($text, 'Nonce: 0xC0FFEE')) {
        throw new RuntimeException("OpenSSL no devolvio el nonce que enviamos:\n" . $text);
    }

    // Y el TSTInfo de esa respuesta tambien debe parsearlo nuestro codigo.
    $response = TimeStampResponse::fromDer(
        file_get_contents($workDir . '/respuesta-a-nuestra-solicitud.der'),
    );

    if (!$response->isGranted() || $response->token()?->messageImprint()->hashedMessage() !== DigestAlgorithm::Sha256->hash(PAYLOAD)) {
        throw new RuntimeException('El TSTInfo devuelto a nuestra solicitud no coincide con la huella enviada');
    }

    echo "   OpenSSL concedio la solicitud y devolvio el nonce 0xC0FFEE\n";
}

/**
 * Ejecuta un comando y devuelve su salida combinada; lanza si el código de salida no es cero.
 */
function run(string $command, ?string $workingDirectory): string
{
    $descriptors = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $workingDirectory);

    if (!is_resource($process)) {
        throw new RuntimeException(sprintf('No pude ejecutar: %s', $command));
    }

    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $output = trim($stdout . $stderr);

    if ($status !== 0) {
        throw new RuntimeException(sprintf(
            "El comando falló (%d): %s\n%s",
            $status,
            $command,
            $output,
        ));
    }

    return $output;
}
