<?php

namespace App\Controllers\Api\V1;

use CodeIgniter\RESTful\ResourceController;
use App\Libraries\AuditoriaLibrary;

/**
 * Auditoría de registros.
 *  POST auditoria                        (app del kiosko, multipart) sube un intento: foto sellada + clip + resultado/motivo
 *  GET  auditoria/registros              (JWT admin) lista por rango de fechas; filtros: id_empleado, resultado, tipo
 *  GET  auditoria/registros/(id)         (JWT admin) detalle por id del registro
 *  GET  auditoria/registros/(id)/foto    (JWT admin) imagen
 *  GET  auditoria/registros/(id)/video   (JWT admin) clip
 */
class AuditoriaController extends ResourceController
{
    protected $format = 'json';

    /** POST /biometrico/auditoria — la app manda cada intento (acierto o fallo). Nunca rompe el registro: responde 200/4xx simples. */
    public function registrar()
    {
        $idEmp = (int)$this->request->getPost('id_empleado');
        if ($idEmp <= 0) return $this->respond(['status' => 'error', 'message' => 'id_empleado requerido'], 422);
        $db = \Config\Database::connect();
        if (!$db->query('SELECT 1 FROM empleados WHERE id = ? LIMIT 1', [$idEmp])->getRowArray()) {
            return $this->respond(['status' => 'error', 'message' => 'Empleado no existe'], 422);
        }

        $foto = $video = null;
        $f = $this->request->getFile('foto');
        if ($f && $f->isValid()) $foto = file_get_contents($f->getTempName());
        $v = $this->request->getFile('video');
        if ($v && $v->isValid()) $video = file_get_contents($v->getTempName());

        $id = AuditoriaLibrary::guardar([
            'id_empleado'   => $idEmp,
            'id_asistencia' => $this->request->getPost('id_asistencia'),
            'tipo'          => $this->request->getPost('tipo'),
            'resultado'     => $this->request->getPost('resultado'),
            'motivo'        => $this->request->getPost('motivo'),
            'score'         => $this->request->getPost('score'),
            'lat'           => $this->request->getPost('lat'),
            'lon'           => $this->request->getPost('lon'),
            'id_ubicacion'  => $this->request->getPost('id_ubicacion'),
            'device_id'     => $this->request->getPost('device_id'),
            'ip'            => $this->request->getIPAddress(),
            'fecha_hora'    => $this->request->getPost('fecha_hora'),
        ], $foto, $video);

        return $this->respond(['status' => $id ? 'ok' : 'error', 'id' => $id], $id ? 200 : 500);
    }

    private function fila(array $r): array
    {
        $r['tiene_foto']  = !empty($r['foto_ruta']);
        $r['tiene_video'] = !empty($r['video_ruta']);
        $r['archivos_vencidos'] = !empty($r['archivos_borrados_at']);
        $r['foto_url']  = ($r['tiene_foto']  && !$r['archivos_vencidos']) ? AuditoriaLibrary::urlFoto((int)$r['id'])  : null;   // enlace firmado, se abre sin llave
        $r['video_url'] = ($r['tiene_video'] && !$r['archivos_vencidos']) ? AuditoriaLibrary::urlVideo((int)$r['id']) : null;
        unset($r['foto_ruta'], $r['video_ruta']);
        return $r;
    }

    /** GET auditoria/registros?desde=YYYY-MM-DD&hasta=YYYY-MM-DD&id_empleado=&resultado=ok|fallo&tipo=&page=&limite= */
    public function listar()
    {
        $db = \Config\Database::connect();
        $desde = (string)($this->request->getGet('desde') ?: date('Y-m-d', strtotime('-7 days')));
        $hasta = (string)($this->request->getGet('hasta') ?: date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta)) {
            return $this->respond(['status' => 'error', 'message' => 'Fechas inválidas (AAAA-MM-DD)'], 422);
        }
        $where = ['a.fecha_hora >= ?', 'a.fecha_hora < DATE_ADD(?, INTERVAL 1 DAY)'];
        $args  = [$desde . ' 00:00:00', $hasta];
        foreach (['id_empleado' => 'a.id_empleado', 'id_asistencia' => 'a.id_asistencia', 'id_ubicacion' => 'a.id_ubicacion'] as $q => $col) {
            $val = $this->request->getGet($q);
            if ($val !== null && $val !== '') { $where[] = "{$col} = ?"; $args[] = (int)$val; }
        }
        $res = $this->request->getGet('resultado');
        if (in_array($res, ['ok', 'fallo'], true)) { $where[] = 'a.resultado = ?'; $args[] = $res; }
        $tipo = $this->request->getGet('tipo');
        if (in_array($tipo, ['entrada', 'salida', 'enrolamiento'], true)) { $where[] = 'a.tipo = ?'; $args[] = $tipo; }

        $limite = min(200, max(1, (int)($this->request->getGet('limite') ?: 50)));
        $page   = max(1, (int)($this->request->getGet('page') ?: 1));
        $off    = ($page - 1) * $limite;
        $w = implode(' AND ', $where);

        $total = (int)($db->query("SELECT COUNT(*) AS n FROM auditoria_registros a WHERE {$w}", $args)->getRowArray()['n'] ?? 0);
        $rows = $db->query(
            "SELECT a.*, CONCAT_WS(' ', e.nombre, e.paterno, e.materno) AS empleado, s.servicio AS ubicacion
               FROM auditoria_registros a
               JOIN empleados e ON e.id = a.id_empleado
          LEFT JOIN servicios s ON s.id = a.id_ubicacion
              WHERE {$w} ORDER BY a.fecha_hora DESC, a.id DESC LIMIT {$limite} OFFSET {$off}", $args)->getResultArray();

        return $this->respond(['status' => 'ok', 'total' => $total, 'page' => $page, 'limite' => $limite,
            'data' => array_map([$this, 'fila'], $rows)]);
    }

    /** GET auditoria/registros/(id) */
    public function ver($id = null)
    {
        $r = \Config\Database::connect()->query(
            "SELECT a.*, CONCAT_WS(' ', e.nombre, e.paterno, e.materno) AS empleado, s.servicio AS ubicacion
               FROM auditoria_registros a
               JOIN empleados e ON e.id = a.id_empleado
          LEFT JOIN servicios s ON s.id = a.id_ubicacion
              WHERE a.id = ?", [(int)$id])->getRowArray();
        if (!$r) return $this->respond(['status' => 'error', 'message' => 'No existe ese registro'], 404);
        return $this->respond(['status' => 'ok', 'data' => $this->fila($r)]);
    }

    private function servir(int $id, string $que)
    {
        $a = AuditoriaLibrary::archivo($id, $que);
        if (!$a) return $this->respond(['status' => 'error', 'message' => 'Sin ' . ($que === 'video' ? 'video' : 'foto') . ' (no se guardó o ya venció la retención)'], 404);
        return $this->response->setContentType($a['mime'])
            ->setHeader('Cache-Control', 'private, max-age=3600')
            ->setBody(file_get_contents($a['ruta']));
    }

    public function foto($id = null)  { return $this->servir((int)$id, 'foto'); }

    /** GET auditoria/p/{id}.{firma} — enlace de la foto para Grupo SS (sin sesión; la firma impide adivinarlo). */
    public function fotoPublica($token = null)
    {
        $id = AuditoriaLibrary::idDeToken((string)$token);
        if ($id === null) return $this->respond(['status' => 'error', 'message' => 'No encontrado'], 404);
        return $this->servir($id, 'foto');
    }
    public function video($id = null) { return $this->servir((int)$id, 'video'); }

    /** GET auditoria/v/{id}.{firma} — enlace firmado del clip (sin sesión). */
    public function videoPublico($token = null)
    {
        $id = AuditoriaLibrary::idDeToken((string)$token, 'video');
        if ($id === null) return $this->respond(['status' => 'error', 'message' => 'No encontrado'], 404);
        return $this->servir($id, 'video');
    }
}
