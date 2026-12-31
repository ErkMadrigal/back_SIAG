<?php

namespace App\Controllers\Api\V1;

use CodeIgniter\RESTful\ResourceController;
use App\Libraries\CronEstadoLibrary;

/**
 * Estado del sistema para el panel (solo administradores):
 *   GET sistema/estado → crons (última y próxima ejecución) y versión de la app publicada.
 */
class SistemaController extends ResourceController
{
    protected $format = 'json';

    /** Tareas programadas en el cPanel (la programación real vive allá; aquí se describe). */
    private const TAREAS = [
        ['clave' => 'biometricos_sync',  'nombre' => 'Sincronización del biométrico', 'detalle' => 'Trae las checadas de los equipos (gateway) a SIAG',
         'minutos' => '*/19', 'horas' => '*', 'texto' => 'Cada 19 minutos', 'cada_seg' => 1140],
        ['clave' => 'cerrar_entradas',   'nombre' => 'Cierre automático de entradas', 'detalle' => 'Cierra las entradas sin salida cuando pasó la duración del turno + tolerancia',
         'minutos' => '0,30', 'horas' => '*', 'texto' => 'Cada 30 minutos (minutos 0 y 30)', 'cada_seg' => 1800],
        ['clave' => 'purgar_evidencias', 'nombre' => 'Limpieza de evidencias',        'detalle' => 'Borra las fotos de evidencia que ya cumplieron su retención',
         'minutos' => '15', 'horas' => '3', 'texto' => 'Todos los días a las 3:15', 'cada_seg' => 86400],
        ['clave' => 'purgar_auditoria',  'nombre' => 'Limpieza de auditoría de registros', 'detalle' => 'Borra las fotos y videos de auditoría con más de 6 meses (el renglón con los datos se conserva)',
         'minutos' => '30', 'horas' => '3', 'texto' => 'Todos los días a las 3:30', 'cada_seg' => 86400],
        ['clave' => 'enviar_checadas',   'nombre' => 'Envío de checadas a Grupo SS',  'detalle' => 'Manda las entradas y salidas (app y biométrico) al webhook de checadas; reintenta ante 429/503',
         'minutos' => '0,5,10,15,20,25,30,35,40,45,50,55', 'horas' => '*', 'texto' => 'Cada 5 minutos', 'cada_seg' => 300],
        ['clave' => 'enviar_checadas_diario', 'nombre' => 'Envío diario de checadas del biométrico', 'detalle' => 'Manda a Grupo SS la entrada (primera marcación) y la salida (última) de cada sesión de trabajo cerrada. Solo con GSS_BIO_MODO=diario',
         'minutos' => '59', 'horas' => '5', 'texto' => 'Todos los días a las 23:59 (hora de México; en el cPanel va a las 5:59 porque el servidor está en UTC)', 'cada_seg' => 86400],
    ];

    /** Tarea → [controlador, método] que la ejecuta (los mismos que llaman los crons del cPanel). */
    private const EJECUTORES = [
        'biometricos_sync'       => ['App\Controllers\Api\V1\BiometricosGatewayController', 'sincronizar'],
        'cerrar_entradas'        => ['App\Controllers\Api\V1\MantenimientoController', 'cerrarEntradas'],
        'purgar_evidencias'      => ['App\Controllers\Api\V1\MantenimientoController', 'purgarEvidencias'],
        'purgar_auditoria'       => ['App\Controllers\Api\V1\MantenimientoController', 'purgarAuditoria'],
        'enviar_checadas'        => ['App\Controllers\Api\V1\MantenimientoController', 'enviarChecadas'],
        'enviar_checadas_diario' => ['App\Controllers\Api\V1\MantenimientoController', 'enviarChecadasDiario'],
    ];

    /**
     * POST sistema/tareas/{clave}/ejecutar — corre una tarea programada ahora (solo administradores).
     * Usa el mismo código que el cron, sin pasar por la URL: la CRON_KEY no sale del servidor.
     * Body opcional: { horas } para la sincronización del biométrico, { desde, cierre_h, lotes } para el envío diario.
     */
    public function ejecutar($clave = '')
    {
        $u = $this->request->jwtUser ?? null;
        if (!$u || (int)($u->nivel ?? 99) > 2) {
            return $this->respond(['status' => 'error', 'message' => 'Sin permiso'], 403);
        }
        if (!isset(self::EJECUTORES[$clave])) {
            return $this->respond(['status' => 'error', 'message' => 'Tarea desconocida'], 404);
        }
        $cron = (string) env('CRON_KEY', '');
        if ($cron === '') {
            return $this->respond(['status' => 'error', 'message' => 'Falta CRON_KEY en el .env del servidor'], 503);
        }

        // Una sola ejecución a la vez por tarea (doble clic o el cron corriendo al mismo tiempo)
        $lock = @fopen(WRITEPATH . 'cron_' . $clave . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return $this->respond(['status' => 'error', 'message' => 'Esa tarea ya se está ejecutando. Espera a que termine.'], 409);
        }
        @set_time_limit(280);
        @ignore_user_abort(true);

        // Parámetros permitidos (el controlador los lee como si vinieran en la URL del cron)
        try { $b = (array) ($this->request->getJSON(true) ?? []); } catch (\Throwable $e) { $b = []; }
        $get = ['key' => $cron];
        if ($clave === 'biometricos_sync' && isset($b['horas']))      $get['horas'] = max(1, min(240, (int)$b['horas']));
        if ($clave === 'enviar_checadas_diario') {
            if (isset($b['desde']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$b['desde'])) $get['desde'] = (string)$b['desde'];
            if (isset($b['cierre_h']) && is_numeric($b['cierre_h'])) $get['cierre_h'] = (float)$b['cierre_h'];
            if (isset($b['lotes'])) $get['lotes'] = max(1, min(20, (int)$b['lotes']));
        }

        try {
            [$clase, $metodo] = self::EJECUTORES[$clave];
            $req = service('request');
            $req->setGlobal('get', $get);
            $ctrl = new $clase();
            $ctrl->initController($req, service('response'), service('logger'));
            $resp = $ctrl->$metodo();
            $codigo = $resp->getStatusCode();
            $json = json_decode((string) $resp->getBody(), true);
        } catch (\Throwable $e) {
            log_message('error', 'Ejecución manual ' . $clave . ': ' . $e->getMessage());
            flock($lock, LOCK_UN); fclose($lock);
            return $this->respond(['status' => 'error', 'message' => 'Falló la ejecución: ' . mb_substr($e->getMessage(), 0, 160)], 500);
        }
        flock($lock, LOCK_UN); fclose($lock);

        $ok = $codigo >= 200 && $codigo < 300 && (($json['status'] ?? 'ok') === 'ok') && (($json['ok'] ?? true) !== false);
        return $this->respond([
            'status' => $ok ? 'ok' : 'error',
            'message' => $ok ? 'Ejecutada' : (string)($json['message'] ?? $json['error'] ?? ('Terminó con error (HTTP ' . $codigo . ')')),
            'data' => ['clave' => $clave, 'http' => $codigo, 'resultado' => $json],
        ]);
    }

    public function estado()
    {
        $u = $this->request->jwtUser ?? null;
        if (!$u || (int)($u->nivel ?? 99) > 2) {
            return $this->respond(['status' => 'error', 'message' => 'Sin permiso'], 403);
        }

        $mx     = new \DateTimeZone('America/Mexico_City');
        $cronTz = new \DateTimeZone((string) env('CRON_TZ', date_default_timezone_get()));
        $ahora  = time();
        $latido = CronEstadoLibrary::leer();

        $tareas = [];
        foreach (self::TAREAS as $t) {
            $l      = $latido[$t['clave']] ?? null;
            $prox   = CronEstadoLibrary::proxima($t['minutos'], $t['horas'], $cronTz, $ahora);
            $estado = 'nunca';
            if ($l) {
                $estado = !$l['ok'] ? 'error' : (($ahora - (int)$l['ts']) > $t['cada_seg'] * 2 + 300 ? 'atrasado' : 'ok');
            }
            $tareas[] = [
                'clave'        => $t['clave'],
                'nombre'       => $t['nombre'],
                'detalle'      => $t['detalle'],
                'programacion' => $t['texto'],
                'ultima'       => $l ? [
                    'fecha'   => (new \DateTime('@' . (int)$l['ts']))->setTimezone($mx)->format('Y-m-d H:i:s'),
                    'hace_min'=> (int) floor(($ahora - (int)$l['ts']) / 60),
                    'ok'      => (bool)$l['ok'],
                    'detalle' => $l['detalle'] ?? '',
                ] : null,
                'proxima'      => $prox ? (new \DateTime('@' . $prox))->setTimezone($mx)->format('Y-m-d H:i:s') : null,
                'proxima_en_min' => $prox ? (int) ceil(($prox - $ahora) / 60) : null,
                'estado'       => $estado,
            ];
        }

        return $this->respond([
            'status' => 'ok',
            'data'   => [
                'hora_servidor' => (new \DateTime('now', $mx))->format('Y-m-d H:i:s'),
                'tareas'        => $tareas,
                'version'       => $this->version(),
            ],
        ]);
    }

    /** Versión publicada de la app y si el APK realmente está descargable. */
    private function version(): array
    {
        $f = WRITEPATH . 'app_publicada/version.json';   // publicada desde el panel
        if (!is_file($f)) $f = FCPATH . 'app/version.json';
        if (!is_file($f)) return ['publicada' => false];
        $j = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($f)), true);
        if (!is_array($j)) return ['publicada' => false, 'error' => 'version.json con formato inválido'];

        $mx  = new \DateTimeZone('America/Mexico_City');
        $url = (string) ($j['apk_url'] ?? '');
        return [
            'publicada'      => true,
            'versionCode'    => (int) ($j['versionCode'] ?? 0),
            'versionName'    => (string) ($j['versionName'] ?? ''),
            'notas'          => (string) ($j['notas'] ?? ''),
            'obligatoria'    => (bool) ($j['obligatoria'] ?? false),
            'tamano'         => (int) ($j['tamano'] ?? 0),
            'apk_url'        => $url !== '' ? $url : \App\Libraries\UrlLibrary::api('app/descargar'),
            'actualizado_en' => (new \DateTime('@' . filemtime($f)))->setTimezone($mx)->format('Y-m-d H:i:s'),
            'apk_disponible' => $url !== '' ? $this->apkDisponible($url) : (is_file(dirname($f) . DIRECTORY_SEPARATOR . 'kiosko_SIAG.apk') ? true : null),
        ];
    }

    private function apkDisponible(string $url): ?bool
    {
        if (!function_exists('curl_init')) return null;
        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_RETURNTRANSFER => true]);
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 0) return null;
            return $code >= 200 && $code < 300;
        } catch (\Throwable $e) { return null; }
    }
}
