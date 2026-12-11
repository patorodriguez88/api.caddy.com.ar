<?php
require_once __DIR__ . "/../conexion/conexion.php";
require_once __DIR__ . "/respuestas.class.php";
require_once __DIR__ . "/token.class.php";

date_default_timezone_set('America/Argentina/Cordoba');

/**
 * Anulación de un envío por su código de seguimiento, pedida por el cliente que lo creó (por ejemplo, Wepoint
 * cuando el cliente cancela la orden antes de que Caddy la retire del depósito).
 *
 * - Si sigue en PreVenta (Caddy todavía no lo aceptó): la PreVenta queda eliminada.
 * - Si ya es un servicio (TransClientes): se elimina como desde el sistema (Servicios → Eliminar): la guía, su
 *   renglón en la hoja de ruta, los renglones de venta y el cargo en la cuenta corriente. No se anula si ya fue
 *   entregado o devuelto, ni si está facturado (primero va la nota de crédito).
 * - Si ya estaba anulado, responde OK (se puede reintentar sin efectos).
 */
class anulacion extends conexion
{
    public function post($json)
    {
        $_respuestas = new respuestas;
        $datos = json_decode((string) $json, true);
        if (!is_array($datos)) {
            return $_respuestas->error_400('JSON inválido');
        }

        $token = Token::obtenerToken();
        if (!$token && !empty($datos['token'])) {
            $token = trim((string) $datos['token']);
        }
        if (!$token) {
            return $_respuestas->error_401('Debe enviar token');
        }
        $tokenData = Token::validar($token, $this);
        if (!$tokenData) {
            return $_respuestas->error_401('El token enviado es inválido o ha caducado');
        }
        $idCliente = (int) ($tokenData['NdeCliente'] ?? 0);
        if ($idCliente <= 0) {
            return $_respuestas->error_401('El usuario no tiene un cliente asignado');
        }

        $codigo = trim((string) ($datos['codigo'] ?? ''));
        if ($codigo === '') {
            return $_respuestas->error_400('Falta el código de seguimiento (codigo)');
        }
        $motivo = mb_substr(trim((string) ($datos['motivo'] ?? '')), 0, 150);
        $cs = $this->escapar($codigo);

        // 1) Servicio ya cargado
        $guias = $this->obtenerDatos("SELECT id, IngBrutosOrigen, Entregado, Devuelto, IFNULL(Facturado,0) AS Facturado
                                       FROM TransClientes WHERE CodigoSeguimiento = '$cs' AND Eliminado = 0");
        if ($guias) {
            foreach ($guias as $g) {
                if (!$this->esDelCliente((int) $g['IngBrutosOrigen'], $idCliente)) {
                    return $_respuestas->error_204();
                }
                // Retirado = 1 no sirve acá: en el alta se graba así ("En Origen") aunque el paquete siga en el depósito
                // del cliente. Que todavía no salió lo garantiza quien anula (Wepoint no cancela lo entregado al transportista).
                if ((int) $g['Entregado'] === 1 || (int) $g['Devuelto'] === 1) {
                    return $this->error(409, "El envío $codigo ya fue entregado o devuelto: no se puede anular. Comunicate con Caddy.");
                }
                if ((int) $g['Facturado'] === 1 || $this->tieneCargoFacturado((int) $g['id'])) {
                    return $this->error(409, "El envío $codigo ya está facturado: no se puede anular. Comunicate con Caddy.");
                }
            }

            $usuario = $this->escapar('Anulado por API' . ($motivo !== '' ? ": $motivo" : ''));
            foreach ($guias as $g) {
                $id = (int) $g['id'];
                $this->nonQuery("UPDATE TransClientes SET Eliminado = '1', Usuario = '$usuario' WHERE id = '$id' LIMIT 1");
                $this->nonQuery("UPDATE Ctasctes SET Eliminado = 1 WHERE idTransClientes = '$id' AND IFNULL(Eliminado,0) = 0");
            }
            $this->nonQuery("UPDATE HojaDeRuta SET Eliminado = '1', Usuario = '$usuario' WHERE Seguimiento = '$cs' AND Eliminado = 0");
            $this->nonQuery("UPDATE Ventas SET Eliminado = '1' WHERE NumPedido = '$cs' AND Eliminado = 0");
            $this->nonQuery("UPDATE PreVenta SET Eliminado = '1' WHERE CodigoSeguimiento = '$cs' AND Eliminado = '0'");

            return $this->ok($codigo, 'servicio');
        }

        // 2) Todavía en PreVenta (Caddy no lo aceptó)
        $pre = $this->obtenerDatos("SELECT id, NCliente FROM PreVenta WHERE CodigoSeguimiento = '$cs' AND Eliminado = '0' AND Cargado = 0");
        if ($pre) {
            foreach ($pre as $p) {
                if (!$this->esDelCliente((int) $p['NCliente'], $idCliente)) {
                    return $_respuestas->error_204();
                }
            }
            $this->nonQuery("UPDATE PreVenta SET Eliminado = '1' WHERE CodigoSeguimiento = '$cs' AND Eliminado = '0' AND Cargado = 0");

            return $this->ok($codigo, 'preventa');
        }

        // 3) Ya anulado antes (de este cliente): se responde OK para que se pueda reintentar
        $anulado = $this->obtenerDatos("SELECT IngBrutosOrigen AS dueno FROM TransClientes WHERE CodigoSeguimiento = '$cs' AND Eliminado = 1
                                        UNION ALL SELECT NCliente FROM PreVenta WHERE CodigoSeguimiento = '$cs' AND Eliminado = '1' LIMIT 1");
        if ($anulado && $this->esDelCliente((int) $anulado[0]['dueno'], $idCliente)) {
            return $this->ok($codigo, 'ya_anulado');
        }

        // No se dice si el código existe para otro cliente
        return $_respuestas->error_204();
    }

    /** Mismo criterio que la consulta de seguimiento: el dueño, el cliente relacionado o uno que administra envíos. */
    private function esDelCliente(int $idDueno, int $idCliente): bool
    {
        if ($idDueno === $idCliente) {
            return true;
        }
        $cli = $this->obtenerDatos("SELECT Relacion, AdminEnvios FROM Clientes WHERE id = '$idDueno' LIMIT 1");

        return $cli && ((int) $cli[0]['Relacion'] === $idCliente || (int) $cli[0]['AdminEnvios'] === 1);
    }

    private function tieneCargoFacturado(int $idTrans): bool
    {
        $r = $this->obtenerDatos("SELECT COUNT(*) AS n FROM Ctasctes WHERE idTransClientes = '$idTrans' AND IFNULL(Eliminado,0) = 0 AND Facturado = 1");

        return $r && (int) $r[0]['n'] > 0;
    }

    private function ok(string $codigo, string $etapa): array
    {
        return ['status' => 'ok', 'result' => ['codigo' => $codigo, 'anulado' => true, 'etapa' => $etapa]];
    }

    private function error(int $codigo, string $mensaje): array
    {
        return ['status' => 'error', 'result' => ['error_id' => (string) $codigo, 'error_msg' => $mensaje]];
    }
}
