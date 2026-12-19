<?php

namespace App\Controllers\Api\V1;

use CodeIgniter\RESTful\ResourceController;
use App\Models\EmpleadoModel;
use App\Models\TokenQrModel;
use App\Libraries\AuditLibrary;

/**
 * BiometricoController
 *
 * Migración de las acciones biométricas del employees.php legacy.
 * Rutas base: /api/v1/biometrico
 *
 * POST /buscar                → getEmpleadoBiometrico (buscar empleado en biométrico)
 * POST /registro              → registroEmpleadoBiometrico (registrar entrada/salida)
 * POST /qr/generar            → getQr (generar token QR)
 * POST /qr/usar               → setQr (usar token QR para asistencia)
 * GET  /registros             → registros_biometrico (historial con búsqueda)
 */
class BiometricoController extends ResourceController
{
    protected $format = 'json';

    /**
     * POST /api/v1/biometrico/buscar-login
     * Busca empleado sin validar asistencia — solo para login del kiosko.
     */

    public function buscarLogin(): mixed
    {
        $model = new EmpleadoModel();
        $query = trim($this->request->getVar('query') ?? '');

        if ($query === '') {
            return $this->respond(['status' => 'error', 'message' => 'Se requiere un identificador'], 400);
        }

        $len = strlen($query);
        if (!in_array($len, [6, 11, 13, 18], true) && !ctype_digit($query)) {
            return $this->respond(['status' => 'error', 'message' => 'Identificador inválido'], 422);
        }

        $existe = $model->buscarBiometrico($query, $len);
        if (!$existe) {
            return $this->respond(['status' => 'error', 'message' => 'Empleado no encontrado, verifica tu identificador'], 404);
        }

        // ── Buscar si el empleado tiene usuario ligado ────────────────
        $db       = \Config\Database::connect();
        $operador = $db->query("
            SELECT u.id, u.name_user, u.id_rol_sistema, u.estatus,
                rs.nivel, rs.slug AS rol_slug
            FROM usuario u
            INNER JOIN rol_sistema rs ON rs.id = u.id_rol_sistema
            WHERE u.id_empleado = ?
            AND u.estatus = 1
            AND u.is_deleted = 0
            LIMIT 1
        ", [(int)$existe['id']])->getRowArray();

        $vistas = [];
        if ($operador) {
            $usuarioModel = new \App\Models\UsuarioModel();
            $vistas = $usuarioModel->vistasDelUsuario((int)$operador['id'], (int)$operador['id_rol_sistema']);
        }

        return $this->respond([
            'status' => 'ok',
            'data'   => $existe,
            'operador' => $operador ? [
                'id'       => (int)$operador['id'],
                'username' => $operador['name_user'],
                'rol'      => $operador['rol_slug'],
                'nivel'    => (int)$operador['nivel'],
                'vistas'   => $vistas,
            ] : null,
            'permisos_app' => \App\Controllers\Api\V1\AppPermisosController::leer((int)$existe['id']),
        ]);
    }

    /** Resumen del último registro de la persona, para mostrarlo en la app cuando se rechaza una checada. */
    private function resumenUltimo(array $u): ?array
    {
        if (!$u) return null;
        return [
            'id'    => (int)($u['id'] ?? 0),
            'tipo'  => ((int)($u['id_status'] ?? 0)) === 1 ? 'Entrada' : 'Salida',
            'fecha' => (string)($u['fecha'] ?? ''),
            'hora'  => (string)($u['hora'] ?? ''),
            'auto'  => ($u['origen'] ?? '') === 'sistema',   // cierre automático del sistema
        ];
    }

    /**
     * POST /api/v1/biometrico/registro
     *
     * Registra entrada o salida del biométrico.
     * Body: { id_empleado, lat, lon, ip, salida:bool }
     */
    public function registro(): mixed
    {
        $actor        = $this->request->jwtUser ?? null;
        $idCapturista = (int)($this->request->getVar('id_capturista') ?? ($actor ? $actor->id : 0));

        $model = new EmpleadoModel();

        $rules = [
            'id_empleado' => 'required|integer|greater_than[0]',
            'lat'         => 'required|decimal',
            'lon'         => 'required|decimal',
            'ip'          => 'required|valid_ip',
        ];

        if (!$this->validate($rules)) {
            return $this->respond([
                'status'  => 'error',
                'message' => 'Datos inválidos',
                'errors'  => $this->validator->getErrors(),
            ], 422);
        }

        $idEmpleado  = (int)$this->request->getVar('id_empleado');
        $lat         = (float)$this->request->getVar('lat');
        $lon         = (float)$this->request->getVar('lon');
        $ip          = trim($this->request->getVar('ip'));
        $salida      = filter_var($this->request->getVar('salida'), FILTER_VALIDATE_BOOLEAN);
        $nuevoStatus = $salida ? 2 : 1;
        // Salida antes de hora que el propio empleado CONFIRMÓ en el kiosko (sin internet)
        $anticipadaConfirmada = filter_var($this->request->getVar('salida_anticipada_confirmada'), FILTER_VALIDATE_BOOLEAN);

        // ── Dispositivo (antifraude / bloqueo remoto) ─────────────
        $deviceId = trim((string)($this->request->getVar('device_id') ?? ''));
        if (!preg_match('/^[A-Za-z0-9\-]{8,64}$/', $deviceId)) $deviceId = '';
        if ($deviceId !== '') {
            try {
                $bloq = \Config\Database::connect()
                    ->query('SELECT bloqueado FROM dispositivos WHERE device_id = ?', [$deviceId])->getRowArray();
                if ($bloq && (int)$bloq['bloqueado'] === 1) {
                    return $this->respond([
                        'status'  => 'error',
                        'code'    => 'dispositivo_bloqueado',
                        'message' => 'Este dispositivo está bloqueado. Contacta al administrador.',
                    ], 403);
                }
            } catch (\Throwable $e) { /* tabla aún no existe */ }
        }

        // ── Origen del registro (kiosko | web) ────────────────────
        // Desde el navegador solo se acepta dentro del radio de un servicio dado de alta.
        $origen = strtolower(trim((string)($this->request->getVar('origen') ?? 'kiosko')));
        $origen = $origen === 'web' ? 'web' : 'kiosko';
        $servicioWeb = null;
        if ($origen === 'web') {
            $radioWeb    = 300; // metros
            $servicioWeb = $model->servicioMasCercano($lat, $lon, $radioWeb);
            if (($servicioWeb['status'] ?? '') !== 'ok') {
                return $this->respond([
                    'status'  => 'error',
                    'code'    => 'fuera_de_zona',
                    'message' => 'Tu ubicación no está dentro de una zona o rango permitido (' . $radioWeb . ' m), o el servicio no está dado de alta.',
                ], 403);
            }
        }

        // ── Obtener turno del empleado ────────────────────────────
        $db    = \Config\Database::connect();
        $turno = $db->query(
            'SELECT e.id_turno, mt.valor AS turno_valor
             FROM empleados e
             LEFT JOIN multicatalogo mt ON e.id_turno = mt.id
             WHERE e.id = ?',
            [$idEmpleado]
        )->getRowArray();

        $idTurno = (int)($turno['id_turno'] ?? 0);

        $configTurnos = [
            1367 => ['entrada' => '08:00', 'salida' => '08:00', 'siguiente_dia' => true,  'tipo' => '24x24'],
            1382 => ['entrada' => '08:00', 'salida' => '20:00', 'siguiente_dia' => false, 'tipo' => '12x12'],
            1387 => ['entrada' => '09:00', 'salida' => '19:00', 'siguiente_dia' => false, 'tipo' => 'admin'],
            1398 => ['entrada' => '08:00', 'salida' => '08:00', 'siguiente_dia' => true,  'tipo' => '12x24'],
            1399 => ['entrada' => '07:00', 'salida' => '19:00', 'siguiente_dia' => false, 'tipo' => 'diurno'],
            1400 => ['entrada' => '19:00', 'salida' => '07:00', 'siguiente_dia' => true,  'tipo' => 'nocturno'],
        ];

        $configTurno = $configTurnos[$idTurno] ?? null;
        $ahora       = new \DateTime('now', new \DateTimeZone('America/Mexico_City'));

        // Registro hecho SIN internet en el kiosko: llega horas después pero
        // con la hora real en que se checó (fecha_local, ISO 8601). Se acepta
        // solo si es de los últimos 7 días y no está en el futuro, para que
        // retardos/salidas se calculen con la hora verdadera.
        $fechaLocalRaw = trim((string)($this->request->getVar('fecha_local') ?? ''));
        $esOffline     = false;
        if ($fechaLocalRaw !== '') {
            try {
                $fl  = new \DateTime($fechaLocalRaw);
                $fl->setTimezone(new \DateTimeZone('America/Mexico_City'));
                $dif = $ahora->getTimestamp() - $fl->getTimestamp();
                if ($dif >= -300 && $dif <= 7 * 86400) {
                    $ahora     = $fl;
                    $esOffline = true;
                }
            } catch (\Exception $e) { /* fecha inválida: se usa la actual */ }
        }

        // ── Validar doble entrada/salida ──────────────────────────
        $ultima     = $model->ultimaAsistencia($idEmpleado);
        $lastStatus = (int)(($ultima['data'] ?? [])['id_status'] ?? 0);

        // Entrada olvidada sin salida (turno ya terminó): se cierra sola y puede registrar la nueva
        if ($nuevoStatus === 1 && $lastStatus === 1) {
            try {
                if ($model->cerrarEntradasAbiertas($idEmpleado, $ahora) > 0) {
                    $ultima     = $model->ultimaAsistencia($idEmpleado);
                    $lastStatus = (int)(($ultima['data'] ?? [])['id_status'] ?? 0);
                }
            } catch (\Throwable $e) {
                log_message('error', 'Cierre automático de entrada: ' . $e->getMessage());
            }
        }

        // Salida real cuando el sistema ya le había puesto un cierre automático a una entrada reciente:
        // sí tenía entrada, así que la salida real reemplaza al cierre (no se inserta otra fila).
        $reabrirId = 0;
        if ($nuevoStatus === 2 && $lastStatus !== 1) {
            $cierre = null;
            try { $cierre = $model->cierreAutomaticoReciente($idEmpleado, $ahora); } catch (\Throwable $e) { /* sin cierre */ }
            if ($cierre) {
                $reabrirId = (int)$cierre['id'];
            } else {
                // Rastro para diagnosticar "dice que no tiene entrada" aunque la persona sí checó
                $u = $ultima['data'] ?? [];
                log_message('error', 'SIN_ENTRADA registro emp=' . $idEmpleado
                    . ' ultima_id=' . ($u['id'] ?? 'null') . ' st=' . ($u['id_status'] ?? 'null')
                    . ' fecha=' . ($u['fecha'] ?? '') . ' ' . ($u['hora'] ?? '')
                    . ' device=' . $deviceId . ' offline=' . ($esOffline ? 1 : 0) . ' ahora=' . $ahora->format('Y-m-d H:i:s'));
                return $this->respond([
                    'status'  => 'error',
                    'message' => 'No puedes registrar salida: sin entrada previa',
                    'data'    => ['ultimo' => $this->resumenUltimo($ultima['data'] ?? [])],
                ], 409);
            }
        }

        if ($nuevoStatus === 1 && $lastStatus === 1) {
            return $this->respond([
                'status'  => 'error',
                'message' => 'No puedes registrar doble entrada: ya tienes una entrada activa',
                'data'    => ['ultimo' => $this->resumenUltimo($ultima['data'] ?? [])],
            ], 409);
        }

        // ── Lógica de ENTRADA ─────────────────────────────────────
        // Ya no se calculan retardos: no se sabe a qué hora entra cada quien (cada turno corre desde la hora
        // real de su entrada). La entrada siempre se registra normal; lo que se vigila es la SALIDA.
        $estadoEntrada  = null;
        $minutosRetardo = 0;

        // ── Lógica de SALIDA — nunca se bloquea; solo se marca si fue anticipada ──
        // Puede checar salida a cualquier hora (antes o después de su horario). Si sale
        // 30 min o más antes de que termine su turno queda como "anticipada" y el panel
        // lo muestra. No requiere autorización previa.
        $ultimaEntrada    = null;
        $estadoSalida     = null;
        $minutosAnticipada = 0;
        if ($nuevoStatus === 2) {
            $ultimaEntrada = $db->query(
                "SELECT id, fecha, hora FROM asistencias
                 WHERE id_empleado = ? AND id_status = 1
                 ORDER BY id DESC LIMIT 1",
                [$idEmpleado]
            )->getRowArray();

            if ($ultimaEntrada) {
                $fechaEntrada = new \DateTime(
                    $ultimaEntrada['fecha'] . ' ' . $ultimaEntrada['hora'],
                    new \DateTimeZone('America/Mexico_City')
                );
                // El turno cuenta desde la entrada REAL (si llegó antes, de ahí corre su horario): 12x12 entra 9 am -> sale 9 pm
                $fechaSalida = $idTurno ? \App\Libraries\TurnosLibrary::horaSalida($idTurno, $fechaEntrada) : null;
                if (!$fechaSalida && $configTurno) {   // sin duración conocida: horario fijo del turno
                    $fechaSalida = clone $fechaEntrada;
                    if ($configTurno['siguiente_dia']) $fechaSalida->modify('+1 day');
                    [$hSal, $mSal] = explode(':', $configTurno['salida']);
                    $fechaSalida->setTime((int)$hSal, (int)$mSal, 0);
                }
                if ($fechaSalida) {
                    $faltan = (int)floor(($fechaSalida->getTimestamp() - $ahora->getTimestamp()) / 60);
                    if ($faltan >= 30) {   // 30 min o más antes de terminar su turno = salida anticipada
                        $estadoSalida      = 'anticipada';
                        $minutosAnticipada = $faltan;
                        // La app nueva pide confirmación antes de registrar (la vieja no manda 'acepta_confirmacion' y se registra directo)
                        $aceptaConfirmacion = filter_var($this->request->getVar('acepta_confirmacion'), FILTER_VALIDATE_BOOLEAN);
                        if ($aceptaConfirmacion && !$anticipadaConfirmada && !$esOffline) {
                            return $this->respond([
                                'status'  => 'confirmar_anticipada',
                                'message' => 'Vas a salir antes de tu hora',
                                'data'    => ['minutos_faltan' => $faltan, 'hora_salida' => $fechaSalida->format('H:i')],
                            ], 200);
                        }
                    } else {
                        $estadoSalida = 'normal';
                    }
                }
            }
        }

        // ── Registrar asistencia ──────────────────────────────────
        $servicio   = $origen === 'web' ? $servicioWeb : $model->servicioMasCercano($lat, $lon, 500);
        $idServicio = (int)(($servicio['data'] ?? [])['id'] ?? 0);

        if ($reabrirId > 0) {
            // Se sustituye el cierre automático por la salida real (hora, GPS y estado reales)
            $upd = [
                'fecha'         => $ahora->format('Y-m-d'),
                'hora'          => $ahora->format('H:i:s'),
                'latitud'       => $lat,
                'longitud'      => $lon,
                'ip'            => $ip,
                'id_capturista' => $idCapturista,
                'id_ubicacion'  => $idServicio ?: null,
                'estado_salida' => $estadoSalida ?? 'normal',
            ];
            if ($db->fieldExists('origen', 'asistencias')) $upd['origen'] = $origen;
            try {
                $db->table('asistencias')->where('id', $reabrirId)->update($upd);
            } catch (\Throwable $e) {
                unset($upd['estado_salida']);
                $db->table('asistencias')->where('id', $reabrirId)->update($upd);
            }
            $asistencia = ['status' => 'ok', 'id' => $reabrirId];
        } else {
        $asistencia = $model->registrarAsistencia(
            $idEmpleado, $lat, $lon, $ip,
            $nuevoStatus,
            $idCapturista,
            $idServicio,
            [
                'id_turno'              => $idTurno,
                'estado_entrada'        => $estadoEntrada,
                'minutos_retardo'       => $minutosRetardo,
                'id_asistencia_entrada' => $nuevoStatus === 2 ? ($ultimaEntrada['id'] ?? null) : null,
                'fecha'                 => $ahora->format('Y-m-d'),
                'hora'                  => $ahora->format('H:i:s'),
                'origen'                => $origen,
                'estado_salida'         => $estadoSalida,
                'minutos_anticipada'    => $minutosAnticipada,
                'device_id'             => $deviceId,
            ]
        );
        }

        if ($asistencia['status'] !== 'ok') {
            return $this->respond($asistencia, 500);
        }

        // Evidencia fotográfica (solo si el servidor la tiene activa; si falla, no afecta el registro)
        $evid = (string)($this->request->getVar('evidencia') ?? '');
        if ($evid !== '') {
            \App\Libraries\EvidenciaLibrary::guardar((int)($asistencia['id'] ?? 0), $evid);
        }

        $model->actualizarActividad($idEmpleado, $nuevoStatus);

        AuditLibrary::log(
            $idCapturista,
            $nuevoStatus === 1 ? 'BIOMETRICO_ENTRADA' : 'BIOMETRICO_SALIDA',
            'asistencias',
            (string)$idEmpleado,
            ($nuevoStatus === 1 ? 'Entrada' : 'Salida') . " — turno: {$idTurno} — IP: {$ip} — origen: {$origen}"
        );

        // ── Respuesta enriquecida ─────────────────────────────────
        $response = [
            'status'  => 'ok',
            'tipo'    => $nuevoStatus === 1 ? 'entrada' : 'salida',
            'mensaje' => $nuevoStatus === 1 ? 'Entrada registrada' : 'Salida registrada',
            'data'    => [
                'turno'           => $configTurno['tipo'] ?? 'desconocido',
                'estado_entrada'  => $estadoEntrada,
                'minutos_retardo' => $minutosRetardo,
                'estado_salida'      => $estadoSalida,
                'minutos_anticipada' => $minutosAnticipada,
            ],
        ];

        if ($nuevoStatus === 2 && $estadoSalida === 'anticipada') {
            $response['mensaje'] = "Salida registrada (anticipada, {$minutosAnticipada} min antes de tu horario)";
        }

        if ($nuevoStatus === 1) {
            // La hora de salida corre desde la hora REAL de la entrada: 12x12 entra 7 am -> 7 pm; 24x24 -> mismo día siguiente
            $horaSalida = $idTurno ? \App\Libraries\TurnosLibrary::horaSalida($idTurno, $ahora) : null;
            if (!$horaSalida && $configTurno) {
                $horaSalida = clone $ahora;
                if ($configTurno['siguiente_dia']) $horaSalida->modify('+1 day');
                [$h, $m] = explode(':', $configTurno['salida']);
                $horaSalida->setTime((int)$h, (int)$m, 0);
            }
            if ($horaSalida) $response['data']['hora_salida_esperada'] = $horaSalida->format('H:i \d\e\l d/m/Y');
        }

        return $this->respond($response);
    }


    /**
     * GET /api/v1/biometrico/semana/:id  (público, como el resto del kiosko)
     * Asistencias de la semana en curso (lunes a hoy, hora de México).
     */
    public function semana($id = null): mixed
    {
        $id = (int)$id;
        if ($id <= 0) {
            return $this->respond(['status' => 'error', 'message' => 'Empleado inválido'], 400);
        }

        $tz     = new \DateTimeZone('America/Mexico_City');
        $hoy    = new \DateTime('now', $tz);
        $lunes  = (clone $hoy)->modify('monday this week');
        if ($hoy->format('N') === '1') { $lunes = clone $hoy; }
        $domingo = (clone $lunes)->modify('+6 days');

        $db   = \Config\Database::connect();
        $rows = $db->query("
            SELECT a.id, a.fecha, a.hora, a.id_status,
                   CASE WHEN a.id_status = 1 THEN 'Entrada' WHEN a.id_status = 2 THEN 'Salida' ELSE 'Otro' END AS tipo,
                   a.estado_entrada, a.minutos_retardo, a.estado_salida,
                   s.servicio AS ubicacion
            FROM asistencias a
            LEFT JOIN servicios s ON s.id = a.id_ubicacion
            WHERE a.id_empleado = ? AND a.fecha BETWEEN ? AND ?
            ORDER BY a.fecha ASC, a.hora ASC, a.id ASC
        ", [$id, $lunes->format('Y-m-d'), $domingo->format('Y-m-d')])->getResultArray();

        return $this->respond([
            'status' => 'ok',
            'desde'  => $lunes->format('Y-m-d'),
            'hasta'  => $domingo->format('Y-m-d'),
            'total'  => count($rows),
            'data'   => $rows,
        ]);
    }

    /**
     * GET /api/v1/biometrico/estado/:id?salida=0|1
     * Verifica si el empleado puede registrar entrada/salida SIN registrar nada.
     */
    public function estado(int $idEmpleado): mixed
    {
        $esSalida = (bool)($this->request->getGet('salida') ?? false);
        $model    = new EmpleadoModel();
        $db       = \Config\Database::connect();

        $ultima     = $model->ultimaAsistencia($idEmpleado);
        $lastStatus = (int)(($ultima['data'] ?? [])['id_status'] ?? 0);

        if (!$esSalida && $lastStatus === 1) {
            return $this->respond([
                'status'  => 'error',
                'message' => 'No puedes registrar doble entrada: ya tienes una entrada activa',
                'data'    => ['ultimo' => $this->resumenUltimo($ultima['data'] ?? [])],
            ], 409);
        }

        if ($esSalida && $lastStatus !== 1) {
            // Si el sistema le cerró una entrada reciente, sí tenía entrada: puede checar su salida real
            $cierre = null;
            try { $cierre = $model->cierreAutomaticoReciente($idEmpleado); } catch (\Throwable $e) { /* sin cierre */ }
            if (!$cierre) {
                $u = $ultima['data'] ?? [];
                log_message('error', 'SIN_ENTRADA estado emp=' . $idEmpleado
                    . ' ultima_id=' . ($u['id'] ?? 'null') . ' st=' . ($u['id_status'] ?? 'null')
                    . ' fecha=' . ($u['fecha'] ?? '') . ' ' . ($u['hora'] ?? ''));
                return $this->respond([
                    'status'  => 'error',
                    'message' => 'No puedes registrar salida: sin entrada previa',
                    'data'    => ['ultimo' => $this->resumenUltimo($u)],
                ], 409);
            }
        }

        // La salida ya no se bloquea por horario: si es anticipada solo se marca en el panel.

        return $this->respond(['status' => 'ok', 'message' => 'Puede registrar']);
    }
    /**
     * POST /api/v1/biometrico/qr/generar
     *
     * Genera un token QR para un empleado (válido 5 minutos).
     * Body: { id_empleado }
     */
    public function qrGenerar(): mixed
    {
        $idEmpleado = (int)($this->request->getVar('id_empleado') ?? 0);

        if ($idEmpleado <= 0) {
            return $this->respond(['status' => 'error', 'message' => 'id_empleado requerido'], 400);
        }

        $tokenModel = new TokenQrModel();
        $token      = $tokenModel->generarToken($idEmpleado);

        return $this->respond(['status' => 'ok', 'qr_token' => $token]);
    }

    /**
     * POST /api/v1/biometrico/qr/usar
     *
     * Usa un token QR para registrar asistencia (un solo uso, 5 min de vida).
     * Body: { token }
     */
    public function qrUsar(): mixed
    {
        $token = trim($this->request->getVar('token') ?? '');

        if ($token === '') {
            return $this->respond(['status' => 'error', 'message' => 'Token QR no proporcionado'], 400);
        }

        $tokenModel = new TokenQrModel();
        $result     = $tokenModel->usarToken($token);

        return $this->respond($result, $result['status'] === 'ok' ? 200 : 403);
    }

    /**
     * GET /api/v1/biometrico/registros
     * Parámetros: search, date_from, date_to, page, pageSize
     */
    public function registros(): mixed
    {
        $model    = new \App\Models\IncidenciaModel();
        $search   = trim($this->request->getVar('search')    ?? '');
        $dateFrom = trim($this->request->getVar('date_from') ?? '');
        $dateTo   = trim($this->request->getVar('date_to')   ?? '');
        $page     = (int)($this->request->getVar('page')     ?? 1);
        $pageSize = (int)($this->request->getVar('pageSize') ?? 25);
    
        $servicioId = (int)($this->request->getVar('servicio_id') ?? 0); // NUEVO
        $clienteId  = (int)($this->request->getVar('cliente_id')  ?? 0); // NUEVO
        $zonaId     = (int)($this->request->getVar('zona_id')     ?? 0); // NUEVO
    
        return $this->respond(
            $model->registrosBiometrico($search, $dateFrom, $dateTo, $page, $pageSize, $servicioId, $clienteId, $zonaId,
                \App\Libraries\AlcanceLibrary::de($this->request->jwtUser ?? null))
        );
    }


    /**
     * GET /api/v1/biometrico/sync?ubicacion_id=145
     * Devuelve empleados de una ubicación con foto para sincronización offline.
     * Ruta pública — sin JWT (el kiosko puede no tener internet al autenticarse)
     */
    public function sync(): mixed
    {
        $ubicacionId = (int)($this->request->getGet('ubicacion_id') ?? 0);

        if ($ubicacionId <= 0) {
            return $this->respond(['status' => 'error', 'message' => 'ubicacion_id requerido'], 400);
        }

        $db = \Config\Database::connect();

        // NUEVO -- rostro_enrolado + el descriptor activo (si ya se
        // enroló) se mandan junto con el empleado. Así el kiosko, al
        // sincronizar, usa el vector capturado EN VIVO durante el
        // enrolamiento en vez de derivarlo de la foto de perfil --
        // más preciso, y no tiene que descargar+procesar la foto de
        // cada empleado uno por uno.
        $empleados = $db->query("
            SELECT
                e.id,
                CONCAT(e.nombre, ' ', e.paterno, ' ', e.materno) AS nombreCompleto,
                e.curp,
                e.fotos,
                e.id_turno,
                e.acceso_biometrico,
                e.id_ubicacion_principal,
                e.rostro_enrolado,
                s.servicio AS ubicacion_nombre,
                ere.descriptor AS descriptor_servidor
            FROM empleados e
            LEFT JOIN servicios s ON e.id_ubicacion_principal = s.id
            LEFT JOIN empleado_rostro_embeddings ere
                ON ere.id_empleado = e.id AND ere.is_active = 1
            WHERE e.id_ubicacion_principal = ?
            AND e.estatus = 1
            AND e.acceso_biometrico = 1
            ORDER BY e.paterno, e.nombre
        ", [$ubicacionId])->getResultArray();

        // Vectores extra aprendidos (solo si ROSTRO_MULTI está activo)
        $ex = RostroAutoController::extrasPara(array_column($empleados, 'id'));
        foreach ($empleados as &$e) { $e['descriptores_extra'] = $ex[(int)$e['id']] ?? []; }
        unset($e);

        return $this->respond([
            'status'     => 'ok',
            'ubicacion'  => $ubicacionId,
            'total'      => count($empleados),
            'empleados'  => $empleados,
            'sync_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * GET /api/v1/biometrico/buscar-sync?query=000178
     * Busca un empleado individual para agregarlo manualmente al dispositivo.
     * Ruta pública.
     */
    public function buscarSync(): mixed
    {
        $query = trim($this->request->getGet('query') ?? '');

        if ($query === '') {
            return $this->respond(['status' => 'error', 'message' => 'Se requiere un identificador'], 400);
        }

        $db = \Config\Database::connect();

        $empleado = $db->query("
            SELECT
                e.id,
                CONCAT(e.nombre, ' ', e.paterno, ' ', e.materno) AS nombreCompleto,
                e.curp,
                e.fotos,
                e.id_turno,
                e.acceso_biometrico,
                e.id_ubicacion_principal,
                e.rostro_enrolado,
                s.servicio AS ubicacion_nombre,
                ere.descriptor AS descriptor_servidor
            FROM empleados e
            LEFT JOIN servicios s ON e.id_ubicacion_principal = s.id
            LEFT JOIN empleado_rostro_embeddings ere
                ON ere.id_empleado = e.id AND ere.is_active = 1
            WHERE e.estatus = 1
            AND e.acceso_biometrico = 1
            AND (
                e.curp = ?
                OR LPAD(e.id, 6, '0') = ?
            )
            LIMIT 1
        ", [$query, $query])->getRowArray();

        if (!$empleado) {
            return $this->respond(['status' => 'error', 'message' => 'Empleado no encontrado'], 404);
        }

        $empleado['descriptores_extra'] = RostroAutoController::extrasPara([$empleado['id']])[(int)$empleado['id']] ?? [];

        return $this->respond(['status' => 'ok', 'data' => $empleado]);
    }


    /**
     * GET /api/v1/biometrico/ubicacion-cercana?lat=19.4&lon=-99.1
     */
    public function ubicacionCercana(): mixed
    {
        $lat = (float)($this->request->getGet('lat') ?? 0);
        $lon = (float)($this->request->getGet('lon') ?? 0);

        if (!$lat || !$lon) {
            return $this->respond(['status' => 'error', 'message' => 'lat y lon requeridos'], 400);
        }

        $model    = new EmpleadoModel();
        $servicio = $model->servicioMasCercano($lat, $lon, 5000); // 5km radio

        if (!$servicio || !isset($servicio['data']['id'])) {
            return $this->respond(['status' => 'error', 'message' => 'No se encontró ubicación cercana'], 404);
        }

        return $this->respond([
            'status' => 'ok',
            'data'   => [
                'id'     => $servicio['data']['id'],
                'nombre' => $servicio['data']['servicio'] ?? 'Ubicación encontrada',
                'lat'    => $servicio['data']['lat'] ?? null,
                'lon'    => $servicio['data']['lon'] ?? null,
            ]
        ]);
    }


    /**
     * GET /api/v1/biometrico/ubicaciones-buscar?q=texto
     *
     * NUEVO -- para el kiosko: antes había que teclear el ID de ubicación
     * a mano en "Configuración del Dispositivo". Ahora se busca por
     * NOMBRE y el kiosko muestra una lista para elegir.
     *
     * Se limpia el nombre con TRIM/REPLACE antes de comparar -- varios
     * registros de `servicios` traen espacios dobles (mismo problema que
     * ya se encontró en el buscador de "Registros"), y sin esto la
     * búsqueda por nombre fallaría igual.
     */
    public function ubicacionesBuscar(): mixed
    {
        $q = trim((string)($this->request->getGet('q') ?? ''));
        if (mb_strlen($q) < 2) {
            return $this->respond(['status' => 'ok', 'data' => []]);
        }

        $db = \Config\Database::connect();

        $nombreLimpio = "REPLACE(REPLACE(REPLACE(TRIM(s.servicio), '  ', ' '), '  ', ' '), '  ', ' ')";

        $rows = $db->table('servicios s')
            ->select("s.id, {$nombreLimpio} AS nombre")
            ->where('s.estatus', 1)
            ->like($nombreLimpio, preg_replace('/\s+/', ' ', $q))
            ->orderBy('s.servicio', 'ASC')
            ->limit(20)
            ->get()
            ->getResultArray();

        return $this->respond([
            'status' => 'ok',
            'data'   => $rows,
        ]);
    }


    /**
     * POST /api/v1/biometrico/enrolar
     * Body: { id_empleado, descriptor_guardar: [128 floats], descriptor_verificar: [128 floats], id_capturista? }
     *
     * Enrolamiento facial estilo Cheil -- 2 capturas en vivo, no la foto
     * de perfil:
     *   1) descriptor_guardar    -- primera captura, la que se guarda.
     *   2) descriptor_verificar  -- segunda captura inmediata, solo para
     *      confirmar que salió una captura de buena calidad de la MISMA
     *      persona (evita enrolar con un vector corrupto/borroso).
     *
     * Si la distancia euclidiana entre ambas es aceptable, se marca
     * como activo el nuevo embedding (el viejo, si había, se desactiva
     * pero no se borra -- queda de historial) y se prende
     * empleados.rostro_enrolado.
     */
    public function enrolar(): mixed
    {
        $idEmpleado = (int)($this->request->getVar('id_empleado') ?? 0);
        $descGuardar    = $this->request->getVar('descriptor_guardar');
        $descVerificar  = $this->request->getVar('descriptor_verificar');
        $descFinal      = $this->request->getVar('descriptor_final'); // opcional: promedio de las capturas
        $idCapturista   = (int)($this->request->getVar('id_capturista') ?? 0) ?: null;

        if ($idEmpleado <= 0) {
            return $this->respond(['status' => 'error', 'message' => 'id_empleado requerido'], 400);
        }

        // Body puede llegar como JSON (array ya decodificado) o como
        // string JSON si vino por form-urlencoded -- se normaliza.
        $descGuardar   = is_string($descGuardar)   ? json_decode($descGuardar, true)   : $descGuardar;
        $descVerificar = is_string($descVerificar) ? json_decode($descVerificar, true) : $descVerificar;

        if (!is_array($descGuardar) || !is_array($descVerificar)
            || count($descGuardar) !== 128 || count($descVerificar) !== 128) {
            return $this->respond([
                'status'  => 'error',
                'message' => 'Se requieren descriptor_guardar y descriptor_verificar, cada uno con 128 valores',
            ], 422);
        }

        // Descriptor que se guarda: el promedio de las capturas si viene y es válido
        $descFinal = is_string($descFinal) ? json_decode($descFinal, true) : $descFinal;
        $descAGuardar = (is_array($descFinal) && count($descFinal) === 128) ? $descFinal : $descGuardar;

        $db = \Config\Database::connect();

        $empleado = $db->table('empleados')->where('id', $idEmpleado)->where('estatus', 1)->get()->getRowArray();
        if (!$empleado) {
            return $this->respond(['status' => 'error', 'message' => 'Empleado no encontrado'], 404);
        }

        // Quien ya tiene rostro enrolado no puede volver a enrolarse desde el kiosko (no se pisa el rostro de nadie).
        // Para repetirlo, Recursos Humanos restablece el enrolamiento desde el panel.
        $yaEnrolado = $db->table('empleado_rostro_embeddings')
            ->where('id_empleado', $idEmpleado)->where('is_active', 1)->countAllResults();
        if ($yaEnrolado > 0) {
            AuditLibrary::log($idCapturista ?? 0, 'ENROLAMIENTO_RECHAZADO_YA_ENROLADO', 'empleados', (string)$idEmpleado,
                "Intento de enrolar de nuevo al empleado {$idEmpleado}, que ya tiene rostro enrolado");
            return $this->respond([
                'status'  => 'error',
                'code'    => 'ya_enrolado',
                'message' => 'Este empleado ya tiene su rostro enrolado. Para volver a enrolarlo, Recursos Humanos debe restablecer su enrolamiento desde el panel.',
            ], 409);
        }

        // Distancia euclidiana entre las 2 capturas -- mismo cálculo que
        // hace face-api.js del lado del cliente (tensorflow.service.ts).
        $distancia = 0.0;
        for ($i = 0; $i < 128; $i++) {
            $diff = ((float)$descGuardar[$i]) - ((float)$descVerificar[$i]);
            $distancia += $diff * $diff;
        }
        $distancia = sqrt($distancia);

        // Mismo umbral que ya usa el front (tensorflow.service.ts ->
        // UMBRAL_DISTANCIA / comparar(), score>=0.79 equivale a esta
        // distancia). Si las 2 capturas del enrolamiento no se parecen
        // ni entre ellas, algo salió mal (movimiento, mala luz, etc.)
        // y no se guarda.
        $UMBRAL = 0.5; // antes 0.376: demasiado estricto para 2 capturas seguidas del mismo rostro

        if ($distancia > $UMBRAL) {
            return $this->respond([
                'status'    => 'error',
                'message'   => 'Las dos capturas no coinciden lo suficiente, intenta de nuevo con mejor luz y sin moverte',
                'distancia' => round($distancia, 6),
            ], 422);
        }

        // (Ya no se rechaza un rostro parecido al de otro empleado: lo protege la prueba de vida en la app
        //  y RH puede revisar enrolamientos en el panel. Se quitó porque bloqueaba enrolamientos legítimos.)

        $db->transStart();

        $db->table('empleado_rostro_embeddings')
            ->where('id_empleado', $idEmpleado)
            ->where('is_active', 1)
            ->update(['is_active' => 0]);
        RostroAutoController::borrarExtras((int)$idEmpleado);

        $db->table('empleado_rostro_embeddings')->insert([
            'id_empleado'            => $idEmpleado,
            'descriptor'             => json_encode(array_values($descAGuardar)),
            'distancia_verificacion' => round($distancia, 6),
            'is_active'              => 1,
            'id_capturista'          => $idCapturista,
            'created_at'             => date('Y-m-d H:i:s'),
        ]);

        \App\Libraries\RostroOrigenLibrary::app($db, (int)$idEmpleado);   // origen: app (o ambos si ya venía del biométrico)

        $db->transComplete();

        if (!$db->transStatus()) {
            return $this->respond(['status' => 'error', 'message' => 'Error al guardar el enrolamiento'], 500);
        }

        AuditLibrary::log($idCapturista ?? 0, 'ENROLAMIENTO_FACIAL', 'empleados', (string)$idEmpleado,
            "Enrolamiento facial de empleado {$idEmpleado} -- distancia entre capturas: " . round($distancia, 6));

        return $this->respond([
            'status'    => 'ok',
            'message'   => 'Rostro enrolado correctamente',
            'distancia' => round($distancia, 6),
        ]);
    }


    public function exportarXlsx(): mixed
    {
    @set_time_limit(300);
    @ini_set('memory_limit', '512M');

    $search     = trim($this->request->getGet('search')      ?? '');
    $dateFrom   = trim($this->request->getGet('date_from')   ?? '');
    $dateTo     = trim($this->request->getGet('date_to')     ?? '');
    $servicioId = (int)($this->request->getGet('servicio_id') ?? 0);
    $clienteId  = (int)($this->request->getGet('cliente_id')  ?? 0);
    $zonaId     = (int)($this->request->getGet('zona_id')     ?? 0); // NUEVO

    $db = \Config\Database::connect();

    $where  = [];
    $params = [];

    if ($search !== '') {
        $where[] = "(
            CONCAT(e.nombre, ' ', e.paterno, ' ', e.materno) LIKE ?
            OR CONCAT(cap.nombre, ' ', cap.paterno, ' ', cap.materno) LIKE ?
            OR s.servicio LIKE ?
            OR e.curp LIKE ?
        )";
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like);
    }
    if ($dateFrom !== '') { $where[] = 'a.fecha >= ?'; $params[] = $dateFrom; }
    if ($dateTo   !== '') { $where[] = 'a.fecha <= ?'; $params[] = $dateTo; }
    if ($servicioId > 0)  { $where[] = 's.id = ?';        $params[] = $servicioId; }
    if ($clienteId  > 0)  { $where[] = 's.id_cliente = ?'; $params[] = $clienteId; }
    if ($zonaId     > 0)  { $where[] = 's.id_zona = ?';    $params[] = $zonaId; } // NUEVO
    if ($cond = \App\Libraries\AlcanceLibrary::condicion(\App\Libraries\AlcanceLibrary::de($this->request->jwtUser ?? null), 's')) { $where[] = $cond; }

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $rows = $db->query("
        SELECT
            a.fecha, a.hora, a.id_status,
            CASE
                WHEN a.id_status = 1 THEN 'Entrada'
                WHEN a.id_status = 2 THEN 'Salida'
                ELSE 'Pendiente'
            END AS estado,
            a.estado_entrada, a.estado_salida, a.minutos_retardo,
            a.latitud, a.longitud,
            e.curp,
            CONCAT(e.nombre, ' ', e.paterno, ' ', e.materno) AS empleado,
            CONCAT(cap.nombre, ' ', cap.paterno, ' ', cap.materno) AS capturista,
            s.servicio      AS servicio_nombre,
            cli.nombre_corto AS cliente_nombre,
            emp.empresa      AS empresa_nombre,
            zon.zona         AS zona_nombre
        FROM asistencias a
        LEFT JOIN empleados e   ON e.id = a.id_empleado
        LEFT JOIN empleados cap ON cap.id = a.id_capturista
        LEFT JOIN servicios s   ON s.id = a.id_ubicacion
        LEFT JOIN clientes cli  ON cli.id = s.id_cliente
        LEFT JOIN empresas emp  ON emp.id = s.id_empresa
        LEFT JOIN zonas zon     ON zon.id = s.id_zona
        {$whereSql}
        ORDER BY a.fecha DESC, a.hora DESC
    ", $params)->getResultArray();

    if (empty($rows)) {
        return $this->respond(['status' => 'error', 'message' => 'No hay registros con esos filtros'], 422);
    }

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Asistencias biometrico');

    $headers = [
        'Empleado', 'CURP', 'Fecha', 'Hora', 'Estado',
        'Estado entrada', 'Minutos retardo', 'Estado salida',
        'Servicio', 'Cliente', 'Empresa', 'Zona', 'Capturista',
        'Latitud', 'Longitud', 'Google Maps',
    ];
    $sheet->fromArray($headers, null, 'A1');
    $ultimaCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers));
    $sheet->getStyle("A1:{$ultimaCol}1")->getFont()->setBold(true);

    $rowNum = 2;
    foreach ($rows as $r) {
        $mapsUrl = ($r['latitud'] && $r['longitud'])
            ? "https://www.google.com/maps?q={$r['latitud']},{$r['longitud']}"
            : '';

        $sheet->fromArray([
            trim($r['empleado'] ?? ''),
            $r['curp'] ?? '',
            $r['fecha'] ?? '',
            $r['hora'] ?? '',
            $r['estado'] ?? '',
            $r['estado_entrada'] ?? '',
            (int)($r['minutos_retardo'] ?? 0),
            $r['estado_salida'] ?? '',
            $r['servicio_nombre'] ?? '',
            $r['cliente_nombre'] ?? '',
            $r['empresa_nombre'] ?? '',
            $r['zona_nombre'] ?? '',
            trim($r['capturista'] ?? '') ?: '—',
            $r['latitud'] ?? '',
            $r['longitud'] ?? '',
            $mapsUrl,
        ], null, 'A' . $rowNum);
        $rowNum++;
    }

    $colIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestColumn());
    for ($c = 1; $c <= $colIndex; $c++) {
        $sheet->getColumnDimensionByColumn($c)->setAutoSize(true);
    }

    $nombreArchivo = 'asistencias_biometrico_' . date('Ymd_His') . '.xlsx';
    $tmpPath = WRITEPATH . 'uploads/' . $nombreArchivo;

    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save($tmpPath);

    $content = file_get_contents($tmpPath);
    @unlink($tmpPath);

    return $this->response
        ->setHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->setHeader('Content-Disposition', 'attachment; filename="' . $nombreArchivo . '"')
        ->setBody($content);
    }

    public function show($id = null): mixed
    {
        $model = new NominaFatigaModel();
        $nomina = $model->find((int)$id);
        if (!$nomina) {
            return $this->respond(['status' => 'error', 'message' => 'Nómina no encontrada'], 404);
        }

        $db = \Config\Database::connect();

        $detalle = $db->query("
            SELECT
                nfd.*,
                nc.archivo_original AS archivo_origen,
                nc.etiqueta          AS etiqueta_carga,
                nc.created_by         AS subido_por_id,
                NULLIF(TRIM(CONCAT(u.nombre, ' ', u.paterno, ' ', u.materno)), '') AS subido_por
            FROM nomina_fatiga_detalle nfd
            LEFT JOIN nomina_fatiga_cargas nc ON nc.id = nfd.id_carga
            LEFT JOIN usuario u               ON u.id = nc.created_by
            WHERE nfd.id_nomina = ?
            ORDER BY nfd.nombre_excel ASC
        ", [(int)$id])->getResultArray();

        // NUEVO -- lista de cargas del lote, con quién subió cada una. Antes
        // no venía nada de esto en show(), por eso los pills de "cargas ya
        // incluidas" del modal nunca tenían datos.
        $cargas = $db->query("
            SELECT
                nc.*,
                NULLIF(TRIM(CONCAT(u.nombre, ' ', u.paterno, ' ', u.materno)), '') AS subido_por
            FROM nomina_fatiga_cargas nc
            LEFT JOIN usuario u ON u.id = nc.created_by
            WHERE nc.id_nomina = ?
            ORDER BY nc.created_at ASC
        ", [(int)$id])->getResultArray();

        $nomina['cargas'] = $cargas;

        return $this->respond(['status' => 'ok', 'data' => ['nomina' => $nomina, 'detalle' => $detalle]]);
    }
}
