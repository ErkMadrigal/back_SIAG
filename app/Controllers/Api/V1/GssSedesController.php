<?php

namespace App\Controllers\Api\V1;

use App\Libraries\ChecadasGssLibrary as GSS;
use CodeIgniter\RESTful\ResourceController;

/**
 * Vinculación de servicios de SIAG con las sedes (EP) de Grupo SS — solo administradores (jwt:admin).
 * La llave de Grupo SS vive en el .env (GSS_COORDENADAS_KEY): nunca llega al navegador, todo pasa por aquí.
 *
 *   GET  gss-sedes/estado                  ¿está configurado? + totales (activos, vinculados, sin coordenadas)
 *   GET  gss-sedes/zonas                   zonas para filtrar
 *   GET  gss-sedes/servicios               ?q=&modo=pendientes|vinculados|todos&zona=&limite=
 *   GET  gss-sedes/sedes                   ?q= (mín. 3 caracteres) busca en Grupo SS y marca las que ya tienen servicio
 *   POST gss-sedes/vincular                {id_servicio, site_id, site_code, site_name, mandar_coordenadas}
 *   POST gss-sedes/desvincular             {id_servicio}
 *   POST gss-sedes/completar               trae código/nombre de sede a los ya vinculados que no lo tienen
 */
class GssSedesController extends ResourceController
{
    protected $format = 'json';

    private function admin(): ?object
    {
        $u = $this->request->jwtUser ?? null;
        return ($u && (int)($u->nivel ?? 99) <= 2) ? $u : null;
    }

    private function err(string $m, int $c = 400)
    {
        return $this->respond(['status' => 'error', 'message' => $m], $c);
    }

    public function estado()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        $db = \Config\Database::connect();
        try {
            $r = $db->query("SELECT COUNT(*) AS activos,
                    SUM(gss_site_id IS NOT NULL AND gss_site_id <> '') AS vinculados,
                    SUM(latitud IS NULL OR longitud IS NULL OR latitud = '' OR longitud = '') AS sin_coordenadas
                 FROM servicios WHERE estatus = 1")->getRowArray();
        } catch (\Throwable $e) {
            log_message('error', 'GssSedes estado: ' . $e->getMessage());
            return $this->err('No se pudo consultar los servicios (¿existen gss_site_id y gss_point_id?)', 500);
        }
        $activos = (int)($r['activos'] ?? 0); $vinc = (int)($r['vinculados'] ?? 0);
        return $this->respond(['status' => 'ok', 'data' => [
            'configurado'       => GSS::sedesConfiguradas(),
            'columnas_nombre'   => GSS::columnasNombreSede(),
            'activos'           => $activos,
            'vinculados'        => $vinc,
            'pendientes'        => max(0, $activos - $vinc),
            'sin_coordenadas'   => (int)($r['sin_coordenadas'] ?? 0),
        ]]);
    }

    public function zonas()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        try {
            $rows = \Config\Database::connect()->query("SELECT DISTINCT z.id, z.zona FROM zonas z
                    INNER JOIN servicios s ON s.id_zona = z.id AND s.estatus = 1 ORDER BY z.zona")->getResultArray();
        } catch (\Throwable $e) { $rows = []; }
        return $this->respond(['status' => 'ok', 'data' => $rows]);
    }

    public function servicios()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        $db   = \Config\Database::connect();
        $q    = trim((string)($this->request->getGet('q') ?? ''));
        $modo = (string)($this->request->getGet('modo') ?? 'pendientes');
        $zona = (int)($this->request->getGet('zona') ?? 0);
        $lim  = max(1, min(2000, (int)($this->request->getGet('limite') ?? 600)));

        $where = ['s.estatus = 1']; $par = [];
        if ($modo === 'pendientes')      $where[] = "(s.gss_site_id IS NULL OR s.gss_site_id = '')";
        elseif ($modo === 'vinculados')  $where[] = "(s.gss_site_id IS NOT NULL AND s.gss_site_id <> '')";
        if ($zona > 0) { $where[] = 's.id_zona = ?'; $par[] = $zona; }
        if ($q !== '') { $where[] = '(s.servicio LIKE ? OR z.zona LIKE ? OR c.nombre_corto LIKE ?)'; $like = '%' . $q . '%'; array_push($par, $like, $like, $like); }

        $conNombre = GSS::columnasNombreSede();
        $cols = $conNombre ? 's.gss_site_code, s.gss_site_nombre,' : "NULL AS gss_site_code, NULL AS gss_site_nombre,";
        try {
            $rows = $db->query("SELECT s.id, s.servicio, s.latitud, s.longitud, s.gss_site_id, s.gss_point_id, {$cols}
                       z.zona, c.nombre_corto AS cliente
                FROM servicios s
                LEFT JOIN zonas z    ON z.id = s.id_zona
                LEFT JOIN clientes c ON c.id = s.id_cliente
                WHERE " . implode(' AND ', $where) . "
                ORDER BY z.zona, s.servicio LIMIT {$lim}", $par)->getResultArray();
        } catch (\Throwable $e) {
            log_message('error', 'GssSedes servicios: ' . $e->getMessage());
            return $this->err('No se pudieron cargar los servicios', 500);
        }
        $data = array_map(function ($r) {
            $ok = is_numeric($r['latitud']) && is_numeric($r['longitud']) && abs((float)$r['latitud']) <= 90 && abs((float)$r['longitud']) <= 180
                  && !((float)$r['latitud'] == 0 && (float)$r['longitud'] == 0);
            return [
                'id'           => (int)$r['id'],
                'servicio'     => preg_replace('/\s+/', ' ', trim((string)$r['servicio'])),
                'zona'         => $r['zona'],
                'cliente'      => $r['cliente'],
                'latitud'      => $ok ? (float)$r['latitud'] : null,
                'longitud'     => $ok ? (float)$r['longitud'] : null,
                'site_id'      => $r['gss_site_id'] !== null && $r['gss_site_id'] !== '' ? (string)$r['gss_site_id'] : null,
                'point_id'     => $r['gss_point_id'] !== null && $r['gss_point_id'] !== '' ? (string)$r['gss_point_id'] : null,
                'site_code'    => $r['gss_site_code'],
                'site_nombre'  => $r['gss_site_nombre'],
            ];
        }, $rows);
        return $this->respond(['status' => 'ok', 'total' => count($data), 'data' => $data]);
    }

    public function sedes()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        $r = GSS::buscarSedes((string)($this->request->getGet('q') ?? ''), 20);
        if (!$r['ok']) return $this->err($r['error'] ?: 'No se pudo consultar Grupo SS', $r['http'] === 429 ? 429 : ($r['http'] === 0 ? 422 : 502));

        // Servicios nuestros que ya están ligados a cada sede encontrada
        $ids = array_column($r['data'], 'id');
        $lig = [];
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            try {
                foreach (\Config\Database::connect()->query("SELECT id, servicio, gss_site_id FROM servicios WHERE gss_site_id IN ({$in})", $ids)->getResultArray() as $x) {
                    $lig[$x['gss_site_id']][] = ['id' => (int)$x['id'], 'servicio' => preg_replace('/\s+/', ' ', trim((string)$x['servicio']))];
                }
            } catch (\Throwable $e) { /* sin marcas de vinculado */ }
        }
        foreach ($r['data'] as &$s) $s['servicios'] = $lig[$s['id']] ?? [];
        unset($s);
        return $this->respond(['status' => 'ok', 'data' => $r['data']]);
    }

    public function vincular()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        $b = $this->request->getJSON(true) ?? [];
        $idServ = (int)($b['id_servicio'] ?? 0);
        $siteId = trim((string)($b['site_id'] ?? ''));
        if ($idServ <= 0 || $siteId === '') return $this->err('Falta el servicio o la sede', 422);
        @set_time_limit(40);
        $r = GSS::vincularServicio($idServ, $siteId, trim((string)($b['site_code'] ?? '')), trim((string)($b['site_name'] ?? '')), ($b['mandar_coordenadas'] ?? true) !== false);
        if (!$r['ok']) return $this->err($r['mensaje'] ?: 'No se pudo vincular', 422);
        log_message('info', "GssSedes: servicio {$idServ} vinculado a sede {$siteId} ({$r['coordenadas']})");
        return $this->respond(['status' => 'ok', 'message' => $r['mensaje'], 'data' => ['coordenadas' => $r['coordenadas'], 'point_id' => $r['gss_point_id']]]);
    }

    public function desvincular()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        $b = $this->request->getJSON(true) ?? [];
        $idServ = (int)($b['id_servicio'] ?? 0);
        if ($idServ <= 0) return $this->err('Falta el servicio', 422);
        GSS::desvincularServicio($idServ);
        return $this->respond(['status' => 'ok', 'message' => 'Desvinculado']);
    }

    public function completar()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        @set_time_limit(60);
        $r = GSS::completarNombresSedes(20);
        return $this->respond(['status' => $r['error'] && $r['completados'] === 0 ? 'error' : 'ok'] + $r);
    }
}
