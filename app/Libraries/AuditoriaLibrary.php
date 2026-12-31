<?php

namespace App\Libraries;

/**
 * Auditoría de registros: foto sellada (nombre, ID, fecha, hora, coordenadas) y clip corto de cada intento de checada,
 * con el resultado (ok / fallo) y el motivo. Archivos en writable/auditoria (nunca públicos); se sirven solo con sesión del panel.
 * Retención: AUDITORIA_DIAS (180 por defecto). Al vencer se borran foto y video, pero el renglón se conserva.
 */
class AuditoriaLibrary
{
    public const MAX_FOTO  = 600 * 1024;        // 600 KB
    public const MAX_VIDEO = 4 * 1024 * 1024;   // 4 MB

    public static function base(): string
    {
        return rtrim(WRITEPATH, '/\\') . DIRECTORY_SEPARATOR . 'auditoria' . DIRECTORY_SEPARATOR;
    }

    private static function esJpeg(string $bin): bool { return substr($bin, 0, 3) === "\xFF\xD8\xFF"; }

    /** WebM (EBML) o MP4 (ftyp). Devuelve la extensión o null. */
    private static function extVideo(string $bin): ?string
    {
        if (substr($bin, 0, 4) === "\x1A\x45\xDF\xA3") return 'webm';
        if (substr($bin, 4, 4) === 'ftyp') return 'mp4';
        return null;
    }

    /**
     * Guarda un intento. $foto y $video son contenido binario (o null).
     * @return int|null id del registro de auditoría
     */
    public static function guardar(array $d, ?string $foto, ?string $video): ?int
    {
        $db = \Config\Database::connect();
        $ahora = date('Y-m-d H:i:s');
        $fecha = $d['fecha_hora'] ?? $ahora;
        $ts = strtotime((string)$fecha);
        // La hora del teléfono no puede ser del futuro ni de hace más de 14 días (checadas offline); si no, se usa la del servidor
        if ($ts === false || $ts > time() + 300 || $ts < time() - 14 * 86400) $fecha = $ahora; else $fecha = date('Y-m-d H:i:s', $ts);

        $db->table('auditoria_registros')->insert([
            'id_empleado'   => (int)$d['id_empleado'],
            'id_asistencia' => !empty($d['id_asistencia']) ? (int)$d['id_asistencia'] : null,
            'tipo'          => in_array($d['tipo'] ?? '', ['salida', 'enrolamiento'], true) ? $d['tipo'] : 'entrada',
            'resultado'     => ($d['resultado'] ?? 'ok') === 'fallo' ? 'fallo' : 'ok',
            'motivo'        => mb_substr((string)($d['motivo'] ?? ''), 0, 255) ?: null,
            'score'         => isset($d['score']) && is_numeric($d['score']) ? round((float)$d['score'], 2) : null,
            'lat'           => isset($d['lat']) && is_numeric($d['lat']) ? (float)$d['lat'] : null,
            'lon'           => isset($d['lon']) && is_numeric($d['lon']) ? (float)$d['lon'] : null,
            'id_ubicacion'  => !empty($d['id_ubicacion']) ? (int)$d['id_ubicacion'] : null,
            'device_id'     => mb_substr((string)($d['device_id'] ?? ''), 0, 100) ?: null,
            'ip'            => mb_substr((string)($d['ip'] ?? ''), 0, 45) ?: null,
            'fecha_hora'    => $fecha,
            'recibido_at'   => $ahora,
        ]);
        $id = (int)$db->insertID();
        if ($id <= 0) return null;

        $rel = date('Y/m', strtotime($fecha));
        $upd = [];
        try {
            if ($foto !== null && $foto !== '' && strlen($foto) <= self::MAX_FOTO && self::esJpeg($foto)) {
                $r = $rel . '/' . $id . '_foto.jpg';
                if (self::escribir($r, $foto)) { $upd['foto_ruta'] = $r; $upd['foto_bytes'] = strlen($foto); }
            }
            if ($video !== null && $video !== '' && strlen($video) <= self::MAX_VIDEO && ($ext = self::extVideo($video))) {
                $r = $rel . '/' . $id . '_video.' . $ext;
                if (self::escribir($r, $video)) { $upd['video_ruta'] = $r; $upd['video_bytes'] = strlen($video); }
            }
        } catch (\Throwable $e) { log_message('error', 'Auditoria guardar archivos: ' . $e->getMessage()); }
        if ($upd) $db->table('auditoria_registros')->where('id', $id)->update($upd);
        return $id;
    }

    private static function escribir(string $rel, string $bin): bool
    {
        $abs = self::base() . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (!is_dir(dirname($abs))) @mkdir(dirname($abs), 0775, true);
        return file_put_contents($abs, $bin) !== false;
    }

    /** Ruta absoluta de la foto/video de un registro, o null (no existe o ya venció). */
    public static function archivo(int $id, string $que): ?array
    {
        $col = $que === 'video' ? 'video_ruta' : 'foto_ruta';
        $r = \Config\Database::connect()->query("SELECT {$col} AS ruta FROM auditoria_registros WHERE id = ?", [$id])->getRowArray();
        if (!$r || empty($r['ruta'])) return null;
        $abs = self::base() . str_replace('/', DIRECTORY_SEPARATOR, $r['ruta']);
        if (!is_file($abs)) return null;
        $mime = $que === 'video'
            ? (str_ends_with($abs, '.mp4') ? 'video/mp4' : 'video/webm')
            : 'image/jpeg';
        return ['ruta' => $abs, 'mime' => $mime];
    }

    /** Borra foto y video vencidos; conserva el renglón. Devuelve cuántos registros se limpiaron. */
    public static function purgar(?int $dias = null): int
    {
        $dias = $dias ?? max(30, (int)env('AUDITORIA_DIAS', 180));
        $db = \Config\Database::connect();
        $n = 0;
        $rows = $db->query(
            'SELECT id, foto_ruta, video_ruta FROM auditoria_registros
             WHERE archivos_borrados_at IS NULL AND (foto_ruta IS NOT NULL OR video_ruta IS NOT NULL)
               AND tipo <> \'enrolamiento\'
               AND fecha_hora < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 2000', [$dias])->getResultArray();
        // El enrolamiento es la imagen de referencia de la persona: NO se borra, salvo que se defina AUDITORIA_DIAS_ENROL (días)
        $diasEnrol = (int)env('AUDITORIA_DIAS_ENROL', 0);
        if ($diasEnrol > 0) {
            $rows = array_merge($rows, $db->query(
                'SELECT id, foto_ruta, video_ruta FROM auditoria_registros
                 WHERE archivos_borrados_at IS NULL AND (foto_ruta IS NOT NULL OR video_ruta IS NOT NULL)
                   AND tipo = \'enrolamiento\' AND fecha_hora < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 500', [$diasEnrol])->getResultArray());
        }
        foreach ($rows as $r) {
            foreach (['foto_ruta', 'video_ruta'] as $c) {
                if (!empty($r[$c])) { $abs = self::base() . str_replace('/', DIRECTORY_SEPARATOR, $r[$c]); if (is_file($abs)) @unlink($abs); }
            }
            $db->query('UPDATE auditoria_registros SET foto_ruta = NULL, video_ruta = NULL, archivos_borrados_at = NOW() WHERE id = ?', [(int)$r['id']]);
            $n++;
        }
        return $n;
    }

    /* ───────── Enlace de la foto para Grupo SS (photoUrl del webhook v1.15) ───────── */

    private static function firma(int $id, string $que = 'foto'): string
    {
        $k = (string)(env('AUDITORIA_FIRMA', '') ?: env('CRON_KEY', '') ?: 'siag');
        return substr(hash_hmac('sha256', $que . '|' . $id, $k), 0, 24);
    }

    /** https://…/api/v1/auditoria/p/{id}.{firma}: enlace sin sesión, imposible de adivinar. Sin usuario, contraseña ni llaves de API. */
    public static function urlFoto(int $id): string
    {
        return UrlLibrary::api('auditoria/p/' . $id . '.' . self::firma($id));
    }

    /** https://…/api/v1/auditoria/v/{id}.{firma}: igual, para el clip de video. */
    public static function urlVideo(int $id): string
    {
        return UrlLibrary::api('auditoria/v/' . $id . '.' . self::firma($id, 'video'));
    }

    /** Valida el token {id}.{firma} y devuelve el id, o null. */
    public static function idDeToken(string $token, string $que = 'foto'): ?int
    {
        if (!preg_match('/^(\d{1,12})\.([a-f0-9]{24})$/', $token, $m)) return null;
        return hash_equals(self::firma((int)$m[1], $que), $m[2]) ? (int)$m[1] : null;
    }

    /** id de auditoría con foto para la checada de ese empleado (resultado ok, ±15 min de la hora), o null. */
    public static function fotoDeChecada(int $idEmpleado, string $fecha, string $hora): ?int
    {
        try {
            $r = \Config\Database::connect()->query(
                "SELECT id FROM auditoria_registros
                  WHERE id_empleado = ? AND resultado = 'ok' AND tipo <> 'enrolamiento' AND foto_ruta IS NOT NULL
                    AND fecha_hora BETWEEN DATE_SUB(?, INTERVAL 15 MINUTE) AND DATE_ADD(?, INTERVAL 15 MINUTE)
                  ORDER BY ABS(TIMESTAMPDIFF(SECOND, fecha_hora, ?)) LIMIT 1",
                [$idEmpleado, "$fecha $hora", "$fecha $hora", "$fecha $hora"])->getRowArray();
            return $r ? (int)$r['id'] : null;
        } catch (\Throwable $e) { return null; }   // sin la tabla de auditoría: la checada va sin foto
    }
}
