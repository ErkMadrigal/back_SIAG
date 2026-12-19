<?php

namespace App\Controllers\Api\V1;

use CodeIgniter\RESTful\ResourceController;

/**
 * Panel (solo admin): qué está entrando y saliendo por los webhooks.
 *
 *   GET webhooks-panel/empleados?desde=&hasta=&resultado=creado|actualizado|error&q=
 *        avisos recibidos de Grupo SS (bitácora webhook_empleados_log) con el empleado resultante
 *   GET webhooks-panel/checadas?desde=&hasta=&estado=&q=
 *        checadas que SIAG manda a Grupo SS (cola checadas_gss_cola)
 */
class WebhookEmpleadosAdminController extends ResourceController
{
    protected $format = 'json';

    /** Rango de fechas (AAAA-MM-DD) → [inicio, fin exclusivo]; por omisión, hoy. */
    private function rango(): array
    {
        $hoy = (new \DateTime('now', new \DateTimeZone('America/Mexico_City')))->format('Y-m-d');
        $d = (string)($this->request->getGet('desde') ?? $hoy);
        $h = (string)($this->request->getGet('hasta') ?? $d);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $d = $hoy;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $h)) $h = $d;
        if ($h < $d) [$d, $h] = [$h, $d];
        return [$d . ' 00:00:00', (new \DateTime($h))->modify('+1 day')->format('Y-m-d') . ' 00:00:00', $d, $h];
    }

    public function empleados()
    {
        [$ini, $fin] = $this->rango();
        $res = trim((string)($this->request->getGet('resultado') ?? ''));
        $q   = trim((string)($this->request->getGet('q') ?? ''));
        $db  = \Config\Database::connect();

        $where = ['l.created_at >= ?', 'l.created_at < ?']; $par = [$ini, $fin];
        if (in_array($res, ['creado', 'actualizado', 'error'], true)) { $where[] = 'l.resultado = ?'; $par[] = $res; }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(l.curp LIKE ? OR l.id_externo LIKE ? OR l.id_empleado = ? OR l.mensaje LIKE ? OR CONCAT_WS(\' \', e.nombre, e.paterno, e.materno) LIKE ?)';
            array_push($par, $like, $like, ctype_digit(ltrim($q, '0')) && $q !== '' ? (int)ltrim($q, '0') : -1, $like, $like);
        }

        try {
            $rows = $db->query("
                SELECT l.id, l.created_at, l.ip, l.evento, l.id_externo, l.curp, l.resultado, l.id_empleado, l.mensaje,
                       LEFT(l.payload, 1500) AS payload,
                       CONCAT_WS(' ', e.nombre, e.paterno, e.materno) AS empleado,
                       e.fotos, e.rostro_enrolado, " . \App\Libraries\RostroOrigenLibrary::sel($db, 'e') . " AS rostro_origen, e.migrado_at, mt.valor AS turno
                FROM webhook_empleados_log l
                LEFT JOIN empleados e ON e.id = l.id_empleado
                LEFT JOIN multicatalogo mt ON mt.id = e.id_turno
                WHERE " . implode(' AND ', $where) . "
                ORDER BY l.id DESC LIMIT 1000", $par)->getResultArray();

            $r = $db->query("SELECT resultado, COUNT(*) c FROM webhook_empleados_log WHERE created_at >= ? AND created_at < ? GROUP BY resultado", [$ini, $fin])->getResultArray();
            $resumen = array_merge(['creado' => 0, 'actualizado' => 0, 'error' => 0], array_column($r, 'c', 'resultado'));
            $ult = $db->query('SELECT MAX(created_at) u FROM webhook_empleados_log')->getRow();
        } catch (\Throwable $e) {
            log_message('error', 'Panel webhooks empleados: ' . $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => '¿Falta correr migracion_webhook_empleados.sql? (tabla webhook_empleados_log)'], 500);
        }

        foreach ($rows as &$x) {
            $x['numero'] = $x['id_empleado'] ? str_pad((string)$x['id_empleado'], 6, '0', STR_PAD_LEFT) : null;
            $x['rostro_enrolado'] = (int)($x['rostro_enrolado'] ?? 0) === 1;
            $p = json_decode((string)$x['payload'], true);
            $x['turno_enviado'] = is_array($p) ? ($p['turno'] ?? $p['id_turno'] ?? null) : null;
            $x['trae_foto'] = is_array($p) && (!empty($p['foto']) || !empty($p['foto_url']));
        }
        unset($x);

        return $this->respond(['status' => 'ok', 'data' => $rows, 'resumen' => $resumen, 'ultimo_aviso' => $ult->u ?? null]);
    }

    /**
     * GET webhooks-panel/avisos[?desde=AAAA-MM-DD HH:MM:SS]
     * Lo que alimenta la campanita: nuevos del webhook, sin ubicación, con datos por completar, errores y checadas sin sede.
     */
    public function avisos()
    {
        $db  = \Config\Database::connect();
        $mx  = new \DateTimeZone('America/Mexico_City');
        $desde = (string)($this->request->getGet('desde') ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $desde)) $desde = (new \DateTime('now', $mx))->modify('-24 hours')->format('Y-m-d H:i:s');

        // La campanita pregunta cada 2 min por usuario: se reutiliza el cálculo 60 s para no cargar la base
        $claveCache = 'avisos_gss_' . md5(substr($desde, 0, 15));
        try { $hit = cache($claveCache); } catch (\Throwable $e) { $hit = null; }
        if (is_array($hit)) return $this->respond(['status' => 'ok', 'data' => $hit]);

        $n = fn(string $sql, array $p = []) => (function () use ($db, $sql, $p) {
            try { return (int)($db->query($sql, $p)->getRow()->c ?? 0); } catch (\Throwable $e) { return 0; }
        })();

        // Empleados que dio de alta el webhook y siguen activos
        $deWebhook = "e.is_deleted = 0 AND e.estatus = 1 AND e.id IN (SELECT id_empleado FROM webhook_empleados_log WHERE resultado = 'creado' AND id_empleado IS NOT NULL)";

        $data = [
            'nuevos'           => $n("SELECT COUNT(*) c FROM webhook_empleados_log WHERE resultado = 'creado' AND created_at >= ?", [$desde]),
            'errores'          => $n("SELECT COUNT(*) c FROM webhook_empleados_log WHERE resultado = 'error' AND created_at >= ?", [$desde]),
            'sin_ubicacion'    => $n("SELECT COUNT(*) c FROM empleados e WHERE {$deWebhook} AND (e.id_ubicacion_principal IS NULL OR e.id_ubicacion_principal = 0)"),
            'info_por_llenar'  => $n("SELECT COUNT(*) c FROM empleados e WHERE {$deWebhook} AND (e.id_turno IS NULL OR e.id_turno = 0)"),
            'sin_rostro'       => $n("SELECT COUNT(*) c FROM empleados e WHERE {$deWebhook} AND e.rostro_enrolado = 0"),
            'servicios_sin_coordenadas' => $n("SELECT COUNT(*) c FROM servicios WHERE estatus = 1 AND (latitud IS NULL OR latitud = '' OR longitud IS NULL OR longitud = '')"),
            'checadas_sin_sede'=> $n("SELECT COUNT(*) c FROM checadas_gss_cola WHERE estado = 'sin_sede'"),
            'checadas_rechazadas' => $n("SELECT COUNT(*) c FROM checadas_gss_cola WHERE estado = 'rechazada' AND created_at >= ?", [$desde]),
            'desde'            => $desde,
        ];
        try { cache()->save($claveCache, $data, 60); } catch (\Throwable $e) { /* sin caché: se calcula siempre */ }
        return $this->respond(['status' => 'ok', 'data' => $data]);
    }

    public function checadas()
    {
        [$ini, $fin, $d, $h] = $this->rango();
        $est = trim((string)($this->request->getGet('estado') ?? ''));
        $q   = trim((string)($this->request->getGet('q') ?? ''));
        $db  = \Config\Database::connect();

        $where = ['q.fecha >= ?', 'q.fecha <= ?']; $par = [$d, $h];
        if (in_array($est, ['pendiente', 'reintento', 'sin_sede', 'enviada', 'rechazada', 'omitida', 'vencida'], true)) { $where[] = 'q.estado = ?'; $par[] = $est; }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(CONCAT_WS(\' \', e.nombre, e.paterno, e.materno) LIKE ? OR e.curp LIKE ? OR s.servicio LIKE ? OR q.ultimo_error LIKE ? OR q.id_empleado = ?)';
            array_push($par, $like, $like, $like, $like, ctype_digit(ltrim($q, '0')) && $q !== '' ? (int)ltrim($q, '0') : -1);
        }

        try {
            $rows = $db->query("
                SELECT q.id, q.origen, q.id_empleado, q.fecha, q.hora, q.tipo, q.estado, q.intentos, q.ultimo_error, q.enviada_at,
                       CONCAT_WS(' ', e.nombre, e.paterno, e.materno) AS empleado, e.curp,
                       s.servicio, s.gss_site_id
                FROM checadas_gss_cola q
                LEFT JOIN empleados e ON e.id = q.id_empleado
                LEFT JOIN servicios s ON s.id = q.id_ubicacion
                WHERE " . implode(' AND ', $where) . "
                ORDER BY q.id DESC LIMIT 1000", $par)->getResultArray();
            $r = $db->query("SELECT estado, COUNT(*) c FROM checadas_gss_cola WHERE fecha >= ? AND fecha <= ? GROUP BY estado", [$d, $h])->getResultArray();
            $resumen = array_merge(['pendiente' => 0, 'reintento' => 0, 'sin_sede' => 0, 'enviada' => 0, 'rechazada' => 0, 'omitida' => 0, 'vencida' => 0], array_column($r, 'c', 'estado'));
        } catch (\Throwable $e) {
            log_message('error', 'Panel webhooks checadas: ' . $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => '¿Falta correr migracion_checadas_gss.sql?'], 500);
        }

        foreach ($rows as &$x) $x['numero'] = $x['id_empleado'] ? str_pad((string)$x['id_empleado'], 6, '0', STR_PAD_LEFT) : null;
        unset($x);

        return $this->respond(['status' => 'ok', 'data' => $rows, 'resumen' => $resumen, 'configurado' => \App\Libraries\ChecadasGssLibrary::configurado()]);
    }
}
