<?php
// POST /anular  { "codigo": "<código de seguimiento>", "motivo": "..." }  con token (Bearer / X-Api-Token / "token")
// Anula un envío del cliente mientras Caddy no lo retiró. Ver clases/anulacion.class.php.
require_once __DIR__ . '/clases/respuestas.class.php';
require_once __DIR__ . '/clases/anulacion.class.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode((new respuestas)->error_405());
    exit;
}

$datosArray = (new anulacion())->post(file_get_contents('php://input'));

$code = isset($datosArray['result']['error_id']) ? (int) $datosArray['result']['error_id'] : 200;
http_response_code($code ?: 200);
echo json_encode($datosArray, JSON_UNESCAPED_UNICODE);
