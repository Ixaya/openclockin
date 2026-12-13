<?php

declare(strict_types=1);

/**
 * Calcula el documento canónico y la huella de la marca de fixture que sella la TSA
 * local de pruebas. Lo usa scripts/make-fixtures.sh.
 *
 * La marca es fija a propósito: así el token de fixture compromete exactamente el
 * hash de una marca reproducible, y la cadena marca → hash → sello se puede probar
 * entera sin contratar un PSC.
 */

use OpenClockIn\PunchCanonicalizer;
use OpenClockIn\PunchRecord;

require __DIR__ . '/../vendor/autoload.php';

$record = new PunchRecord(
    uid: '3f1c9f3a-6c2b-4c2e-9e0d-2b7a5c1d8e4f',
    workerCode: 'EMP-001',
    siteCode: 'MTY-01',
    shiftDate: '2026-12-13',
    kind: 'in',
    occurredAt: new DateTimeImmutable('2026-12-13T14:03:07.123456Z'),
    origin: 'web',
);

$canonical = (new PunchCanonicalizer())->punch($record);
$hash = hash('sha256', $canonical);

fwrite(STDOUT, $canonical . "\n");
fwrite(STDOUT, $hash . "\n");
file_put_contents(__DIR__ . '/../fixtures/local-tsa/punch-digest.hex', $hash);
