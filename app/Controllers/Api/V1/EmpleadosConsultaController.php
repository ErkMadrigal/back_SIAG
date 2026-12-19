<?php

namespace App\Controllers\Api\V1;

use CodeIgniter\RESTful\ResourceController;

/**
 * Consulta de empleados (solo lectura). Sin login: requiere el header X-API-KEY con la key propia CONSULTA_API_KEY (.env).
 *
 *   GET empleados/consulta?curp=...              por CURP (completa o prefijo de mín. 4 caracteres)
 *   GET empleados/consulta?q=...                 un solo cuadro: coincide con la CURP
 *   GET empleados/consulta?numero=000178         por número de empleado
 *
 * Cada empleado trae también su turno: "turno" (texto del catálogo) y "horario"
 *   {entrada:"07:00", salida:"19:00", duracion_horas:12}. entrada/salida van null si el turno no
 *   tiene hora fija conocida (ej. "12 X 12" sin ventana); duracion_horas sí viene.
 * Opcionales: limit (1-100, default 50), bajas=1 (incluye dados de baja).
 */
class EmpleadosConsultaController extends ResourceController
{
    protected $format = 'json';

    /** Key propia de esta consulta (.env: CONSULTA_API_KEY) y, opcional, lista de IPs (CONSULTA_IPS=1.2.3.4,5.6.7.8). */
    private function autorizado(): bool
    {
        $key = (string)env('CONSULTA_API_KEY', '');
        $rec = $this->request->getHeaderLine('X-API-KEY') ?: (string)($this->request->getGet('api_key') ?? '');
        if ($key === '' || $rec === '' || !hash_equals($key, $rec)) return false;
        $ips = array_filter(array_map('trim', explode(',', (string)env('CONSULTA_IPS', ''))));
        return !$ips || in_array($this->request->getIPAddress(), $ips, true);
    }

    public function consultar()
    {
        if (!$this->autorizado()) {
            return $this->respond(['status' => 'error', 'message' => 'API Key inválida o no proporcionada'], 401);
        }
        $g = fn($k) => trim((string)($this->request->getGet($k) ?? ''));
        if ($g('numero') !== '') return $this->buscar('id', $g('numero'));
        if ($g('curp') !== '')   return $this->buscar('curp', $g('curp'));
        return $this->buscar('curp', $g('q'));
    }

    private function buscar(string $campo, string $valor)
    {
        $limit = max(1, min(100, (int)($this->request->getGet('limit') ?? 50)));
        $bajas = $this->request->getGet('bajas') === '1';
        $where = []; $par = [];

        if ($campo === 'id') {
            $n = (int)ltrim(preg_replace('/\D/', '', $valor), '0');
            if ($n <= 0) return $this->respond(['status' => 'error', 'message' => 'Número de empleado inválido'], 422);
            $where[] = 'e.id = ?'; $par[] = $n;
        } else {
            $v = preg_replace('/[^A-Z0-9Ñ&]/u', '', strtoupper(preg_replace('/\s+/', '', urldecode($valor))));
            if (strlen($v) < 4) return $this->respond(['status' => 'error', 'message' => 'Escribe al menos 4 caracteres'], 422);
            if (strlen($v) >= 18) { $where[] = 'e.curp = ?'; $par[] = $v; }
            else { $where[] = 'e.curp LIKE ?'; $par[] = $v . '%'; }
        }
        if (!$bajas) $where[] = 'e.is_deleted = 0';

        $sql = "SELECT e.id, CONCAT_WS(' ', e.nombre, e.paterno, e.materno) AS nombreCompleto,
                       e.curp, e.fotos, e.rostro_enrolado, e.id_turno, mt.valor AS turno
                FROM empleados e
                LEFT JOIN multicatalogo mt ON mt.id = e.id_turno
                WHERE " . implode(' AND ', $where) . "
                ORDER BY e.id LIMIT {$limit}";

        try {
            $rows = \Config\Database::connect()->query($sql, $par)->getResultArray();
        } catch (\Throwable $e) {
            log_message('error', 'Consulta empleados: ' . $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => 'No se pudo consultar'], 500);
        }

        $base = rtrim((string)env('FOTOS_URL', base_url('fotos/')), '/') . '/';
        $data = array_map(fn($r) => [
            'numero_empleado' => str_pad((string)$r['id'], 6, '0', STR_PAD_LEFT),
            'id'              => (int)$r['id'],
            'nombreCompleto'  => $r['nombreCompleto'],
            'curp'            => $r['curp'],
            // fotos guarda la URL completa; si trae solo el nombre del archivo se le antepone la base
            'foto'            => $r['fotos'] ? (preg_match('#^https?://#i', (string)$r['fotos']) ? $r['fotos'] : $base . ltrim((string)$r['fotos'], '/')) : null,
            'turno'           => $r['turno'],
            'horario'         => array_diff_key(
                \App\Libraries\TurnosLibrary::horario((int)($r['id_turno'] ?? 0), (string)($r['turno'] ?? '')),
                ['cruza_dia' => 1]
            ),
            'rostro_enrolado' => (int)$r['rostro_enrolado'] === 1,
        ], $rows);

        return $this->respond(['status' => 'ok', 'campo' => $campo, 'total' => count($data), 'data' => $data]);
    }
}
