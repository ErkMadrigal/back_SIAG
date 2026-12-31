<?php

namespace App\Libraries;

/**
 * Envío de checadas (app + biométrico) al webhook de Grupo SS:
 *   POST {GSS_API_URL}/api/external/v1/webhooks/check-ins   header X-Api-Key = GSS_CHECADAS_KEY
 *
 * Flujo (lo corre un cron cada 5 min):
 *   1) encolar(): copia a checadas_gss_cola las checadas nuevas (asistencias de la app, sin cierres del sistema,
 *      y marcaciones del biométrico) desde GSS_CHECADAS_DESDE.
 *   2) enviar(): manda lotes de hasta 500. 200 => cada checada aceptada/duplicada queda 'enviada'; las que vienen en
 *      rejected quedan 'rechazada' con su errorCode (no se reintentan). 429/503/500/sin respuesta => reintento con
 *      Retry-After o 1, 5, 15, 60 min. 400/401/403/413 => se detiene y se reporta (no se reintenta igual).
 *   La sede/punto salen de servicios.gss_site_id / gss_point_id (ver mapearSedes()). Sin sede => 'sin_sede' y se
 *   reintenta solo cuando el servicio ya tiene su id.
 */
class ChecadasGssLibrary
{
    private const TZ = 'America/Mexico_City';

    private static function cfg(): array
    {
        return [
            'url'   => rtrim((string)env('GSS_API_URL', ''), '/'),
            'key'   => (string)env('GSS_CHECADAS_KEY', ''),
            // Llave de la API de coordenadas/sedes (distinta de la de checadas). Si no se define, se usa la de checadas.
            'key_coord' => (string)(env('GSS_COORDENADAS_KEY', '') ?: env('GSS_CHECADAS_KEY', '')),
            'desde' => (string)env('GSS_CHECADAS_DESDE', ''),
        ];
    }

    public static function configurado(): bool
    {
        $c = self::cfg();
        // GSS_CHECADAS_DESDE: "2026-11-30" (desde las 00:00) o "2026-11-30 20:08:49" (desde esa hora)
        return $c['url'] !== '' && $c['key'] !== '' && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $c['desde']) === 1;
    }

    /** Corrida completa. @return array resumen */
    public static function correr(): array
    {
        if (!self::configurado()) {
            return ['ok' => false, 'mensaje' => 'Falta GSS_API_URL, GSS_CHECADAS_KEY o GSS_CHECADAS_DESDE (AAAA-MM-DD) en el .env: envío apagado'];
        }
        $db = \Config\Database::connect();
        $nuevas = self::encolar($db);
        $asip   = ['entradas' => 0, 'salidas' => 0];
        try { if (!self::modoDiario()) $asip = self::consolidarAsipona($db); }
        catch (\Throwable $e) { log_message('error', 'GSS consolidar ASIPONA: ' . $e->getMessage()); }
        $env    = self::enviar($db);
        try { $env['fotos_completadas'] = self::completarFotos($db); }
        catch (\Throwable $e) { log_message('error', 'GSS completar fotos: ' . $e->getMessage()); }
        return ['ok' => $env['ok'], 'encoladas' => $nuevas, 'asipona_entradas' => $asip['entradas'], 'asipona_salidas' => $asip['salidas']] + $env;
    }

    /** Cliente cuyas checadas se mandan a Grupo SS (GSS_CLIENTE_ID en el .env, p. ej. 31 = ASIPONA). 0 = todos los clientes. */
    private static function clienteGss(): int
    {
        return max(0, (int)env('GSS_CLIENTE_ID', 0));
    }

    /** Zonas que, además del cliente de GSS_CLIENTE_ID, también se mandan a Grupo SS (GSS_ZONAS_ENVIO="1,2,3,4" en el .env: MEXIBUS). */
    private static function zonasEnvio(): array
    {
        $z = array_map('intval', preg_split('/[\s,;]+/', (string)env('GSS_ZONAS_ENVIO', ''), -1, PREG_SPLIT_NO_EMPTY));
        return array_values(array_unique(array_filter($z, fn($x) => $x > 0)));
    }

    /** Condición SQL "el servicio de $col está en una de las zonas de GSS_ZONAS_ENVIO" ('' si no hay zonas definidas). */
    private static function sqlZonasEnvio(string $col): string
    {
        $z = self::zonasEnvio();
        return $z ? "{$col} IN (SELECT id FROM servicios WHERE id_zona IN (" . implode(',', $z) . '))' : '';
    }

    /* ───────────────────────── 1) ENCOLAR ───────────────────────── */

    public static function encolar($db): int
    {
        $desdeCfg = self::cfg()['desde'];
        $desde    = substr($desdeCfg, 0, 10);                                   // fecha (usa el índice)
        $desdeDT  = strlen($desdeCfg) > 10 ? (strlen($desdeCfg) === 16 ? $desdeCfg . ':00' : $desdeCfg) : $desde . ' 00:00:00';   // fecha y hora exactas
        $n = 0;

        // App: entradas (1) y salidas (2) reales; los cierres automáticos del sistema NO son checadas
        $cur = (int)($db->query("SELECT COALESCE(MAX(id_origen),0) m FROM checadas_gss_cola WHERE origen='app'")->getRow()->m ?? 0);
        $filtroSistema = $db->fieldExists('origen', 'asistencias') ? "AND (a.origen IS NULL OR a.origen <> 'sistema')" : '';
        $retardo = $db->fieldExists('minutos_retardo', 'asistencias') ? 'a.minutos_retardo' : '0';
        $cli = self::clienteGss();
        $zApp = self::sqlZonasEnvio('a.id_ubicacion'); $zBio = self::sqlZonasEnvio('e.id_ubicacion_principal');
        $filtroCliApp = $cli ? "AND (a.id_empleado IN (SELECT id FROM empleados WHERE id_cliente = {$cli})" . ($zApp ? " OR {$zApp}" : '') . ')' : '';
        $filtroCliBio = $cli ? "AND (b.id_empleado IS NULL OR e.id_cliente = {$cli}" . ($zBio ? " OR {$zBio}" : '') . ')' : '';
        $rows = $db->query("
            SELECT a.id, a.id_empleado, a.id_ubicacion, a.fecha, a.hora, a.id_status, a.latitud, a.longitud, {$retardo} AS retardo
            FROM asistencias a
            WHERE a.id > ? AND a.fecha >= ? AND CONCAT(a.fecha,' ',a.hora) >= ? AND a.id_status IN (1,2) {$filtroSistema} {$filtroCliApp}
            ORDER BY a.id LIMIT 3000", [$cur, $desde, $desdeDT])->getResultArray();
        foreach ($rows as $r) {
            $tipo = (int)$r['id_status'] === 1 ? 'ENTRADA' : 'SALIDA';
            $db->query("INSERT IGNORE INTO checadas_gss_cola
                (origen,id_origen,id_empleado,id_ubicacion,fecha,hora,tipo,late_min,latitud,longitud)
                VALUES ('app',?,?,?,?,?,?,?,?,?)",
                [(int)$r['id'], (int)$r['id_empleado'], $r['id_ubicacion'] ?: null, $r['fecha'], $r['hora'], $tipo,
                 $tipo === 'ENTRADA' ? max(0, (int)$r['retardo']) : 0,
                 is_numeric($r['latitud']) ? $r['latitud'] : null, is_numeric($r['longitud']) ? $r['longitud'] : null]);
            $n += $db->affectedRows() > 0 ? 1 : 0;
        }

        // Biométrico: el equipo no distingue entrada/salida; se alterna según si ya hay una entrada abierta del turno
        $cur = (int)($db->query("SELECT COALESCE(MAX(id_origen),0) m FROM checadas_gss_cola WHERE origen='bio'")->getRow()->m ?? 0);
        $rows = $db->query("
            SELECT b.id, b.id_empleado, b.fecha, b.hora, e.id_turno, e.id_ubicacion_principal AS ubic
            FROM biometrico_logs b LEFT JOIN empleados e ON e.id = b.id_empleado
            WHERE b.id > ? AND b.fecha >= ? AND CONCAT(b.fecha,' ',b.hora) >= ? {$filtroCliBio}
            ORDER BY b.id LIMIT 3000", [$cur, $desde, $desdeDT])->getResultArray();
        foreach ($rows as $r) {
            if (!$r['id_empleado']) {
                $db->query("INSERT IGNORE INTO checadas_gss_cola (origen,id_origen,fecha,hora,tipo,estado,ultimo_error)
                            VALUES ('bio',?,?,?,'ENTRADA','omitida','Marcación sin empleado ligado (id_biometrico)')",
                           [(int)$r['id'], $r['fecha'], $r['hora']]);
                continue;
            }
            // Modo diario: ninguna marcación del biométrico se manda al momento; las manda el cron diario por sesiones
            if (self::modoDiario()) {
                $db->query("INSERT IGNORE INTO checadas_gss_cola (origen,id_origen,id_empleado,id_ubicacion,fecha,hora,tipo,estado,ultimo_error,late_min)
                            VALUES ('bio',?,?,?,?,?,'ENTRADA','omitida','Se envía en la consolidación diaria',0)",
                           [(int)$r['id'], (int)$r['id_empleado'], $r['ubic'] ?: null, $r['fecha'], $r['hora']]);
                continue;
            }
            // ASIPONA: las marcaciones no se mandan una por una. Quedan 'omitida' y la consolidación por turno
            // (consolidarAsipona) pasa a pendiente solo la PRIMERA del turno (ENTRADA) y la ÚLTIMA (SALIDA).
            // Se registra siempre la fila para que el cursor de encolado avance igual que con los demás empleados.
            if (self::esAsipona($db, (int)$r['id_empleado'])) {
                $db->query("INSERT IGNORE INTO checadas_gss_cola (origen,id_origen,id_empleado,id_ubicacion,fecha,hora,tipo,estado,ultimo_error,late_min)
                            VALUES ('bio',?,?,?,?,?,'ENTRADA','omitida','ASIPONA: se envía en la consolidación por turno',0)",
                           [(int)$r['id'], (int)$r['id_empleado'], $r['ubic'] ?: null, $r['fecha'], $r['hora']]);
                continue;
            }
            $tipo = self::tipoBio($db, (int)$r['id_empleado'], $r['fecha'], $r['hora'], (int)($r['id_turno'] ?? 0));
            $db->query("INSERT IGNORE INTO checadas_gss_cola
                (origen,id_origen,id_empleado,id_ubicacion,fecha,hora,tipo,late_min)
                VALUES ('bio',?,?,?,?,?,?,0)",
                [(int)$r['id'], (int)$r['id_empleado'], $r['ubic'] ?: null, $r['fecha'], $r['hora'], $tipo]);
            $n += $db->affectedRows() > 0 ? 1 : 0;
        }
        return $n;
    }

    /* ─────────────── ASIPONA: entrada/salida por turno ─────────────── */

    /** Inicio de cada turno en minutos del día: Mañana 06:00, Tarde 14:00, Noche 22:00 (8 h cada uno). */
    private const ASIPONA_INICIOS = [360, 840, 1320];
    private const ASIPONA_DURACION_MIN = 480;
    private static array $cacheAsipona = [];

    /** ¿El empleado es de una zona ASIPONA? (por la zona de su servicio principal). */
    private static function esAsipona($db, int $idEmp): bool
    {
        if (!isset(self::$cacheAsipona[$idEmp])) {
            try {
                $r = $db->query("SELECT 1 FROM empleados e
                                 JOIN servicios s ON s.id = e.id_ubicacion_principal
                                 JOIN zonas z ON z.id = s.id_zona
                                 WHERE e.id = ? AND z.zona LIKE '%ASIPONA%' LIMIT 1", [$idEmp])->getRowArray();
                self::$cacheAsipona[$idEmp] = (bool)$r;
            } catch (\Throwable $e) { self::$cacheAsipona[$idEmp] = false; }
        }
        return self::$cacheAsipona[$idEmp];
    }

    /** Minutos de espera después del inicio/fin del turno antes de mandar la entrada/salida (el "evento" de las 7:00, 15:00, 23:00). */
    private const ASIPONA_ESPERA_MIN = 60;

    /** Pasa una marcación 'omitida' de la cola a pendiente con su tipo. Devuelve true si quedó lista para enviarse. */
    private static function promoverMarca($db, array $m, string $tipo, int $late): bool
    {
        $db->query("UPDATE checadas_gss_cola SET estado='pendiente', tipo=?, late_min=?, ultimo_error=NULL, proximo_intento=NULL
                    WHERE origen='bio' AND id_origen=? AND estado='omitida'", [$tipo, $late, (int)$m['id']]);
        if ($db->affectedRows() > 0) return true;
        $ya = $db->query("SELECT 1 FROM checadas_gss_cola WHERE origen='bio' AND id_origen=? LIMIT 1", [(int)$m['id']])->getRowArray();
        if ($ya) return false;   // ya estaba como pendiente/enviada: no se repite
        $ub = $db->query('SELECT id_ubicacion_principal u FROM empleados WHERE id = ?', [(int)$m['id_empleado']])->getRowArray();
        $db->query("INSERT IGNORE INTO checadas_gss_cola (origen,id_origen,id_empleado,id_ubicacion,fecha,hora,tipo,late_min)
                    VALUES ('bio',?,?,?,?,?,?,?)",
                   [(int)$m['id'], (int)$m['id_empleado'], ($ub['u'] ?? null) ?: null, $m['fecha'], $m['hora'], $tipo, $late]);
        return $db->affectedRows() > 0;
    }

    /**
     * ASIPONA: consolidación por turno (Mañana 6-14, Tarde 14-22, Noche 22-6). La corre el cron cada 5 min y es idempotente.
     *  - ENTRADA: pasadas ASIPONA_ESPERA_MIN (1 h) del inicio del turno, la PRIMERA marcación de cada empleado en la ventana de
     *    entrada (1 h 30 antes a 2 h después del inicio), con los minutos de retardo. Quien llega después se manda en el siguiente ciclo.
     *  - SALIDA: pasada 1 h del fin del turno, la ÚLTIMA marcación en la ventana de salida (1 h antes a 3 h después del fin) de
     *    cada empleado que tiene entrada abierta en ese turno.
     *  - Las demás marcaciones (cada puerta que cruza) no se mandan. Las salidas se procesan antes que las entradas del turno siguiente,
     *    y quien acaba de salir no cuenta como entrada del turno que empieza.
     * @return array{entradas:int,salidas:int}
     */
    public static function consolidarAsipona($db, ?\DateTime $ahora = null): array
    {
        $tz  = new \DateTimeZone(self::TZ);
        $now = $ahora ?: new \DateTime('now', $tz);
        $F   = 'Y-m-d H:i:s';
        $out = ['entradas' => 0, 'salidas' => 0];

        $turnos = [];
        foreach ([-1, 0] as $d) {
            foreach (self::ASIPONA_INICIOS as $s) {
                $t = new \DateTime($now->format('Y-m-d') . ' 00:00:00', $tz);
                $turnos[] = $t->modify(sprintf('%+d day', $d))->modify("+{$s} minutes");
            }
        }
        usort($turnos, fn($a, $b) => $a <=> $b);

        foreach ($turnos as $ini) {
            $fin = (clone $ini)->modify('+' . self::ASIPONA_DURACION_MIN . ' minutes');
            $eA  = (clone $ini)->modify('-90 minutes')->format($F);
            $eB  = (clone $ini)->modify('+120 minutes')->format($F);

            // ── SALIDAS ──
            if ($now >= (clone $fin)->modify('+' . self::ASIPONA_ESPERA_MIN . ' minutes')) {
                $xA = (clone $fin)->modify('-60 minutes')->format($F);
                $xB = min((clone $fin)->modify('+180 minutes'), $now)->format($F);
                $abiertas = $db->query("SELECT DISTINCT q.id_empleado FROM checadas_gss_cola q
                    WHERE q.tipo = 'ENTRADA' AND q.estado <> 'omitida' AND q.id_empleado IS NOT NULL
                      AND CONCAT(q.fecha,' ',q.hora) BETWEEN ? AND ?
                      AND NOT EXISTS (SELECT 1 FROM checadas_gss_cola n WHERE n.id_empleado = q.id_empleado AND n.estado <> 'omitida'
                                      AND CONCAT(n.fecha,' ',n.hora) > CONCAT(q.fecha,' ',q.hora))", [$eA, $eB])->getResultArray();
                foreach ($abiertas as $a) {
                    $idEmp = (int)$a['id_empleado'];
                    if (!self::esAsipona($db, $idEmp)) continue;
                    $m = $db->query("SELECT id, id_empleado, fecha, hora FROM biometrico_logs
                                     WHERE id_empleado = ? AND CONCAT(fecha,' ',hora) BETWEEN ? AND ?
                                     ORDER BY fecha DESC, hora DESC, id DESC LIMIT 1", [$idEmp, $xA, $xB])->getRowArray();
                    if ($m && self::promoverMarca($db, $m, 'SALIDA', 0)) $out['salidas']++;
                }
            }

            // ── ENTRADAS ──
            if ($now >= (clone $ini)->modify('+' . self::ASIPONA_ESPERA_MIN . ' minutes')) {
                $eBx = min(new \DateTime($eB, $tz), $now)->format($F);
                $marcas = $db->query("SELECT b.id, b.id_empleado, b.fecha, b.hora FROM biometrico_logs b
                    JOIN empleados e ON e.id = b.id_empleado
                    JOIN servicios s ON s.id = e.id_ubicacion_principal
                    JOIN zonas z ON z.id = s.id_zona
                    WHERE z.zona LIKE '%ASIPONA%' AND CONCAT(b.fecha,' ',b.hora) BETWEEN ? AND ?
                    ORDER BY b.id_empleado, b.fecha, b.hora, b.id", [$eA, $eBx])->getResultArray();
                $vistos = [];
                foreach ($marcas as $m) {
                    $idEmp = (int)$m['id_empleado'];
                    if (isset($vistos[$idEmp])) continue;   // solo la primera de cada empleado
                    $vistos[$idEmp] = true;
                    // Ya tiene entrada/salida desde el inicio de esta ventana (ya se mandó, o acaba de salir del turno anterior)
                    $ya = $db->query("SELECT 1 FROM checadas_gss_cola WHERE id_empleado = ? AND estado <> 'omitida'
                                      AND CONCAT(fecha,' ',hora) >= ? LIMIT 1", [$idEmp, $eA])->getRowArray();
                    if ($ya) continue;
                    $t0   = new \DateTime($m['fecha'] . ' ' . $m['hora'], $tz);
                    $late = max(0, (int)floor(($t0->getTimestamp() - $ini->getTimestamp()) / 60));
                    if (self::promoverMarca($db, $m, 'ENTRADA', $late)) $out['entradas']++;
                }
            }
        }
        return $out;
    }

    /* ─────────────── Modo DIARIO: sesiones de trabajo del biométrico ─────────────── */

    /** GSS_BIO_MODO=diario: las marcaciones del biométrico no se mandan al momento; las manda el cron diario por sesiones. */
    public static function modoDiario(): bool
    {
        return strtolower(trim((string)env('GSS_BIO_MODO', 'turnos'))) === 'diario';
    }

    /** Retardo en minutos si la marcación cae en la ventana de entrada de un turno ASIPONA (6, 14 o 22 h); si no, 0. */
    private static function retardoAsipona(\DateTime $t): int
    {
        $tz = new \DateTimeZone(self::TZ);
        foreach ([-1, 0, 1] as $d) {
            foreach (self::ASIPONA_INICIOS as $s) {
                $ini = new \DateTime($t->format('Y-m-d') . ' 00:00:00', $tz);
                $ini->modify(sprintf('%+d day', $d))->modify("+{$s} minutes");
                $a = (clone $ini)->modify('-90 minutes'); $b = (clone $ini)->modify('+120 minutes');
                if ($t >= $a && $t <= $b) return max(0, (int)floor(($t->getTimestamp() - $ini->getTimestamp()) / 60));
            }
        }
        return 0;
    }

    /**
     * Consolidación diaria: agrupa las marcaciones de cada empleado en SESIONES (una sesión nueva empieza cuando pasan más de
     * $gapH horas sin checar). En cada sesión CERRADA (ya pasaron $gapH h desde su última marcación) la primera es la ENTRADA y la
     * última la SALIDA (solo si hay al menos 30 min entre las dos; con una sola marcación va solo la ENTRADA).
     * Las sesiones que ya tienen algo enviado en ese rango se omiten (no se duplica). Desde GSS_BIO_DIARIO_DESDE (AAAA-MM-DD) o 2 días atrás.
     * @return array{sesiones:int,abiertas:int,ya_enviadas:int,entradas:int,salidas:int}
     */
    public static function consolidarDiario($db, ?\DateTime $ahora = null, float $gapH = 12.0, ?float $cierreH = null, ?string $desdeParam = null): array
    {
        $tz  = new \DateTimeZone(self::TZ);
        $now = $ahora ?: new \DateTime('now', $tz);
        $F   = 'Y-m-d H:i:s';
        $out = ['sesiones' => 0, 'abiertas' => 0, 'ya_enviadas' => 0, 'entradas' => 0, 'salidas' => 0];

        $desdeEnv = ($desdeParam !== null && $desdeParam !== '') ? $desdeParam : trim((string)env('GSS_BIO_DIARIO_DESDE', ''));
        $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $desdeEnv) ? $desdeEnv : (clone $now)->modify('-2 days')->format('Y-m-d');
        $cli = self::clienteGss();
        $filtroCli = $cli ? "AND id_empleado IN (SELECT id FROM empleados WHERE id_cliente = {$cli})" : '';
        $rows = $db->query("SELECT id, id_empleado, fecha, hora FROM biometrico_logs
                            WHERE id_empleado IS NOT NULL AND fecha >= ? AND CONCAT(fecha,' ',hora) <= ? {$filtroCli}
                            ORDER BY id_empleado, fecha, hora, id", [$desde, $now->format($F)])->getResultArray();

        $sesiones = []; $ses = null; $gap = $gapH * 3600;
        foreach ($rows as $r) {
            $ts = (new \DateTime($r['fecha'] . ' ' . $r['hora'], $tz))->getTimestamp();
            if ($ses && (int)$ses['last']['id_empleado'] === (int)$r['id_empleado'] && ($ts - $ses['last_ts']) <= $gap) {
                $ses['last'] = $r; $ses['last_ts'] = $ts;
            } else {
                if ($ses) $sesiones[] = $ses;
                $ses = ['first' => $r, 'first_ts' => $ts, 'last' => $r, 'last_ts' => $ts];
            }
        }
        if ($ses) $sesiones[] = $ses;

        foreach ($sesiones as $s) {
            $out['sesiones']++;
            // Sesión cerrada: con ?cierre_h explícito, ya pasaron esas horas desde su última marcación. Si no, se espera a que
            // pasen 3 h de la última marcación Y a que termine el turno (+1 h), para no mandar solo la ENTRADA de quien aún no sale.
            if ($cierreH !== null) {
                $cerradaEn = $s['last_ts'] + (int)round($cierreH * 3600);
            } else {
                $durH      = self::duracionEmpleadoH($db, (int)$s['last']['id_empleado']);
                $cerradaEn = max($s['last_ts'] + 3 * 3600, $s['first_ts'] + (int)round($durH * 3600) + 3600);
            }
            if ($now->getTimestamp() < $cerradaEn) { $out['abiertas']++; continue; }   // sigue abierta: se manda en la siguiente corrida
            $f = $s['first']; $l = $s['last'];
            // Se omite la sesión si ya hay algo mandado/pendiente en ella SIN contar la propia ENTRADA (la primera marcación): si la
            // entrada ya salió antes (corrida con ?cierre_h o sesión que seguía abierta), aún falta su SALIDA y no debe quedar bloqueada.
            $ya = $db->query("SELECT 1 FROM checadas_gss_cola WHERE id_empleado = ? AND estado <> 'omitida'
                              AND CONCAT(fecha,' ',hora) BETWEEN ? AND ?
                              AND NOT (origen = 'bio' AND id_origen = ?) LIMIT 1",
                             [(int)$f['id_empleado'], $f['fecha'] . ' ' . $f['hora'], $l['fecha'] . ' ' . $l['hora'], (int)$f['id']])->getRowArray();
            if ($ya) { $out['ya_enviadas']++; continue; }

            $late = self::esAsipona($db, (int)$f['id_empleado'])
                ? self::retardoAsipona(new \DateTime($f['fecha'] . ' ' . $f['hora'], $tz)) : 0;
            if (self::promoverMarca($db, $f, 'ENTRADA', $late)) $out['entradas']++;
            if ((int)$l['id'] !== (int)$f['id'] && ($s['last_ts'] - $s['first_ts']) >= 1800) {
                if (self::promoverMarca($db, $l, 'SALIDA', 0)) $out['salidas']++;
            }
        }
        return $out;
    }

    /** Duración (h) del turno del empleado para saber cuándo debió salir; 8 h (turnos de ASIPONA) si no se conoce. */
    private static function duracionEmpleadoH($db, int $idEmp): float
    {
        static $cache = [];
        if (isset($cache[$idEmp])) return $cache[$idEmp];
        $h = null;
        try {
            $t = (int)($db->query('SELECT id_turno FROM empleados WHERE id = ?', [$idEmp])->getRow()->id_turno ?? 0);
            if ($t) $h = TurnosLibrary::duracionHoras($t);
        } catch (\Throwable $e) { /* sin turno */ }
        return $cache[$idEmp] = ($h !== null && $h > 0 && $h <= 24) ? (float)$h : 8.0;
    }

    /** Corrida del cron diario (23:59): encola lo nuevo, consolida las sesiones cerradas y manda. */
    public static function correrDiario(?float $cierreH = null, ?string $desde = null, int $maxLotes = 5, int $tam = 100, int $timeout = 30, ?float $gapH = null): array
    {
        @set_time_limit(300);
        @ignore_user_abort(true);   // si el hosting corta la conexión del navegador, la corrida termina igual
        if (!self::configurado()) {
            return ['ok' => false, 'mensaje' => 'Falta GSS_API_URL, GSS_CHECADAS_KEY o GSS_CHECADAS_DESDE en el .env: envío apagado'];
        }
        if (!self::modoDiario()) {
            return ['ok' => false, 'mensaje' => 'GSS_BIO_MODO no es "diario" en el .env: el cron diario no hace nada (se evitan envíos duplicados)'];
        }
        $db = \Config\Database::connect();
        $nuevas = self::encolar($db);
        // Hueco máximo entre marcaciones de una misma sesión: 12 h (un turno de 8 h con salida tarde NO se parte en dos). GSS_BIO_GAP_H o ?gap_h lo cambian.
        $gap    = $gapH !== null && $gapH > 0 ? $gapH : max(1.0, (float)env('GSS_BIO_GAP_H', 12));
        $d      = self::consolidarDiario($db, null, $gap, $cierreH, $desde);
        $env    = self::enviar($db, max(1, min(20, $maxLotes)), max(5, min(60, $timeout)), null, 'bio', $tam);   // solo biométrico: no recorre el rezago de la app
        return ['ok' => $env['ok'], 'encoladas' => $nuevas, 'diario' => $d] + $env;
    }

    /** ENTRADA si no hay una entrada abierta (la última checada fue SALIDA, o ya pasó la duración del turno + 4 h). */
    private static function tipoBio($db, int $idEmp, string $fecha, string $hora, int $idTurno): string
    {
        $u = $db->query("SELECT tipo, fecha, hora FROM checadas_gss_cola
                         WHERE id_empleado = ? AND estado <> 'omitida' AND CONCAT(fecha,' ',hora) < ?
                         ORDER BY fecha DESC, hora DESC, id DESC LIMIT 1", [$idEmp, "$fecha $hora"])->getRowArray();
        if (!$u || $u['tipo'] === 'SALIDA') return 'ENTRADA';
        $durH = $idTurno ? (TurnosLibrary::duracionHoras($idTurno) ?? 12.0) : 12.0;
        $ent  = new \DateTime($u['fecha'] . ' ' . $u['hora']);
        $act  = new \DateTime("$fecha $hora");
        $horas = ($act->getTimestamp() - $ent->getTimestamp()) / 3600;
        return $horas <= $durH + 4 ? 'SALIDA' : 'ENTRADA';
    }

    /* ───────────────────────── 2) ENVIAR ───────────────────────── */

    /**
     * Tiempo real: se llama justo después de registrar una checada (app o biométrico). Encola lo nuevo y manda
     * SOLO esas checadas, con timeout corto para no frenar la respuesta. Si falla (429/503/red), queda en la cola
     * y el cron la reintenta. Nunca lanza excepción: no debe romper el registro de la asistencia.
     */
    public static function tiempoReal(): void
    {
        try {
            if (!self::configurado()) return;
            $db = \Config\Database::connect();
            $antes = (int)($db->query('SELECT COALESCE(MAX(id),0) m FROM checadas_gss_cola')->getRow()->m ?? 0);
            self::encolar($db);
            $ids = array_column($db->query("SELECT id FROM checadas_gss_cola WHERE id > ? AND estado IN ('pendiente','sin_sede')", [$antes])->getResultArray(), 'id');
            if ($ids) self::enviar($db, 1, 4, array_map('intval', $ids));
        } catch (\Throwable $e) {
            log_message('error', 'GSS tiempo real: ' . $e->getMessage());
        }
    }

    public static function enviar($db, int $maxLotes = 20, int $timeout = 10, ?array $soloIds = null, ?string $origen = null, int $tam = 500): array
    {
        $c = self::cfg();
        $mx = new \DateTimeZone(self::TZ);
        $lim45 = (new \DateTime('now', $mx))->modify('-44 days')->format('Y-m-d');

        // Lo que ya no se puede mandar (más de 45 días)
        $db->query("UPDATE checadas_gss_cola SET estado='vencida', ultimo_error='Más de 45 días' WHERE estado IN ('pendiente','reintento','sin_sede') AND fecha < ?", [$lim45]);

        $enviadas = $rechazadas = $sinSede = 0; $error = null; $lotes = 0; $vacios = 0;
        $tam = max(1, min(500, $tam));
        $filtroOrigen = in_array($origen, ['bio', 'app'], true) ? "AND q.origen = '{$origen}'" : '';
        // Las 'sin_sede' solo se vuelven a tomar cuando su servicio YA tiene gss_site_id (o es biométrico con sede fija en el .env).
        // Antes se recorrían las ~39 mil una por una en cada corrida (miles de UPDATE cada 5 min) y el hosting respondía 503.
        $bioFijo = (string)env('GSS_BIO_SITE_ID', '') !== '';
        $cliEnv = self::clienteGss();
        $zEnv = self::sqlZonasEnvio('q.id_ubicacion');
        $filtroSede = ($cliEnv ? "AND (q.id_empleado IS NULL OR e.id_cliente = {$cliEnv}" . ($zEnv ? " OR {$zEnv}" : '') . ') ' : '') . "AND (q.estado <> 'sin_sede' OR (s.gss_site_id IS NOT NULL AND s.gss_site_id <> '')" . ($bioFijo ? " OR q.origen = 'bio'" : '') . ')';
        while ($lotes < $maxLotes) {
            $rows = $db->query("
                SELECT q.*, e.curp, CONCAT_WS(' ', e.nombre, e.paterno, e.materno) AS nombre_completo,
                       s.servicio, s.gss_site_id, s.gss_point_id, s.latitud AS s_lat, s.longitud AS s_lng
                FROM checadas_gss_cola q
                LEFT JOIN empleados e ON e.id = q.id_empleado
                LEFT JOIN servicios s ON s.id = q.id_ubicacion
                WHERE q.estado IN ('pendiente','reintento','sin_sede')
                  AND (q.proximo_intento IS NULL OR q.proximo_intento <= NOW())
                  AND CONCAT(q.fecha, ' ', q.hora) <= ?
                  {$filtroOrigen}
                  {$filtroSede}
                  " . ($soloIds !== null ? 'AND q.id IN (' . implode(',', array_map('intval', $soloIds ?: [0])) . ')' : '') . "
                ORDER BY q.fecha, q.hora, q.id LIMIT {$tam}", [(new \DateTime('now', $mx))->modify('+2 minutes')->format('Y-m-d H:i:s')])->getResultArray();
            if (!$rows) break;

            $lote = []; $items = [];
            foreach ($rows as $r) {
                // Sede FIJA para el biométrico (el equipo no tiene GPS y siempre es la misma sede): GSS_BIO_SITE_ID / _POINT_ID / _SITE_NAME / _LAT / _LNG.
                // Se usa cuando el servicio no tiene sede ligada; con GSS_BIO_FORZAR=1 se usa siempre para las marcaciones del biométrico.
                if ($r['origen'] === 'bio' && (string)env('GSS_BIO_SITE_ID', '') !== ''
                    && (empty($r['gss_site_id']) || filter_var(env('GSS_BIO_FORZAR', false), FILTER_VALIDATE_BOOLEAN))) {
                    $r['gss_site_id']  = (string)env('GSS_BIO_SITE_ID');
                    $r['gss_point_id'] = (string)env('GSS_BIO_POINT_ID', '');
                    $r['servicio']     = (string)env('GSS_BIO_SITE_NAME', $r['servicio'] ?? '');
                    $r['s_lat']        = env('GSS_BIO_LAT', null);
                    $r['s_lng']        = env('GSS_BIO_LNG', null);
                    $r['latitud']      = null; $r['longitud'] = null;
                }
                $lat = is_numeric($r['latitud']) ? (float)$r['latitud'] : (is_numeric($r['s_lat']) ? (float)$r['s_lat'] : null);
                $lng = is_numeric($r['longitud']) ? (float)$r['longitud'] : (is_numeric($r['s_lng']) ? (float)$r['s_lng'] : null);
                // CURP y nombre son obligatorios para Grupo SS: sin ellos no se manda (se rechazaría sin remedio)
                if (strlen(trim((string)$r['curp'])) !== 18 || trim((string)$r['nombre_completo']) === '') {
                    $db->query("UPDATE checadas_gss_cola SET estado='rechazada', ultimo_error='Empleado sin CURP válida o sin nombre' WHERE id = ?", [$r['id']]);
                    $rechazadas++; continue;
                }
                if (empty($r['gss_site_id'])) {
                    // sin sede: se deja 'sin_sede' y se vuelve a intentar en 30 min (cuando ya la mapeen)
                    $db->query("UPDATE checadas_gss_cola SET estado='sin_sede', proximo_intento = DATE_ADD(NOW(), INTERVAL 30 MINUTE),
                                ultimo_error = ? WHERE id = ?", ['El servicio ' . ($r['servicio'] ?? '(sin servicio)') . ' no tiene gss_site_id', $r['id']]);
                    $sinSede++; continue;
                }
                if ($lat === null || $lng === null) {
                    $db->query("UPDATE checadas_gss_cola SET estado='rechazada', ultimo_error='Sin ubicación' WHERE id = ?", [$r['id']]);
                    $rechazadas++; continue;
                }
                $it = [
                    'id' => str_pad((string)$r['id_empleado'], 6, '0', STR_PAD_LEFT),
                    'curp' => strtoupper((string)$r['curp']),
                    'employeeName' => trim((string)$r['nombre_completo']),
                    'date' => $r['fecha'], 'time' => substr($r['hora'], 0, 8), 'timeZone' => self::TZ,
                    'type' => $r['tipo'],
                    'siteId' => $r['gss_site_id'],
                    'siteName' => (string)$r['servicio'],
                    'approximateLocation' => ['latitude' => round($lat, 6), 'longitude' => round($lng, 6)],
                ];
                if (!empty($r['gss_point_id'])) $it['pointId'] = $r['gss_point_id'];
                if ($r['tipo'] === 'ENTRADA') $it['lateMinutes'] = max(0, (int)$r['late_min']);
                // v1.15: id de asistencia en nuestro sistema (entero > 0) y dirección de la foto (https, ≤ 500). Opcionales.
                if ((int)($r['id_origen'] ?? 0) > 0) $it['attendanceId'] = (int)$r['id_origen'];
                $r['_foto'] = false;
                if ($r['origen'] === 'app' && !empty($r['id_empleado'])) {
                    $aid = AuditoriaLibrary::fotoDeChecada((int)$r['id_empleado'], $r['fecha'], substr($r['hora'], 0, 8));
                    if ($aid) {
                        $u = AuditoriaLibrary::urlFoto($aid);
                        if (str_starts_with($u, 'https://') && strlen($u) <= 500) { $it['photoUrl'] = $u; $r['_foto'] = true; }
                    }
                }
                $lote[] = $it; $items[] = $r;
            }
            if (!$lote) { if (++$vacios >= 5) break; continue; }   // todo el bloque quedó sin sede/ubicación (ya salió de la cola de este ciclo): siguiente bloque (máx. 5 para no recorrer miles de filas)

            [$code, $body, $retryAfter, $curlErr] = self::post($c['url'] . '/api/external/v1/webhooks/check-ins', $c['key'], ['checkIns' => $lote], $timeout);
            $lotes++;
            $ids = array_column($items, 'id');

            if ($code === 200 && is_array($body) && ($body['success'] ?? false)) {
                $rej = [];
                foreach (($body['data']['rejected'] ?? []) as $x) $rej[(int)($x['index'] ?? -1)] = (string)($x['errorCode'] ?? 'REJECTED');
                foreach ($items as $i => $r) {
                    if (isset($rej[$i])) {
                        $db->query("UPDATE checadas_gss_cola SET estado='rechazada', ultimo_error=?, intentos=intentos+1 WHERE id=?", [$rej[$i], $r['id']]);
                        $rechazadas++;
                    } else {
                        $db->query("UPDATE checadas_gss_cola SET estado='enviada', enviada_at=NOW(), ultimo_error=NULL, intentos=intentos+1 WHERE id=?", [$r['id']]);
                        if (!empty($r['_foto'])) self::marcarFoto($db, (int)$r['id']);
                        $enviadas++;
                    }
                }
                continue;
            }

            if (in_array($code, [429, 503, 500, 502, 504, 0], true)) {
                foreach ($items as $r) {
                    $min = $retryAfter !== null ? max(1, (int)ceil($retryAfter / 60)) : [1, 5, 15, 60][min((int)$r['intentos'], 3)];
                    $db->query("UPDATE checadas_gss_cola SET estado='reintento', intentos=intentos+1,
                                proximo_intento = DATE_ADD(NOW(), INTERVAL ? MINUTE), ultimo_error=? WHERE id=?",
                               [$min, 'HTTP ' . $code, $r['id']]);
                }
                $error = "HTTP {$code}: se reintenta más tarde" . ($curlErr !== '' ? " (curl: {$curlErr})" : '');
                break;
            }

            // 400 / 401 / 403 / 413 ...: no se arregla reintentando igual
            $error = "HTTP {$code} " . ($body['errorCode'] ?? '') . ' ' . ($body['message'] ?? '');
            log_message('error', 'GSS checadas: ' . $error);
            break;
        }

        return [
            'ok' => $error === null, 'enviadas' => $enviadas, 'rechazadas' => $rechazadas,
            'sin_sede' => $sinSede, 'lotes' => $lotes, 'error' => $error,
            'pendientes' => (int)($db->query("SELECT COUNT(*) c FROM checadas_gss_cola WHERE estado IN ('pendiente','reintento','sin_sede')")->getRow()->c ?? 0),
        ];
    }

    /** Anota que a esta checada ya se le mandó su photoUrl (columna foto_enviada; si aún no existe la migración, no pasa nada). */
    private static function marcarFoto($db, int $id): void
    {
        try { $db->query('UPDATE checadas_gss_cola SET foto_enviada = 1 WHERE id = ?', [$id]); } catch (\Throwable $e) { /* sin columna */ }
    }

    /**
     * v1.15: si la foto quedó lista DESPUÉS de mandar la checada, se reenvía la misma checada con photoUrl
     * (GSS la cuenta como duplicada y completa el dato). Solo checadas de la app de los últimos 3 días, ya enviadas.
     * @return int cuántas fotos se completaron
     */
    private static function completarFotos($db): int
    {
        $c = self::cfg();
        $rows = $db->query("
            SELECT q.*, e.curp, CONCAT_WS(' ', e.nombre, e.paterno, e.materno) AS nombre_completo,
                   s.servicio, s.gss_site_id, s.gss_point_id, s.latitud AS s_lat, s.longitud AS s_lng
            FROM checadas_gss_cola q
            JOIN empleados e ON e.id = q.id_empleado
            LEFT JOIN servicios s ON s.id = q.id_ubicacion
            WHERE q.estado = 'enviada' AND q.origen = 'app' AND q.foto_enviada = 0
              AND q.enviada_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)
            ORDER BY q.id DESC LIMIT 200")->getResultArray();   // falla (sin la columna) → lo atrapa correr()
        $lote = []; $items = [];
        foreach ($rows as $r) {
            $aid = AuditoriaLibrary::fotoDeChecada((int)$r['id_empleado'], $r['fecha'], substr($r['hora'], 0, 8));
            if (!$aid) continue;
            $u = AuditoriaLibrary::urlFoto($aid);
            $lat = is_numeric($r['latitud']) ? (float)$r['latitud'] : (is_numeric($r['s_lat']) ? (float)$r['s_lat'] : null);
            $lng = is_numeric($r['longitud']) ? (float)$r['longitud'] : (is_numeric($r['s_lng']) ? (float)$r['s_lng'] : null);
            if ($lat === null || $lng === null || empty($r['gss_site_id']) || !str_starts_with($u, 'https://') || strlen($u) > 500) continue;
            $it = [
                'id' => str_pad((string)$r['id_empleado'], 6, '0', STR_PAD_LEFT),
                'curp' => strtoupper((string)$r['curp']), 'employeeName' => trim((string)$r['nombre_completo']),
                'date' => $r['fecha'], 'time' => substr($r['hora'], 0, 8), 'timeZone' => self::TZ, 'type' => $r['tipo'],
                'siteId' => $r['gss_site_id'], 'siteName' => (string)$r['servicio'],
                'approximateLocation' => ['latitude' => round($lat, 6), 'longitude' => round($lng, 6)],
                'photoUrl' => $u,
            ];
            if (!empty($r['gss_point_id'])) $it['pointId'] = $r['gss_point_id'];
            if ($r['tipo'] === 'ENTRADA') $it['lateMinutes'] = max(0, (int)$r['late_min']);
            if ((int)($r['id_origen'] ?? 0) > 0) $it['attendanceId'] = (int)$r['id_origen'];
            $lote[] = $it; $items[] = $r;
        }
        if (!$lote) return 0;
        [$code, $body] = self::post($c['url'] . '/api/external/v1/webhooks/check-ins', $c['key'], ['checkIns' => $lote], 20);
        if ($code !== 200 || !is_array($body) || !($body['success'] ?? false)) return 0;
        $rej = [];
        foreach (($body['data']['rejected'] ?? []) as $x) $rej[(int)($x['index'] ?? -1)] = true;
        $n = 0;
        foreach ($items as $i => $r) { if (!isset($rej[$i])) { self::marcarFoto($db, (int)$r['id']); $n++; } }
        return $n;
    }

    /** @return array{0:int,1:?array,2:?int,3:string} [http, json, retry-after segundos, error de curl] */
    private static function post(string $url, string $key, array $payload, int $timeout = 10): array
    {
        $ra = null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Api-Key: ' . $key],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$ra) {
                if (stripos($h, 'retry-after:') === 0) $ra = (int)trim(substr($h, 12));
                return strlen($h);
            },
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = $resp === false ? curl_error($ch) : '';
        curl_close($ch);
        $j = is_string($resp) ? json_decode($resp, true) : null;
        return [$code, is_array($j) ? $j : null, $ra, $cerr];
    }

    /* ───────────────────────── Sedes ───────────────────────── */

    /**
     * Busca en la API de Grupo SS (GET /sites?q=) cada servicio sin gss_site_id y, si el nombre coincide exacto,
     * guarda el id de la sede y el del punto más cercano a las coordenadas del servicio.
     * @return array{revisados:int,mapeados:int,sin_coincidencia:string[],ambiguos:string[],error:?string}
     */
    public static function mapearSedes(bool $simular = true, int $limite = 100): array
    {
        $c = self::cfg();
        $db = \Config\Database::connect();
        $out = ['revisados' => 0, 'mapeados' => 0, 'sin_coincidencia' => [], 'ambiguos' => [], 'descartados_por_distancia' => [], 'sin_verificar' => [], 'error' => null, 'detalle' => []];
        if ($c['url'] === '' || $c['key_coord'] === '') { $out['error'] = 'Falta GSS_API_URL o GSS_COORDENADAS_KEY'; return $out; }

        $servs = $db->query("SELECT id, servicio, latitud, longitud FROM servicios
                             WHERE estatus = 1 AND (gss_site_id IS NULL OR gss_site_id = '') AND CHAR_LENGTH(servicio) >= 3
                             ORDER BY (id IN (SELECT DISTINCT id_ubicacion FROM checadas_gss_cola WHERE estado = 'sin_sede' AND id_ubicacion IS NOT NULL)) DESC, id
                             LIMIT " . max(1, min(250, $limite)))->getResultArray();
        @set_time_limit(120);
        foreach ($servs as $s) {
            $out['revisados']++;
            $ch = curl_init($c['url'] . '/api/external/v1/sites?limit=20&q=' . rawurlencode($s['servicio']));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HTTPHEADER => ['X-Api-Key: ' . $c['key_coord']]]);
            $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
            if ($code !== 200) { $out['error'] = "HTTP {$code} al buscar sedes"; break; }
            $j = json_decode((string)$resp, true);
            $sitios = array_values(array_filter($j['data'] ?? [], fn($x) => mb_strtolower(trim($x['name'] ?? '')) === mb_strtolower(trim($s['servicio']))));
            if (count($sitios) === 0) { $out['sin_coincidencia'][] = $s['id'] . ' ' . $s['servicio']; usleep(220000); continue; }
            if (count($sitios) > 1)  { $out['ambiguos'][] = $s['id'] . ' ' . $s['servicio']; usleep(220000); continue; }

            // Mismo nombre no basta (hay sedes de otros clientes con el mismo nombre): el punto más cercano debe
            // estar a ≤ 500 m de las coordenadas del servicio. Sin coordenadas de alguno de los dos lados no se puede verificar.
            $site = $sitios[0]; $pid = null; $best = null;
            if (is_numeric($s['latitud']) && is_numeric($s['longitud'])) {
                foreach (($site['coordinates'] ?? []) as $p) {
                    $km = self::km((float)$s['latitud'], (float)$s['longitud'], (float)$p['latitude'], (float)$p['longitude']);
                    if ($best === null || $km < $best) { $best = $km; $pid = $p['id']; }
                }
            }
            if ($best === null) { $out['sin_verificar'][] = "{$s['id']} {$s['servicio']} → {$site['code']} (sin coordenadas para comparar)"; usleep(220000); continue; }
            if ($best > 0.5)    { $out['descartados_por_distancia'][] = "{$s['id']} {$s['servicio']} → {$site['code']} (a " . round($best, 1) . ' km)'; usleep(220000); continue; }
            $out['detalle'][] = "{$s['id']} {$s['servicio']} → {$site['code']} (a " . round($best * 1000) . ' m)';
            if (!$simular) {
                $db->query('UPDATE servicios SET gss_site_id = ?, gss_point_id = ? WHERE id = ?', [$site['id'], $pid, $s['id']]);
            }
            $out['mapeados']++;
            usleep(220000);   // ≤ 300 por minuto
        }
        return $out;
    }

    /**
     * Manda a Grupo SS las coordenadas de cada servicio YA cruzado (con gss_site_id) que aún no tiene gss_point_id:
     * PUT /sites/{siteId}/coordinates con un punto {name: servicio, latitude, longitude}. Con la respuesta guarda el
     * id del punto en servicios.gss_point_id (lo necesita el webhook de checadas). Con $simular no manda ni guarda.
     * @return array
     */
    public static function enviarCoordenadas(bool $simular = true, int $limite = 50): array
    {
        $c = self::cfg();
        $db = \Config\Database::connect();
        $out = ['revisados' => 0, 'enviados' => 0, 'sin_coordenadas' => [], 'errores' => [], 'detalle' => []];
        if ($c['url'] === '' || $c['key_coord'] === '') { $out['errores'][] = 'Falta GSS_API_URL o GSS_COORDENADAS_KEY'; return $out; }
        @set_time_limit(120);

        $rows = $db->query("SELECT id, servicio, latitud, longitud, gss_site_id FROM servicios
                            WHERE estatus = 1 AND gss_site_id IS NOT NULL AND gss_site_id <> '' AND (gss_point_id IS NULL OR gss_point_id = '')
                            ORDER BY id LIMIT " . max(1, min(200, $limite)))->getResultArray();
        foreach ($rows as $s) {
            $out['revisados']++;
            if (!is_numeric($s['latitud']) || !is_numeric($s['longitud']) || abs((float)$s['latitud']) > 90 || abs((float)$s['longitud']) > 180) {
                $out['sin_coordenadas'][] = $s['id'] . ' ' . $s['servicio']; continue;
            }
            $lat = round((float)$s['latitud'], 6); $lng = round((float)$s['longitud'], 6);
            if ($simular) { $out['detalle'][] = "{$s['id']} {$s['servicio']} → sede {$s['gss_site_id']} ({$lat}, {$lng})"; $out['enviados']++; continue; }

            $ch = curl_init($c['url'] . '/api/external/v1/sites/' . rawurlencode($s['gss_site_id']) . '/coordinates');
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Api-Key: ' . $c['key_coord']],
                CURLOPT_POSTFIELDS => json_encode(['points' => [['name' => mb_substr((string)$s['servicio'], 0, 255), 'latitude' => $lat, 'longitude' => $lng]]], JSON_UNESCAPED_UNICODE),
            ]);
            $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
            $j = json_decode((string)$resp, true);
            if ($code === 429) { $out['errores'][] = 'HTTP 429: se pasó el límite, vuelve a correrlo en 1 minuto'; break; }
            if ($code !== 200 || !is_array($j)) {
                $out['errores'][] = "{$s['id']} {$s['servicio']}: HTTP {$code} " . ($j['errorCode'] ?? '') . ' ' . ($j['message'] ?? ''); usleep(220000); continue;
            }
            // El punto recién guardado es el que trae las mismas coordenadas (6 decimales)
            $pid = null;
            foreach (($j['data']['coordinates'] ?? []) as $p) {
                if (abs($p['latitude'] - $lat) < 0.0000011 && abs($p['longitude'] - $lng) < 0.0000011) { $pid = $p['id']; break; }
            }
            if ($pid) { $db->query('UPDATE servicios SET gss_point_id = ? WHERE id = ?', [$pid, $s['id']]); $out['enviados']++; $out['detalle'][] = "{$s['id']} {$s['servicio']} → punto {$pid}"; }
            else { $out['errores'][] = "{$s['id']} {$s['servicio']}: se envió pero no se encontró el punto en la respuesta"; }
            usleep(220000);   // ≤ 300 por minuto
        }
        return $out;
    }

    /* ───────────── Vinculación manual desde el panel ───────────── */

    /** ¿Están definidas la URL y la llave de la API de sedes en el .env? */
    public static function sedesConfiguradas(): bool
    {
        $c = self::cfg();
        return $c['url'] !== '' && $c['key_coord'] !== '';
    }

    /** ¿La tabla servicios ya tiene las columnas gss_site_code / gss_site_nombre? (migracion_gss_sedes_nombre.sql) */
    public static function columnasNombreSede(): bool
    {
        $db = \Config\Database::connect();
        return $db->fieldExists('gss_site_code', 'servicios') && $db->fieldExists('gss_site_nombre', 'servicios');
    }

    /**
     * Busca sedes en Grupo SS (GET /sites?q=, mínimo 3 caracteres; q acepta nombre, código o id).
     * @return array{ok:bool,data:array,error:?string,http:int}
     */
    public static function buscarSedes(string $q, int $limite = 20): array
    {
        $c = self::cfg();
        $q = trim($q);
        if ($c['url'] === '' || $c['key_coord'] === '') return ['ok' => false, 'data' => [], 'error' => 'Falta GSS_API_URL o GSS_COORDENADAS_KEY en el .env', 'http' => 0];
        if (mb_strlen($q) < 3) return ['ok' => false, 'data' => [], 'error' => 'Escribe al menos 3 caracteres', 'http' => 0];
        $limite = max(1, min(50, $limite));

        $ch = curl_init($c['url'] . '/api/external/v1/sites?limit=' . $limite . '&q=' . rawurlencode($q));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['X-Api-Key: ' . $c['key_coord']]]);
        $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);

        if ($code === 429) return ['ok' => false, 'data' => [], 'error' => 'Grupo SS pidió esperar un momento (límite de consultas). Intenta de nuevo en unos segundos.', 'http' => 429];
        if ($code === 401 || $code === 403) return ['ok' => false, 'data' => [], 'error' => 'Grupo SS rechazó la llave (revisa GSS_COORDENADAS_KEY en el .env)', 'http' => $code];
        if ($code !== 200) return ['ok' => false, 'data' => [], 'error' => $code === 0 ? ('No se pudo conectar con Grupo SS' . ($cerr ? ': ' . $cerr : '')) : "Grupo SS respondió HTTP {$code}", 'http' => $code];

        $j = json_decode((string)$resp, true);
        $data = [];
        foreach (($j['data'] ?? []) as $x) {
            if (empty($x['id'])) continue;
            $pts = [];
            foreach (($x['coordinates'] ?? []) as $p) {
                if (!isset($p['latitude'], $p['longitude'])) continue;
                $pts[] = ['id' => $p['id'] ?? null, 'name' => (string)($p['name'] ?? ''), 'latitude' => (float)$p['latitude'], 'longitude' => (float)$p['longitude'], 'source' => $p['source'] ?? null];
            }
            $data[] = ['id' => (string)$x['id'], 'code' => (string)($x['code'] ?? ''), 'name' => (string)($x['name'] ?? ''), 'coordinates' => $pts];
        }
        return ['ok' => true, 'data' => $data, 'error' => null, 'http' => 200];
    }

    /**
     * Liga un servicio con una sede de Grupo SS (servicios.gss_site_id) y, si el servicio tiene coordenadas, las manda
     * como punto de esa sede para guardar gss_point_id (lo necesita el webhook de checadas).
     * El vínculo se guarda aunque falle el envío de coordenadas; el aviso va en 'coordenadas' / 'mensaje'.
     * @return array{ok:bool,mensaje:string,coordenadas:string,gss_point_id:?string}
     */
    public static function vincularServicio(int $idServicio, string $siteId, string $siteCode = '', string $siteNombre = '', bool $mandarCoordenadas = true): array
    {
        $db = \Config\Database::connect();
        $out = ['ok' => false, 'mensaje' => '', 'coordenadas' => 'omitidas', 'gss_point_id' => null];
        $siteId = trim($siteId);
        if ($idServicio <= 0 || $siteId === '' || strlen($siteId) > 80) { $out['mensaje'] = 'Servicio o sede inválidos'; return $out; }

        $s = $db->query('SELECT id, servicio, latitud, longitud, gss_site_id, gss_point_id FROM servicios WHERE id = ? LIMIT 1', [$idServicio])->getRowArray();
        if (!$s) { $out['mensaje'] = 'El servicio no existe'; return $out; }

        // Ya estaba ligado a esa misma sede y con su punto: nada que hacer
        if ((string)$s['gss_site_id'] === $siteId && (string)$s['gss_point_id'] !== '') {
            return ['ok' => true, 'mensaje' => 'Ya estaba vinculado a esa sede', 'coordenadas' => 'ya_enviadas', 'gss_point_id' => (string)$s['gss_point_id']];
        }

        $set = ['gss_site_id' => $siteId];
        if ((string)$s['gss_site_id'] !== $siteId) $set['gss_point_id'] = null;   // sede distinta: el punto anterior ya no aplica
        if (self::columnasNombreSede()) {
            $set['gss_site_code']   = $siteCode !== ''   ? mb_substr($siteCode, 0, 80)    : null;
            $set['gss_site_nombre'] = $siteNombre !== '' ? mb_substr($siteNombre, 0, 255) : null;
        }
        $db->table('servicios')->where('id', $idServicio)->update($set);
        $out['ok'] = true; $out['mensaje'] = 'Vinculado';

        if (!$mandarCoordenadas) return $out;
        $c = self::cfg();
        if ($c['url'] === '' || $c['key_coord'] === '') { $out['coordenadas'] = 'sin_configurar'; $out['mensaje'] .= ' (falta GSS_COORDENADAS_KEY para mandar coordenadas)'; return $out; }
        if (!is_numeric($s['latitud']) || !is_numeric($s['longitud']) || abs((float)$s['latitud']) > 90 || abs((float)$s['longitud']) > 180) {
            $out['coordenadas'] = 'sin_coordenadas'; $out['mensaje'] .= ': el servicio no tiene coordenadas, no se mandó ningún punto'; return $out;
        }
        $lat = round((float)$s['latitud'], 6); $lng = round((float)$s['longitud'], 6);

        // Si la sede ya tiene un punto en ese lugar (≤ 150 m) se usa ese: así no se duplican las estaciones/puntos en Grupo SS
        $busq = self::buscarSedes($siteId, 5);
        if ($busq['ok']) {
            foreach ($busq['data'] as $x) {
                if ($x['id'] !== $siteId) continue;
                $mejor = null; $pp = null;
                foreach ($x['coordinates'] as $p) {
                    $d = self::km($lat, $lng, $p['latitude'], $p['longitude']);
                    if ($mejor === null || $d < $mejor) { $mejor = $d; $pp = $p; }
                }
                if ($pp && !empty($pp['id']) && $mejor <= 0.15) {
                    $db->query('UPDATE servicios SET gss_point_id = ? WHERE id = ?', [$pp['id'], $idServicio]);
                    return ['ok' => true, 'mensaje' => 'Vinculado al punto existente «' . ($pp['name'] ?: 'sin nombre') . '» (a ' . round($mejor * 1000) . ' m)',
                            'coordenadas' => 'punto_existente', 'gss_point_id' => (string)$pp['id']];
                }
                break;
            }
            usleep(220000);
        }

        $ch = curl_init($c['url'] . '/api/external/v1/sites/' . rawurlencode($siteId) . '/coordinates');
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Api-Key: ' . $c['key_coord']],
            CURLOPT_POSTFIELDS => json_encode(['points' => [['name' => mb_substr((string)$s['servicio'], 0, 255), 'latitude' => $lat, 'longitude' => $lng]]], JSON_UNESCAPED_UNICODE),
        ]);
        $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $j = json_decode((string)$resp, true);
        if ($code !== 200 || !is_array($j)) {
            $out['coordenadas'] = 'error';
            $out['mensaje'] .= ': no se pudieron mandar las coordenadas (' . ($code === 429 ? 'límite de consultas, reintenta en 1 minuto' : "HTTP {$code} " . ($j['message'] ?? '')) . ')';
            return $out;
        }
        $pid = null;
        foreach (($j['data']['coordinates'] ?? []) as $p) {
            if (abs($p['latitude'] - $lat) < 0.0000011 && abs($p['longitude'] - $lng) < 0.0000011) { $pid = $p['id']; break; }
        }
        if ($pid) {
            $db->query('UPDATE servicios SET gss_point_id = ? WHERE id = ?', [$pid, $idServicio]);
            $out['coordenadas'] = 'enviadas'; $out['gss_point_id'] = (string)$pid; $out['mensaje'] = 'Vinculado y coordenadas enviadas';
        } else {
            $out['coordenadas'] = 'sin_punto'; $out['mensaje'] .= ': se enviaron las coordenadas pero no se encontró el punto en la respuesta';
        }
        return $out;
    }

    /** Quita el vínculo local de un servicio con su sede (no borra nada en Grupo SS). */
    public static function desvincularServicio(int $idServicio): bool
    {
        $db = \Config\Database::connect();
        $set = ['gss_site_id' => null, 'gss_point_id' => null];
        if (self::columnasNombreSede()) { $set['gss_site_code'] = null; $set['gss_site_nombre'] = null; }
        $db->table('servicios')->where('id', $idServicio)->update($set);
        return $db->affectedRows() >= 0;
    }

    /**
     * Completa código y nombre de la sede en los servicios ya ligados (por el proceso automático) que no los tienen.
     * @return array{revisados:int,completados:int,pendientes:int,error:?string}
     */
    public static function completarNombresSedes(int $limite = 20): array
    {
        $db = \Config\Database::connect();
        $out = ['revisados' => 0, 'completados' => 0, 'pendientes' => 0, 'error' => null];
        if (!self::columnasNombreSede()) { $out['error'] = 'Falta correr migracion_gss_sedes_nombre.sql'; return $out; }
        $rows = $db->query("SELECT id, gss_site_id FROM servicios WHERE gss_site_id IS NOT NULL AND gss_site_id <> '' AND (gss_site_code IS NULL OR gss_site_code = '') ORDER BY id LIMIT " . max(1, min(40, $limite)))->getResultArray();
        $cache = [];
        foreach ($rows as $r) {
            $out['revisados']++;
            $sid = (string)$r['gss_site_id'];
            if (!array_key_exists($sid, $cache)) {
                $b = self::buscarSedes($sid, 5);
                if (!$b['ok']) { $out['error'] = $b['error']; break; }
                $cache[$sid] = null;
                foreach ($b['data'] as $x) if ($x['id'] === $sid) { $cache[$sid] = $x; break; }
                usleep(220000);   // ≤ 300 por minuto
            }
            if ($cache[$sid]) {
                $db->query('UPDATE servicios SET gss_site_code = ?, gss_site_nombre = ? WHERE id = ?', [mb_substr($cache[$sid]['code'], 0, 80), mb_substr($cache[$sid]['name'], 0, 255), $r['id']]);
                $out['completados']++;
            }
        }
        $out['pendientes'] = (int)($db->query("SELECT COUNT(*) c FROM servicios WHERE gss_site_id IS NOT NULL AND gss_site_id <> '' AND (gss_site_code IS NULL OR gss_site_code = '')")->getRow()->c ?? 0);
        return $out;
    }

    /** Distancia en km entre dos coordenadas (haversine). */
    private static function km(float $la1, float $lo1, float $la2, float $lo2): float
    {
        $r = 6371.0; $dLa = deg2rad($la2 - $la1); $dLo = deg2rad($lo2 - $lo1);
        $a = sin($dLa / 2) ** 2 + cos(deg2rad($la1)) * cos(deg2rad($la2)) * sin($dLo / 2) ** 2;
        return 2 * $r * asin(min(1, sqrt($a)));
    }

    public static function resumen(): array
    {
        $db = \Config\Database::connect();
        $e = $db->query("SELECT estado, COUNT(*) c FROM checadas_gss_cola GROUP BY estado")->getResultArray();
        $err = $db->query("SELECT ultimo_error, COUNT(*) c FROM checadas_gss_cola WHERE estado IN ('rechazada','sin_sede','reintento') AND ultimo_error IS NOT NULL
                           GROUP BY ultimo_error ORDER BY c DESC LIMIT 15")->getResultArray();
        return ['por_estado' => array_column($e, 'c', 'estado'), 'motivos' => $err, 'configurado' => self::configurado()];
    }
}
