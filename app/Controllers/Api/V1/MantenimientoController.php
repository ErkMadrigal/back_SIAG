<?php

namespace App\Controllers\Api\V1;

use CodeIgniter\RESTful\ResourceController;
use App\Models\EmpleadoModel;

/**
 * Tareas programadas (se llaman desde un cron de cPanel con curl).
 *
 *   GET /api/v1/mantenimiento/cerrar-entradas?key=XXXX
 *
 * Cierra las entradas que se quedaron sin salida (turno terminado hace más de 4 h) con
 * estado_salida = 'no_registrada'. Requiere CRON_KEY en el .env del servidor; sin ella
 * el endpoint queda desactivado.
 */
class MantenimientoController extends ResourceController
{
    protected $format = 'json';

    public function cerrarEntradas()
    {
        $esperada = (string) env('CRON_KEY', '');
        $recibida = (string) ($this->request->getGet('key') ?? '');

        if ($esperada === '' || !hash_equals($esperada, $recibida)) {
            return $this->respond(['status' => 'error', 'message' => 'No autorizado'], 403);
        }

        try {
            $n = (new EmpleadoModel())->cerrarEntradasAbiertas();
        } catch (\Throwable $e) {
            log_message('error', 'Cron cerrar-entradas: ' . $e->getMessage());
            \App\Libraries\CronEstadoLibrary::registrar('cerrar_entradas', false, $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => 'Error al cerrar entradas'], 500);
        }
        \App\Libraries\CronEstadoLibrary::registrar('cerrar_entradas', true, "Cerró {$n} entrada(s)");

        return $this->respond(['status' => 'ok', 'cerradas' => $n]);
    }

    /**
     * GET /api/v1/mantenimiento/corregir-cierres?key=XXXX&simular=1
     * Ajusta los cierres automáticos viejos: salida = entrada + duración del turno.
     * Con simular=1 (por defecto) solo muestra qué haría; con simular=0 lo aplica.
     * marca=normal además los deja como salida normal (sin la marca de cierre automático).
     */
    public function corregirCierres()
    {
        $esperada = (string) env('CRON_KEY', '');
        $recibida = (string) ($this->request->getGet('key') ?? '');
        if ($esperada === '' || !hash_equals($esperada, $recibida)) {
            return $this->respond(['status' => 'error', 'message' => 'No autorizado'], 403);
        }
        $simular = $this->request->getGet('simular') !== '0';
        $marca   = $this->request->getGet('marca') === 'normal' ? 'normal' : null;
        try {
            $r = (new EmpleadoModel())->corregirCierresAutomaticos($simular, $marca);
        } catch (\Throwable $e) {
            log_message('error', 'Corregir cierres: ' . $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => 'Error al corregir'], 500);
        }
        return $this->respond(['status' => 'ok', 'simulacion' => $simular] + $r);
    }

    /** GET /api/v1/mantenimiento/purgar-evidencias?key=XXXX — borra evidencias vencidas (EVIDENCIA_DIAS, 30 por defecto). */
    public function purgarEvidencias()
    {
        $esperada = (string) env('CRON_KEY', '');
        $recibida = (string) ($this->request->getGet('key') ?? '');
        if ($esperada === '' || !hash_equals($esperada, $recibida)) {
            return $this->respond(['status' => 'error', 'message' => 'No autorizado'], 403);
        }
        try {
            $n = \App\Libraries\EvidenciaLibrary::purgar();
            \App\Libraries\CronEstadoLibrary::registrar('purgar_evidencias', true, "Eliminó {$n} evidencia(s)");
            return $this->respond(['status' => 'ok', 'eliminadas' => $n]);
        } catch (\Throwable $e) {
            log_message('error', 'Cron purgar-evidencias: ' . $e->getMessage());
            \App\Libraries\CronEstadoLibrary::registrar('purgar_evidencias', false, $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => 'Error al purgar'], 500);
        }
    }

    /** GET /api/v1/mantenimiento/purgar-auditoria?key=XXXX — borra foto/video de auditoría con más de AUDITORIA_DIAS (180); conserva el renglón. */
    public function purgarAuditoria()
    {
        if ($this->sinCronKey()) {
            return $this->respond(['status' => 'error', 'message' => 'No autorizado'], 403);
        }
        try {
            $n = \App\Libraries\AuditoriaLibrary::purgar();
            \App\Libraries\CronEstadoLibrary::registrar('purgar_auditoria', true, "Limpió archivos de {$n} registro(s)");
            return $this->respond(['status' => 'ok', 'limpiados' => $n]);
        } catch (\Throwable $e) {
            log_message('error', 'Cron purgar-auditoria: ' . $e->getMessage());
            \App\Libraries\CronEstadoLibrary::registrar('purgar_auditoria', false, $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => 'Error al purgar'], 500);
        }
    }

    private function sinCronKey(): bool
    {
        $esperada = (string) env('CRON_KEY', '');
        return $esperada === '' || !hash_equals($esperada, (string) ($this->request->getGet('key') ?? ''));
    }

    /** GET /api/v1/mantenimiento/enviar-checadas?key=XXXX — cron cada 5 min: manda las checadas a Grupo SS. */
    public function enviarChecadas()
    {
        if ($this->sinCronKey()) return $this->respond(['status' => 'error', 'message' => 'No autorizado'], 403);
        try {
            $r = \App\Libraries\ChecadasGssLibrary::correr();
        } catch (\Throwable $e) {
            log_message('error', 'Cron enviar-checadas: ' . $e->getMessage());
            \App\Libraries\CronEstadoLibrary::registrar('enviar_checadas', false, $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => 'Error al enviar checadas (¿falta correr migracion_checadas_gss.sql?)'], 500);
        }
        $det = isset($r['mensaje']) ? $r['mensaje'] : "Encoló {$r['encoladas']}, envió {$r['enviadas']}, rechazadas {$r['rechazadas']}, sin sede {$r['sin_sede']}, pendientes {$r['pendientes']}" . ($r['error'] ? " · {$r['error']}" : '');
        \App\Libraries\CronEstadoLibrary::registrar('enviar_checadas', (bool)$r['ok'], $det);
        return $this->respond(['status' => $r['ok'] ? 'ok' : 'error'] + $r);
    }

    /**
     * GET /api/v1/mantenimiento/enviar-checadas-diario?key=XXXX — cron diario (23:59): manda a Grupo SS la ENTRADA (primera marcación) y la SALIDA
     * (última) de cada sesión de trabajo cerrada del biométrico. Solo actúa con GSS_BIO_MODO=diario en el .env.
     */
    public function enviarChecadasDiario()
    {
        if ($this->sinCronKey()) return $this->respond(['status' => 'error', 'message' => 'No autorizado'], 403);
        try {
            // ?cierre_h=2 -> considera cerrada una sesión 2 h después de su última marcación (0 = mandar todo ya); ?desde=AAAA-MM-DD
            $ch = $this->request->getGet('cierre_h');
            $ds = (string)($this->request->getGet('desde') ?? '');
            $r = \App\Libraries\ChecadasGssLibrary::correrDiario(
                ($ch !== null && $ch !== '' && is_numeric($ch)) ? max(0, (float)$ch) : null,
                preg_match('/^\d{4}-\d{2}-\d{2}$/', $ds) ? $ds : null,
                (int)($this->request->getGet('lotes') ?: 5),   // ?lotes=N (def. 5) y ?tam=N checadas por lote (def. 100, máx. 500)
                (int)($this->request->getGet('tam') ?: 100),
                (int)($this->request->getGet('timeout') ?: 30),
                is_numeric($this->request->getGet('gap_h')) ? (float)$this->request->getGet('gap_h') : null
            );
        } catch (\Throwable $e) {
            log_message('error', 'Cron enviar-checadas-diario: ' . $e->getMessage());
            \App\Libraries\CronEstadoLibrary::registrar('enviar_checadas_diario', false, $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => 'Error en el envío diario de checadas'], 500);
        }
        if (isset($r['mensaje'])) { $det = $r['mensaje']; }
        else {
            $d = $r['diario'];
            $det = "Sesiones {$d['sesiones']} (abiertas {$d['abiertas']}, ya enviadas {$d['ya_enviadas']}) · entradas {$d['entradas']}, salidas {$d['salidas']} · envió {$r['enviadas']}, rechazadas {$r['rechazadas']}, sin sede {$r['sin_sede']}, pendientes {$r['pendientes']}" . ($r['error'] ? " · {$r['error']}" : '');
        }
        \App\Libraries\CronEstadoLibrary::registrar('enviar_checadas_diario', (bool)$r['ok'], $det);
        return $this->respond(['status' => $r['ok'] ? 'ok' : 'error'] + $r);
    }

    /** GET /api/v1/mantenimiento/gss-mapear-sedes?key=XXXX&simular=1&limite=100 — liga servicios de SIAG con las sedes de Grupo SS por nombre exacto. */
    public function mapearSedesGss()
    {
        if ($this->sinCronKey()) return $this->respond(['status' => 'error', 'message' => 'No autorizado'], 403);
        $simular = $this->request->getGet('simular') !== '0';
        $r = \App\Libraries\ChecadasGssLibrary::mapearSedes($simular, (int)($this->request->getGet('limite') ?? 100));
        return $this->respond(['status' => $r['error'] ? 'error' : 'ok', 'simulacion' => $simular] + $r);
    }

    /** GET /api/v1/mantenimiento/gss-enviar-coordenadas?key=XXXX&simular=1&limite=50 — sube a Grupo SS la coordenada de cada servicio ya cruzado (con gss_site_id). */
    public function enviarCoordenadasGss()
    {
        if ($this->sinCronKey()) return $this->respond(['status' => 'error', 'message' => 'No autorizado'], 403);
        $simular = $this->request->getGet('simular') !== '0';
        $r = \App\Libraries\ChecadasGssLibrary::enviarCoordenadas($simular, (int)($this->request->getGet('limite') ?? 50));
        return $this->respond(['status' => $r['errores'] ? 'error' : 'ok', 'simulacion' => $simular] + $r);
    }

    /** GET /api/v1/mantenimiento/gss-resumen?key=XXXX — cómo va la cola de checadas. */
    public function resumenGss()
    {
        if ($this->sinCronKey()) return $this->respond(['status' => 'error', 'message' => 'No autorizado'], 403);
        try { return $this->respond(['status' => 'ok'] + \App\Libraries\ChecadasGssLibrary::resumen()); }
        catch (\Throwable $e) { return $this->respond(['status' => 'error', 'message' => 'Falta correr migracion_checadas_gss.sql'], 500); }
    }
}
