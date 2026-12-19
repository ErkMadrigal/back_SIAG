<?php

namespace App\Controllers\Api\V1;

use App\Libraries\HikGatewayLibrary as GW;
use CodeIgniter\RESTful\ResourceController;

/**
 * Ver equipos y personas en los biométricos (vía gateway ISUP) y pasar personas entre equipos.
 * Solo administradores (jwt:admin).
 *
 *   GET  biometricos/gw/equipos                 equipos del gateway con estado en línea
 *   GET  biometricos/gw/personas?device=001     personas registradas en ese equipo (+ empleado SIAG ligado)
 *   POST biometricos/gw/pasar                   { origen, empleados:[no], destinos:[device] }
 */
class BiometricosGatewayController extends ResourceController
{
    protected $format = 'json';

    private function admin(): bool
    {
        $u = $this->request->jwtUser ?? null;
        return $u && (int)($u->nivel ?? 99) <= 2;
    }

    private function err(string $m, int $c = 400)
    {
        return $this->respond(['status' => 'error', 'message' => $m], $c);
    }

    private function validoDevice(string $d): bool
    {
        foreach (GW::equipos() as $e) if ($e['id'] === $d) return true;
        return false;
    }

    /**
     * GET /api/v1/mantenimiento/biometricos-sync?key=CRON_KEY&horas=48
     * Jala las checadas de los equipos desde el gateway y las guarda igual que el webhook. Se puede correr cada 5 min.
     */
    public function sincronizar()
    {
        $esperada = (string)env('CRON_KEY', '');
        if ($esperada === '' || !hash_equals($esperada, (string)($this->request->getGet('key') ?? ''))) {
            return $this->respond(['status' => 'error', 'message' => 'No autorizado'], 403);
        }
        if (!GW::configurado()) return $this->err('Falta configurar HIKGW_URL', 503);
        @set_time_limit(240);
        $horas = max(1, min(240, (int)($this->request->getGet('horas') ?: 48)));
        $tz = new \DateTimeZone('America/Mexico_City');
        $hasta = new \DateTime('now', $tz);
        $desde = (clone $hasta)->modify("-{$horas} hours");
        $db = \Config\Database::connect();
        $nuevas = 0; $leidas = 0; $errores = []; $detalle = []; $idEq = [];

        foreach (GW::equipos() as $eq) {
            try {
                $evs = GW::eventos($eq['id'], $desde->format('Y-m-d\TH:i:sP'), $hasta->format('Y-m-d\TH:i:sP'));
                // Leer los eventos del gateway tarda (cientos de páginas): MySQL cierra la conexión por inactividad
                // ("MySQL server has gone away"). Se reconecta antes de escribir.
                $this->reconectar($db);
                $detalle[$eq['nombre']] = count($evs);
                // Equipo en biometricos_equipos (se crea/actualiza con el nombre que tiene en el gateway)
                $serieDev = $evs ? (string)($evs[0]['_serie'] ?? '') : '';
                $idEquipo = $this->asegurarEquipo($db, $eq, $serieDev !== '' ? $serieDev : null);
                foreach ($evs as $e) {
                    $leidas++;
                    $no = trim((string)$e['employeeNoString']);
                    try { $d = new \DateTime((string)$e['time']); $d->setTimezone($tz); } catch (\Throwable $x) { continue; }
                    $fecha = $d->format('Y-m-d'); $hora = $d->format('H:i:s');
                    $nombre = mb_substr((string)($e['name'] ?? ''), 0, 120);
                    $metodo = mb_substr((string)($e['currentVerifyMode'] ?? ''), 0, 30);
                    $serie = (string)($e['_serie'] ?? $eq['nombre']);

                    $emp = $db->query('SELECT id FROM empleados WHERE id_biometrico = ? LIMIT 1', [$no])->getRowArray();
                    $idEmp = $emp ? (int)$emp['id'] : null;
                    $ins = 0;
                    if ($idEmp) {
                        \App\Libraries\RostroOrigenLibrary::biometrico($db, $idEmp);   // primera marcación física -> rostro enrolado (biométrico)
                        $db->query('INSERT IGNORE INTO biometrico_logs (id_biometrico, id_empleado, nombre, fecha, hora, tipo, metodo, resultado, id_lote, created_at)
                                    VALUES (?,?,?,?,?,?,?,?,0,NOW())', [$no, $idEmp, $nombre, $fecha, $hora, 'evento', $metodo, 'ok']);
                        $ins = $db->affectedRows() > 0 ? 1 : 0;
                    }
                    // Misma persona a la misma hora = misma checada (el nombre del equipo cambia según la vía: webhook o gateway)
                    $ya = $db->query('SELECT 1 FROM hikvision_eventos WHERE empleado_no = ? AND fecha_evento = ? LIMIT 1',
                        [$no, $fecha . ' ' . $hora])->getRowArray();
                    if (!$ya) {
                        try {
                            $db->table('hikvision_eventos')->insert([
                                'id_equipo' => $idEquipo,
                                'recibido_at' => date('Y-m-d H:i:s'), 'ip' => 'gateway', 'content_type' => 'gateway/acsevent',
                                'empleado_no' => mb_substr($no, 0, 40), 'nombre' => $nombre, 'fecha_evento' => $fecha . ' ' . $hora,
                                'dispositivo' => mb_substr($serie, 0, 80), 'major' => (int)($e['major'] ?? 5), 'minor' => (int)($e['minor'] ?? 0),
                                'metodo' => $metodo, 'id_empleado' => $idEmp, 'registrado' => $ins,
                                'crudo' => mb_substr(json_encode($e, JSON_UNESCAPED_UNICODE), 0, 4000),
                            ]);
                        } catch (\Throwable $x) { /* bitácora opcional */ }
                    }
                    if ($ins) $nuevas++;
                }
            } catch (\Throwable $x) {
                $this->reconectar($db);
                $this->asegurarEquipo($db, $eq, null);   // aunque esté sin conexión, el equipo queda dado de alta/actualizado
                $errores[] = $eq['nombre'] . ': ' . $x->getMessage(); $detalle[$eq['nombre']] = 'error';
                // Credenciales rechazadas: se corta aquí para no bloquear la cuenta del gateway con más intentos
                if (strpos($x->getMessage(), 'HTTP 401') !== false) {   // 403 = equipo sin conexión: se sigue con los demás
                    $errores[] = 'Se detuvo: el gateway rechazó el usuario/clave. Revisa HIKGW_USER y HIKGW_PASS y espera a que se desbloquee.';
                    break;
                }
            }
        }
        if ($nuevas > 0) { try { \App\Libraries\ChecadasGssLibrary::tiempoReal(); } catch (\Throwable $x) {} }
        // Equipos sin conexión (p. ej. Asipona04) no cuentan como fallo del cron; solo si TODOS fallan
        $fallaron = count(array_filter($detalle, fn($v) => $v === 'error'));
        \App\Libraries\CronEstadoLibrary::registrar('biometricos_sync', $fallaron < max(1, count($detalle)),
            "Leyó {$leidas}, nuevas {$nuevas}" . ($errores ? ' · ' . count($errores) . ' error(es): ' . mb_substr($errores[0], 0, 80) : ''));
        return $this->respond(['status' => 'ok', 'leidas' => $leidas, 'nuevas' => $nuevas, 'por_equipo' => $detalle, 'errores' => $errores]);
    }

    public function equipos()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        if (!GW::configurado()) return $this->err('Falta configurar HIKGW_URL en el .env', 503);
        $out = [];
        // Si el gateway ya dijo si está en línea (lista general), no se vuelve a preguntar equipo por equipo
        foreach (GW::equipos() as $e) $out[] = array_key_exists('online', $e) ? $e : ($e + GW::estado($e['id']));
        return $this->respond(['status' => 'ok', 'data' => $out]);
    }

    /**
     * Crea o actualiza en biometricos_equipos cada equipo del gateway (nombre, modelo, enlace por devIndex).
     * El nombre del equipo se maneja en el gateway: aquí se copia cada vez.
     */
    /** Reabre la conexión a MySQL si el servidor la cerró mientras se esperaba al gateway. */
    private function reconectar($db): void
    {
        try { $db->reconnect(); } catch (\Throwable $e) { /* si no se puede, el siguiente query dará el error real */ }
        try { $db->query('SELECT 1'); }
        catch (\Throwable $e) { try { $db->close(); $db->initialize(); } catch (\Throwable $e2) { /* sin remedio */ } }
    }

    private function asegurarEquipo($db, array $eq, ?string $serie): ?int
    {
        try {
            if (!$db->fieldExists('dev_index', 'biometricos_equipos')) {
                // Sin la migración nueva: solo por número de serie, como antes
                if (!$serie) return null;
                $q = $db->query('SELECT id FROM biometricos_equipos WHERE serie = ? LIMIT 1', [$serie])->getRowArray();
                if ($q) return (int)$q['id'];
                $db->query('INSERT INTO biometricos_equipos (nombre, serie, auto_registrado, ultimo_evento_at, eventos_total) VALUES (?,?,1,NULL,0)', [$eq['nombre'], $serie]);
                return (int)$db->insertID() ?: null;
            }
            $fila = $db->query('SELECT id, nombre, serie, modelo FROM biometricos_equipos WHERE dev_index = ? LIMIT 1', [$eq['id']])->getRowArray();
            if (!$fila && $serie) {
                $fila = $db->query('SELECT id, nombre, serie, modelo FROM biometricos_equipos WHERE serie = ? LIMIT 1', [$serie])->getRowArray();
                if ($fila) $db->query('UPDATE biometricos_equipos SET dev_index = ? WHERE id = ?', [$eq['id'], $fila['id']]);
            }
            if (!$fila) {
                $db->query('INSERT INTO biometricos_equipos (nombre, serie, modelo, dev_index, auto_registrado, ultimo_evento_at, eventos_total) VALUES (?,?,?,?,1,NULL,0)',
                    [mb_substr((string)$eq['nombre'], 0, 120), $serie, $eq['modelo'] ?? null, $eq['id']]);
                return (int)$db->insertID() ?: null;
            }
            $sets = []; $par = [];
            if (trim((string)($eq['nombre'] ?? '')) !== '' && $fila['nombre'] !== $eq['nombre']) { $sets[] = 'nombre = ?'; $par[] = mb_substr((string)$eq['nombre'], 0, 120); }
            if (!empty($eq['modelo']) && empty($fila['modelo'])) { $sets[] = 'modelo = ?'; $par[] = $eq['modelo']; }
            if ($serie && empty($fila['serie'])) { $sets[] = 'serie = ?'; $par[] = $serie; }
            if ($sets) { $par[] = $fila['id']; $db->query('UPDATE biometricos_equipos SET ' . implode(', ', $sets) . ' WHERE id = ?', $par); }
            return (int)$fila['id'];
        } catch (\Throwable $e) {
            log_message('error', 'asegurarEquipo: ' . $e->getMessage());
            return null;
        }
    }

    /** POST biometricos/gw/sync-equipos: da de alta/actualiza todos los equipos del gateway (sin leer checadas). */
    public function sincronizarEquipos()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        if (!GW::configurado()) return $this->respond(['status' => 'ok', 'equipos' => 0]);
        cache()->delete('hikgw_equipos');   // lista fresca del gateway
        $db = \Config\Database::connect();
        $n = 0;
        foreach (GW::equipos() as $eq) { if ($this->asegurarEquipo($db, $eq, null)) $n++; }
        return $this->respond(['status' => 'ok', 'equipos' => $n]);
    }

    public function personas()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        $d = (string)$this->request->getGet('device');
        if (!$this->validoDevice($d)) return $this->err('Equipo no válido');
        try {
            $lista = GW::personas($d);
        } catch (\Throwable $e) {
            return $this->err($e->getMessage(), 502);
        }
        // Liga con empleados de SIAG por el "ID del lector biométrico" (si existe la tabla/campo)
        $mapa = [];
        try {
            $db = \Config\Database::connect();
            $nos = array_values(array_filter(array_map(fn($p) => (string)($p['employeeNo'] ?? ''), $lista)));
            if ($nos) {
                $rows = $db->table('empleados')->select('id, id_biometrico')->whereIn('id_biometrico', $nos)->get()->getResultArray();
                foreach ($rows as $r) $mapa[(string)$r['id_biometrico']] = (int)$r['id'];
            }
        } catch (\Throwable $e) { /* el ligue es opcional */ }
        $data = array_map(fn($p) => [
            'employeeNo' => (string)($p['employeeNo'] ?? ''),
            'name'       => $p['name'] ?? '',
            'rostros'    => (int)($p['numOfFace'] ?? 0),
            'id_empleado' => $mapa[(string)($p['employeeNo'] ?? '')] ?? null,
        ], $lista);
        return $this->respond(['status' => 'ok', 'data' => $data]);
    }

    /**
     * POST biometricos/gw/alta  (multipart: id_empleado, foto, destinos[])
     * Da de alta a un empleado de SIAG (con su foto) en los equipos elegidos. El ID del lector es el que ya tenga
     * el empleado o, si no tiene, su número de 6 dígitos (000177), y queda guardado en su ficha.
     */
    public function alta()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        $idEmp = (int)$this->request->getPost('id_empleado');
        $dest = array_values(array_filter(array_map('strval', (array)$this->request->getPost('destinos'))));
        $file = $this->request->getFile('foto');
        if ($idEmp <= 0 || !$dest) return $this->err('Elige empleado y equipos');
        foreach ($dest as $d) if (!$this->validoDevice($d)) return $this->err('Equipo no válido');
        if (!$file || !$file->isValid()) return $this->err('Sube la foto del rostro');
        if (!in_array(strtolower((string)$file->getClientExtension()), ['jpg', 'jpeg', 'png'], true)) return $this->err('La foto debe ser JPG o PNG');

        $db = \Config\Database::connect();
        $emp = $db->query('SELECT id, nombre, paterno, id_biometrico FROM empleados WHERE id = ? AND estatus = 1', [$idEmp])->getRowArray();
        if (!$emp) return $this->err('Empleado no encontrado o inactivo', 404);
        $no = trim((string)($emp['id_biometrico'] ?? '')) ?: str_pad((string)$idEmp, 6, '0', STR_PAD_LEFT);
        $choque = $db->query('SELECT id FROM empleados WHERE id_biometrico = ? AND id <> ? LIMIT 1', [$no, $idEmp])->getRowArray();
        if ($choque) return $this->err("El ID $no ya lo tiene otro empleado", 422);

        // Foto: JPG de hasta ~190 KB (el equipo rechaza archivos más grandes)
        $img = @imagecreatefromstring((string)file_get_contents($file->getTempName()));
        if (!$img) return $this->err('No se pudo leer la foto', 422);
        $w = imagesx($img); $h = imagesy($img); $max = 800;
        if (max($w, $h) > $max) {
            $k = $max / max($w, $h);
            $n = imagecreatetruecolor((int)round($w * $k), (int)round($h * $k));
            imagecopyresampled($n, $img, 0, 0, 0, 0, imagesx($n), imagesy($n), $w, $h);
            imagedestroy($img); $img = $n;
        }
        $foto = '';
        for ($q = 88; $q >= 40; $q -= 12) {
            ob_start(); imagejpeg($img, null, $q); $foto = (string)ob_get_clean();
            if (strlen($foto) <= 190000) break;
        }
        imagedestroy($img);

        $nombre = trim(($emp['nombre'] ?? '') . ' ' . ($emp['paterno'] ?? ''));
        $nombre = strtr($nombre, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n','ü'=>'u','Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ñ'=>'N','Ü'=>'U']);
        $nombre = mb_substr($nombre, 0, 32);

        @set_time_limit(180);
        $res = []; $alguno = false;
        foreach ($dest as $d) {
            try { $res[] = ['no' => $no, 'nombre' => $nombre, 'destino' => $d, 'resultado' => GW::subir($d, ['employeeNo' => $no, 'name' => $nombre], $foto)]; $alguno = true; }
            catch (\Throwable $e) { $res[] = ['no' => $no, 'nombre' => $nombre, 'destino' => $d, 'error' => $e->getMessage()]; }
        }
        if ($alguno) {
            $db->query('UPDATE empleados SET id_biometrico = ? WHERE id = ?', [$no, $idEmp]);
            try {
                $u = $this->request->jwtUser;
                \App\Libraries\AuditLibrary::log((int)($u->id ?? 0), 'biometricos_alta', 'empleados', (string)$idEmp, "Alta en biométricos con ID $no");
            } catch (\Throwable $e) {}
        }
        return $this->respond(['status' => 'ok', 'id_biometrico' => $no, 'data' => $res]);
    }

    /** Reduce/convierte a JPG de hasta ~190 KB (el equipo rechaza archivos más grandes). */
    private function jpegParaEquipo(string $bin): ?string
    {
        $img = @imagecreatefromstring($bin);
        if (!$img) return null;
        $w = imagesx($img); $h = imagesy($img); $max = 800;
        if (max($w, $h) > $max) {
            $k = $max / max($w, $h);
            $n = imagecreatetruecolor((int)round($w * $k), (int)round($h * $k));
            imagecopyresampled($n, $img, 0, 0, 0, 0, imagesx($n), imagesy($n), $w, $h);
            imagedestroy($img); $img = $n;
        }
        $foto = '';
        for ($q = 88; $q >= 40; $q -= 12) {
            ob_start(); imagejpeg($img, null, $q); $foto = (string)ob_get_clean();
            if (strlen($foto) <= 190000) break;
        }
        imagedestroy($img);
        return $foto;
    }

    /** Foto guardada del empleado: archivo local (FOTOS_PATH) o descarga https de un dominio permitido. */
    private function fotoGuardada(string $url): ?string
    {
        if ($url === '') return null;
        $base = rtrim((string)env('FOTOS_PATH', FCPATH . 'fotos/'), '/\\');
        $archivo = $base . '/' . rawurldecode(basename((string)parse_url($url, PHP_URL_PATH)));
        if (is_file($archivo)) { $b = @file_get_contents($archivo); if ($b !== false && $b !== '') return $b; }
        $p = parse_url($url);
        if (strtolower((string)($p['scheme'] ?? '')) !== 'https') return null;
        $host = strtolower((string)($p['host'] ?? ''));
        $permitidos = array_filter(array_map('trim', explode(',', strtolower((string)env('FOTOS_HOSTS', 'arma2.com.mx')))));
        $propio = strtolower((string)parse_url((string)env('FOTOS_URL', ''), PHP_URL_HOST));
        if ($propio !== '') $permitidos[] = $propio;
        if (!in_array($host, $permitidos, true)) return null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 5 * 1024 * 1024]);
        $b = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return ($b !== false && $code === 200 && $b !== '') ? (string)$b : null;
    }

    /** POST biometricos/gw/enviar  { id_empleado, destinos:[device] }: manda al empleado con su foto guardada a los equipos elegidos. */
    public function enviar()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        $b = $this->request->getJSON(true) ?: [];
        $idEmp = (int)($b['id_empleado'] ?? 0);
        $dest = array_values(array_filter(array_map('strval', (array)($b['destinos'] ?? []))));
        if ($idEmp <= 0 || !$dest) return $this->err('Elige el equipo');
        foreach ($dest as $d) if (!$this->validoDevice($d)) return $this->err('Equipo no válido');

        $db = \Config\Database::connect();
        $emp = $db->query('SELECT id, nombre, paterno, id_biometrico, fotos FROM empleados WHERE id = ? AND estatus = 1', [$idEmp])->getRowArray();
        if (!$emp) return $this->err('Empleado no encontrado o inactivo', 404);
        $no = trim((string)($emp['id_biometrico'] ?? '')) ?: str_pad((string)$idEmp, 6, '0', STR_PAD_LEFT);
        $choque = $db->query('SELECT id FROM empleados WHERE id_biometrico = ? AND id <> ? LIMIT 1', [$no, $idEmp])->getRowArray();
        if ($choque) return $this->err("El ID $no ya lo tiene otro empleado", 422);

        $bin = $this->fotoGuardada((string)($emp['fotos'] ?? ''));
        if ($bin === null) return $this->err('No se pudo leer la foto guardada del empleado (revisa que exista y que su dominio esté permitido)', 422);
        $foto = $this->jpegParaEquipo($bin);
        if (!$foto) return $this->err('La foto no es una imagen válida', 422);

        $nombre = trim(($emp['nombre'] ?? '') . ' ' . ($emp['paterno'] ?? ''));
        $nombre = strtr($nombre, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n','ü'=>'u','Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ñ'=>'N','Ü'=>'U']);
        $nombre = mb_substr($nombre, 0, 32);

        @set_time_limit(180);
        $res = []; $alguno = false;
        foreach ($dest as $d) {
            try { $res[] = ['no' => $no, 'nombre' => $nombre, 'destino' => $d, 'resultado' => GW::subir($d, ['employeeNo' => $no, 'name' => $nombre], $foto)]; $alguno = true; }
            catch (\Throwable $e) { $res[] = ['no' => $no, 'nombre' => $nombre, 'destino' => $d, 'error' => $e->getMessage()]; }
        }
        if ($alguno) {
            $db->query('UPDATE empleados SET id_biometrico = ? WHERE id = ?', [$no, $idEmp]);
            try {
                $u = $this->request->jwtUser;
                \App\Libraries\AuditLibrary::log((int)($u->id ?? 0), 'biometricos_alta', 'empleados', (string)$idEmp, "Envío a biométrico(s) " . implode(',', $dest) . " con ID $no");
            } catch (\Throwable $e) {}
        }
        return $this->respond(['status' => 'ok', 'id_biometrico' => $no, 'data' => $res]);
    }

    public function pasar()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        $b = $this->request->getJSON(true) ?: [];
        $origen = (string)($b['origen'] ?? '');
        $emps = array_values(array_filter(array_map('strval', (array)($b['empleados'] ?? []))));
        $dest = array_values(array_filter(array_map('strval', (array)($b['destinos'] ?? [])), fn($x) => $x !== $origen));
        if (!$this->validoDevice($origen) || !$emps || !$dest) return $this->err('Datos incompletos');
        foreach ($dest as $x) if (!$this->validoDevice($x)) return $this->err('Destino no válido');
        if (count($emps) > 100) return $this->err('Máximo 100 personas por envío');
        @set_time_limit(300);

        $res = [];
        foreach ($emps as $no) {
            try {
                $u = GW::persona($origen, $no);
                if (!$u) { $res[] = ['no' => $no, 'error' => 'no existe en el equipo origen']; continue; }
                $foto = GW::rostro($origen, $no);
                foreach ($dest as $d) {
                    try { $res[] = ['no' => $no, 'nombre' => $u['name'] ?? '', 'destino' => $d, 'resultado' => GW::subir($d, $u, $foto)]; }
                    catch (\Throwable $e) { $res[] = ['no' => $no, 'nombre' => $u['name'] ?? '', 'destino' => $d, 'error' => $e->getMessage()]; }
                }
            } catch (\Throwable $e) { $res[] = ['no' => $no, 'error' => $e->getMessage()]; }
        }
        try {
            $u = $this->request->jwtUser;
            \App\Libraries\AuditLibrary::log((int)($u->id ?? 0), 'biometricos_pasar', 'biometricos', $origen,
                'Pasó ' . count($emps) . ' persona(s) de ' . $origen . ' a ' . implode(',', $dest));
        } catch (\Throwable $e) {}
        return $this->respond(['status' => 'ok', 'data' => $res]);
    }
}
