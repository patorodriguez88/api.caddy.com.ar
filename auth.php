<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/conexion/conexion.php';
require_once 'clases/auth.class.php';
require_once 'clases/respuestas.class.php';

$_auth = new auth;
$_respuestas = new respuestas;

header('Cache-Control: no-store'); // respuesta dinámica: que ningún proxy la cachee

if ($_SERVER['REQUEST_METHOD'] == "POST") {

    //recibir datos
    $postBody = file_get_contents("php://input");

    //enviamos los datos al manejador
    $datosArray = $_auth->login($postBody);

    //delvolvemos una respuesta
    header('Content-Type: application/json');
    if (isset($datosArray["result"]["error_id"])) {
        $responseCode = $datosArray["result"]["error_id"];
        http_response_code($responseCode);
    } else {
        http_response_code(200);
    }
    echo json_encode($datosArray);
} elseif ($_SERVER['REQUEST_METHOD'] == "GET") {
    // ¿De quién es este token? Lo usa WePoint al pegar una clave de integración, para confirmar
    // a qué cliente de Caddy queda conectado antes de guardarla.
    require_once 'clases/token.class.php';
    header('Content-Type: application/json');
    $token = Token::obtenerToken();
    $datos = $token ? Token::validar($token, $_auth) : null;
    if (!$datos) {
        http_response_code(401);
        echo json_encode($_respuestas->error_401('El token enviado es inválido o fue revocado'));
        exit;
    }
    $idCliente = (int) $datos['NdeCliente'];
    $cliente = $_auth->obtenerDatos("SELECT nombrecliente FROM Clientes WHERE id = $idCliente LIMIT 1");
    $clave = $_auth->obtenerDatos("SELECT Nombre FROM usuarios_token WHERE TokenId = " . (int) $datos['TokenId']);
    $result = $_respuestas->response;
    $result['result'] = [
        'cliente' => $idCliente,
        'nombre' => $cliente[0]['nombrecliente'] ?? null,
        'clave' => $clave[0]['Nombre'] ?? null,
    ];
    echo json_encode($result);
} else {

    header('Content-Type: application/json');
    $datosArray = $_respuestas->error_405();
    echo json_encode($datosArray);
}
