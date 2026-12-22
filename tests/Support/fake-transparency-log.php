<?php

declare(strict_types=1);

/*
 * Un registro de transparencia de pruebas, por HTTP, para las pruebas del producto y el ensayo.
 *
 * Habla el contrato que implementa `OpenClockIn\Anchor\TransparencyLogProvider`:
 *
 *   POST /add     {"leaf": "<hex de 32 bytes>"}
 *   → {"index": n, "size": m, "leaf_hash": "...", "root": "...", "path": [...], "signed_at": "..."}
 *
 *   GET /health   → {"ok": true, "size": m}
 *
 * El árbol es el de RFC 6962 (hojas SHA-256(0x00‖dato), nodos SHA-256(0x01‖izq‖der)), y la prueba
 * de inclusión sale del mismo `MerkleProof` que usa el producto: aquí no se inventa nada que el
 * verificador no pueda recalcular.
 *
 * Se lanza con `php -S 127.0.0.1:<puerto> tests/Support/fake-transparency-log.php` y guarda su
 * estado en el directorio de `FAKE_LOG_DIR`.
 */

require __DIR__ . '/../../vendor/autoload.php';

use OpenClockIn\Anchor\MerkleProof;

$directory = getenv('FAKE_LOG_DIR') ?: sys_get_temp_dir();
$stateFile = $directory . '/log.json';

/** @return list<string> hojas en hex */
$leaves = static function () use ($stateFile): array {
    if (! is_file($stateFile)) {
        return [];
    }

    $decoded = json_decode((string) file_get_contents($stateFile), true);

    return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
};

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/health') {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'size' => count($leaves())]);

    return;
}

if ($path === '/add' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $leaf = is_array($body) ? strtolower((string) ($body['leaf'] ?? '')) : '';

    if (preg_match('/^[0-9a-f]{64}$/', $leaf) !== 1) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'la hoja tiene que ser un SHA-256 en hex']);

        return;
    }

    $all = $leaves();
    $index = array_search($leaf, $all, true);

    if ($index === false) {
        $all[] = $leaf;
        file_put_contents($stateFile, json_encode($all), LOCK_EX);
        $index = count($all) - 1;
    }

    $leafHashes = array_map(static fn (string $hex): string => MerkleProof::leafHash((string) hex2bin($hex)), $all);

    header('Content-Type: application/json');
    echo json_encode([
        'index' => $index,
        'leaf_hash' => bin2hex(MerkleProof::leafHash((string) hex2bin($leaf))),
        'path' => MerkleProof::pathFor($leafHashes, (int) $index),
        'root' => bin2hex(MerkleProof::root($leafHashes)),
        'signed_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'size' => count($all),
    ]);

    return;
}

http_response_code(404);
header('Content-Type: application/json');
echo json_encode(['error' => 'no encontrado']);
