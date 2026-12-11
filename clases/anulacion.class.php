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
 * - Si ya es un servicio (TransClientes) y no salió: se elimina como desde el sistema (Servicios → Eliminar): la
 *   guía, su renglón en la hoja de ruta, los renglones de venta y el cargo en la cuenta corriente. No si está
 *   facturado (primero va la nota de crédito).
 * - Si ya salió (lo tiene un repartidor o ya tuvo una visita): se cancela igual pero no se borra. Queda "Cancelado
 *   por el cliente", vuelve al depósito, el repartidor recibe el aviso en la app y el viaje se cobra.
 * - Entregado o devuelto: no se anula.
 * - Si ya estaba anulado, responde OK (se puede reintentar sin efectos).
 */
class anulacion extends conexion
{
    public const ESTADO_SLUG = 'cancelled_by_sender';
    public const ESTADO_TEXTO = 'Cancelado por el cliente';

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
        $guias = $this->obtenerDatos("SELECT id, IngBrutosOrigen, Entregado, Devuelto, IFNULL(Facturado,0) AS Facturado, Estado,
                                              Retirado, Recorrido, NumerodeOrden, idClienteDestino
                                       FROM TransClientes WHERE CodigoSeguimiento = '$cs' AND Eliminado = 0");
        if ($guias) {
            foreach ($guias as $g) {
                if (!$this->esDelCliente((int) $g['IngBrutosOrigen'], $idCliente)) {
                    return $_respuestas->error_204();
                }
            }
            if ($guias[0]['Estado'] === self::ESTADO_TEXTO) {
                return $this->ok($codigo, 'ya_anulado');
            }
            foreach ($guias as $g) {
                // Retirado = 1 no sirve para saber si salió: en el alta se graba así ("En Origen") aunque el paquete
                // siga en el depósito del cliente. Lo que salió se ve en la hoja de ruta y en el seguimiento (abajo).
                if ((int) $g['Entregado'] === 1 || (int) $g['Devuelto'] === 1) {
                    return $this->error(409, "El envío $codigo ya fue entregado o devuelto: no se puede anular. Comunicate con Caddy.");
                }
            }

            // 1.a) Ya salió (lo tiene un repartidor en un recorrido en curso, o ya tuvo una visita): no se borra. Queda
            // "Cancelado por el cliente", vuelve al depósito y se cobra el viaje (los renglones de venta quedan).
            if ($this->enCalle($cs) || $this->tuvoVisita($cs)) {
                $this->devolverAlDeposito($guias[0], $cs, $motivo);

                return $this->ok($codigo, 'en_calle');
            }

            // 1.b) No salió: se elimina como desde Servicios → Eliminar, sin cargo
            foreach ($guias as $g) {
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
        // Dos consultas y no un UNION: TransClientes y PreVenta tienen collations distintas ("Illegal mix of collations")
        $anulado = $this->obtenerDatos("SELECT IngBrutosOrigen AS dueno FROM TransClientes WHERE CodigoSeguimiento = '$cs' AND Eliminado = 1 LIMIT 1")
            ?: $this->obtenerDatos("SELECT NCliente AS dueno FROM PreVenta WHERE CodigoSeguimiento = '$cs' AND Eliminado = '1' LIMIT 1");
        if ($anulado && $this->esDelCliente((int) $anulado[0]['dueno'], $idCliente)) {
            return $this->ok($codigo, 'ya_anulado');
        }

        // No se dice si el código existe para otro cliente
        return $_respuestas->error_204();
    }

    /** Lo tiene un repartidor: parada abierta en una orden de logística cargada (recorrido en curso). */
    private function enCalle(string $cs): bool
    {
        $r = $this->obtenerDatos("SELECT 1 FROM HojaDeRuta h
                                  JOIN Logistica l ON l.NumerodeOrden = h.NumerodeOrden AND l.Estado = 'Cargada' AND l.Eliminado = 0
                                  WHERE h.Seguimiento = '$cs' AND h.Eliminado = 0 AND h.Estado = 'Abierto' LIMIT 1");

        return !empty($r);
    }

    /** Ya salió alguna vez (una visita o un "no se pudo entregar"): el viaje se hizo. */
    private function tuvoVisita(string $cs): bool
    {
        $r = $this->obtenerDatos("SELECT 1 FROM Seguimiento
                                  WHERE CodigoSeguimiento = '$cs' AND IFNULL(Eliminado,0) = 0
                                    AND (IFNULL(Visitas,0) > 0 OR status = '1st_visit_fail') LIMIT 1");

        return !empty($r);
    }

    /**
     * Cancelado con el paquete en la calle: se cierra la parada del repartidor (la app le avisa que lo devuelva),
     * la guía pasa al depósito (Recorrido 80) en estado "Cancelado por el cliente" y queda en el seguimiento con la
     * hora. El estado tiene webhook: cron_webhook_estados se lo avisa al cliente que lo pidió.
     */
    private function devolverAlDeposito(array $g, string $cs, string $motivo): void
    {
        $fecha = date('Y-m-d');
        $hora = date('H:i:s');
        $id = (int) $g['id'];
        $est = $this->obtenerDatos("SELECT id FROM Estados WHERE Slug = '" . self::ESTADO_SLUG . "' LIMIT 1");
        $idEstado = $est ? (int) $est[0]['id'] : 0; // sin la fila (migración) queda igual, sin webhook
        $estado = self::ESTADO_TEXTO;
        $obs = $this->escapar('Cancelado por el cliente: vuelve al depósito' . ($motivo !== '' ? ". Motivo: $motivo" : '') . '.');
        $orden = $this->escapar((string) $g['NumerodeOrden']);
        $retirado = (int) $g['Retirado'];
        $idDestino = (int) $g['idClienteDestino'];
        $info = $this->escapar("API cancelación $fecha $hora");

        $this->nonQuery("INSERT INTO Seguimiento (Fecha, Hora, Usuario, Sucursal, CodigoSeguimiento, Observaciones, Entregado, Estado,
                             Retirado, idTransClientes, Recorrido, Estado_id, NumerodeOrden, state_id, status, idCliente)
                         VALUES ('$fecha', '$hora', 'API', '', '$cs', '$obs', 0, '$estado',
                             '$retirado', '$id', '80', '$idEstado', '$orden', '$idEstado', '" . self::ESTADO_SLUG . "', '$idDestino')");
        $this->nonQuery("UPDATE HojaDeRuta SET Estado = 'Cerrado' WHERE Seguimiento = '$cs' AND Eliminado = 0 AND Estado = 'Abierto'");
        $this->nonQuery("UPDATE Roadmap SET Estado = 'Cerrado' WHERE Seguimiento = '$cs' AND Eliminado = 0 AND Estado = 'Abierto'");
        $this->nonQuery("UPDATE TransClientes SET Estado = '$estado', Recorrido = '80', infoABM = '$info' WHERE id = '$id' LIMIT 1");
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
