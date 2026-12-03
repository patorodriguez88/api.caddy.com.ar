<?php
require_once __DIR__ . '/../conexion/conexion.php';

class Token
{
    // Sin expiración por tiempo: el token vale mientras Estado = 'Activo'.
    // El TTL de 24h (introducido el 2026-07-24) rompía a todo cliente que guarda
    // un token y lo reusa más de un día — que son casi todos (61 de 66 tokens
    // activos quedaban fuera de ventana). rates_v2 nunca tuvo TTL, por eso esos
    // clientes seguían andando. Para revocar un token: usuarios_token.Estado.
    private const TTL_SECONDS = 0;

    /**
     * Obtiene el token desde:
     *  - Authorization: Bearer xxx
     *  - X-Api-Token: xxx   (o "Bearer xxx")
     *  - ?token=xxx
     *  - $_POST['token']
     */
    public static function obtenerToken(): ?string
    {
        $headers = [];

        if (function_exists('getallheaders')) {
            $headers = getallheaders();
        }

        // Normalizamos las claves a minúsculas
        $norm = [];
        foreach ($headers as $k => $v) {
            $norm[strtolower($k)] = $v;
        }

        // Detrás del proxy del hosting el header Authorization no aparece en
        // getallheaders(): el .htaccess lo reenvía como variable de entorno.
        if (!isset($norm['authorization'])) {
            $auth = $_SERVER['HTTP_AUTHORIZATION']
                ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
                ?? '';
            if ($auth !== '') {
                $norm['authorization'] = $auth;
            }
        }

        // 1) Authorization: Bearer xxx
        if (isset($norm['authorization'])) {
            $authHeader = trim($norm['authorization']);

            if (stripos($authHeader, 'Bearer ') === 0) {
                $token = trim(substr($authHeader, 7));
                if ($token !== '') {
                    return $token;
                }
            }
        }

        // 2) X-Api-Token: xxx  (lo que vemos en el log)
        if (isset($norm['x-api-token'])) {
            $value = trim($norm['x-api-token']);

            // Si viene como "Bearer xxx", le saco el prefijo
            if (stripos($value, 'Bearer ') === 0) {
                $value = trim(substr($value, 7));
            }

            if ($value !== '') {
                return $value;
            }
        }

        // 3) ?token=xxx en query
        if (!empty($_GET['token'])) {
            return trim($_GET['token']);
        }

        // 4) token en body (por si en algún endpoint lo mandás por POST)
        if (!empty($_POST['token'])) {
            return trim($_POST['token']);
        }

        return null;
    }

    /**
     * Condición SQL para encontrar un token en usuarios_token. Hay dos tipos:
     *  - los que emite /auth (usuario + contraseña): se guardan tal cual en Token;
     *  - las claves de integración que se generan desde la ficha del cliente en sistema.caddy
     *    (prefijo "cdy_"): de esas solo se guarda el SHA-256 en TokenHash, así una copia de la
     *    base no sirve para usarlas.
     */
    public static function condicion(string $token, conexion $db, string $alias = ''): string
    {
        $col = $alias !== '' ? $alias . '.' : '';
        $hash = hash('sha256', $token);

        return "({$col}Token = '" . $db->escapar($token) . "' OR {$col}TokenHash = '" . $hash . "')";
    }

    /**
     * Valida el token contra la BD.
     */
    public static function validar(string $token, conexion $db): ?array
    {
        $ttlClause = self::TTL_SECONDS > 0
            ? "AND ut.Fecha > (NOW() - INTERVAL " . (int) self::TTL_SECONDS . " SECOND)"
            : "";

        $query = "
            SELECT
                ut.TokenId,
                ut.UsuarioId,
                ut.Estado,
                u.NdeCliente
            FROM usuarios_token AS ut
            JOIN usuarios AS u ON ut.UsuarioId = u.id
            WHERE " . self::condicion($token, $db, 'ut') . "
              AND ut.Estado = 'Activo'
              $ttlClause
            LIMIT 1
        ";

        $resp = $db->obtenerDatos($query);

        if ($resp && isset($resp[0]['NdeCliente'])) {
            conexion::$clienteLog = (int) $resp[0]['NdeCliente'];
        }

        if ($resp && isset($resp[0])) {
            self::marcarUso((int) $resp[0]['TokenId'], $db);
        }

        return ($resp && isset($resp[0])) ? $resp[0] : null;
    }

    // Último uso, para que en la ficha del cliente se vea si la integración anda. Como mucho una
    // escritura cada 10 minutos por token. Nunca corta el pedido si falla.
    private static function marcarUso(int $tokenId, conexion $db): void
    {
        try {
            // Hora de Córdoba desde PHP: el NOW() de MySQL en el hosting tiene otra zona.
            $ahora = date('Y-m-d H:i:s');
            $hace10 = date('Y-m-d H:i:s', time() - 600);
            $db->nonQuery("UPDATE usuarios_token SET UltimoUso = '$ahora'
                           WHERE TokenId = $tokenId AND (UltimoUso IS NULL OR UltimoUso < '$hace10')");
        } catch (Throwable $e) {
            // sin columna UltimoUso o base ocupada: no importa
        }
    }
}
