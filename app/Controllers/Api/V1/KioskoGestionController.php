<?php

namespace App\Controllers\Api\V1;

use CodeIgniter\RESTful\ResourceController;
use App\Libraries\AuditLibrary;
use App\Models\IncidenciaModel;
use App\Models\UsuarioSistemaModel;

/**
 * Gestión desde la app Kiosko (rutas públicas; el operador va en id_operador y su permiso
 * se valida contra los permisos de la app asignados en el panel — AppPermisosController).
 *
 *   GET  biometrico/quien-checo?id_operador&ubicacion&fecha   permiso quien_checo
 *   GET  incidencias-kiosko/pendientes?id_operador            permiso aprobar_incidencias
 *   POST incidencias-kiosko/(id)/resolver                     permiso aprobar_incidencias  { id_operador, tipo:1|2, comentario? }
 *   POST usuarios-kiosko                                      permiso alta_usuario         { id_operador, id_empleado, correo }
 *
 * Panel (jwt):  GET asistencias/quien-checo?ubicacion&fecha
 */
class KioskoGestionController extends ResourceController
{
    protected $format = 'json';

    /** Operador activo con el permiso pedido. Devuelve su id o null (y deja el motivo en $this->err). */
    private ?string $err = null;
    private int $errCode = 403;

    private function operador(string $permiso): ?int
    {
        $id = (int)($this->request->getVar('id_operador') ?? 0);
        $db = \Config\Database::connect();
        $ok = $id > 0 ? $db->query('SELECT id FROM empleados WHERE id = ? AND estatus = 1 AND is_deleted = 0', [$id])->getRowArray() : null;
        if (!$ok) { $this->err = 'Operador no identificado'; $this->errCode = 401; return null; }
        if (!in_array($permiso, AppPermisosController::leer($id), true)) {
            $this->err = 'No tienes permiso para esta opción'; $this->errCode = 403; return null;
        }
        return $id;
    }

    private function negado()
    {
        return $this->respond(['status' => 'error', 'message' => $this->err], $this->errCode);
    }

    /* ─────────────── Quién ya checó en una ubicación ─────────────── */

    /** Lista de empleados con registros en la ubicación y fecha (AAAA-MM-DD). */
    public static function listaChecadas(int $ubicacion, string $fecha): array
    {
        $db = \Config\Database::connect();
        $rows = $db->query("
            SELECT e.id,
                   TRIM(CONCAT_WS(' ', e.nombre, e.paterno, e.materno)) AS nombre,
                   e.fotos,
                   MIN(CASE WHEN a.id_status = 1 THEN a.hora END) AS primera_entrada,
                   MAX(CASE WHEN a.id_status = 2 THEN a.hora END) AS ultima_salida,
                   SUBSTRING_INDEX(GROUP_CONCAT(a.id_status ORDER BY a.hora DESC, a.id DESC), ',', 1) AS ultimo_status,
                   COUNT(*) AS registros
            FROM asistencias a
            JOIN empleados e ON e.id = a.id_empleado
            WHERE a.id_ubicacion = ? AND a.fecha = ?
            GROUP BY e.id, e.nombre, e.paterno, e.materno, e.fotos
            ORDER BY primera_entrada ASC, e.paterno ASC
        ", [$ubicacion, $fecha])->getResultArray();

        $dentro = 0;
        foreach ($rows as &$r) {
            $r['numero'] = str_pad((string)$r['id'], 6, '0', STR_PAD_LEFT);
            $r['dentro'] = (int)$r['ultimo_status'] === 1;
            if ($r['dentro']) $dentro++;
            unset($r['ultimo_status']);
        }
        unset($r);

        $srv = $db->query('SELECT servicio FROM servicios WHERE id = ?', [$ubicacion])->getRowArray();
        return [
            'ubicacion' => $srv['servicio'] ?? null,
            'fecha'     => $fecha,
            'total'     => count($rows),
            'dentro'    => $dentro,
            'fuera'     => count($rows) - $dentro,
            'data'      => $rows,
        ];
    }

    private function parametrosLista(): array
    {
        $ub    = (int)($this->request->getGet('ubicacion') ?? 0);
        $fecha = (string)($this->request->getGet('fecha') ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
            $fecha = (new \DateTime('now', new \DateTimeZone('America/Mexico_City')))->format('Y-m-d');
        }
        return [$ub, $fecha];
    }

    public function quienChecoKiosko()
    {
        if ($this->operador('quien_checo') === null) return $this->negado();
        [$ub, $fecha] = $this->parametrosLista();
        if ($ub <= 0) return $this->respond(['status' => 'error', 'message' => 'Falta la ubicación'], 422);
        return $this->respond(['status' => 'ok'] + self::listaChecadas($ub, $fecha));
    }

    public function quienChecoPanel()
    {
        [$ub, $fecha] = $this->parametrosLista();
        if ($ub <= 0) return $this->respond(['status' => 'error', 'message' => 'Falta la ubicación'], 422);
        return $this->respond(['status' => 'ok'] + self::listaChecadas($ub, $fecha));
    }

    /* ─────────────── Aprobación de incidencias ─────────────── */

    public function pendientes()
    {
        if ($this->operador('aprobar_incidencias') === null) return $this->negado();
        $res = (new IncidenciaModel())->listarPendientes();
        $base = rtrim(base_url(), '/') . '/';
        foreach ($res['data'] as &$r) {
            $r['comprobante_url'] = !empty($r['comprobante_ruta']) ? $base . ltrim($r['comprobante_ruta'], '/') : null;
        }
        unset($r);
        return $this->respond($res);
    }

    public function resolver($id = null)
    {
        $op = $this->operador('aprobar_incidencias');
        if ($op === null) return $this->negado();

        $tipo = (int)($this->request->getVar('tipo') ?? 0);
        if (!in_array($tipo, [1, 2], true)) {
            return $this->respond(['status' => 'error', 'message' => 'tipo debe ser 1 (aprobar) o 2 (rechazar)'], 422);
        }
        $comentario = trim((string)($this->request->getVar('comentario') ?? '')) ?: null;

        $db  = \Config\Database::connect();
        $inc = $db->query('SELECT id, activo FROM incidencias WHERE id = ?', [(int)$id])->getRowArray();
        if (!$inc) return $this->respond(['status' => 'error', 'message' => 'Incidencia no encontrada'], 404);
        if ((int)$inc['activo'] !== 0) return $this->respond(['status' => 'error', 'message' => 'Esa incidencia ya fue resuelta'], 409);

        // approved_by guarda el usuario SIAG del operador (si no tiene, su número de empleado)
        $u = $db->query('SELECT id FROM usuario WHERE id_empleado = ? AND is_deleted = 0 LIMIT 1', [$op])->getRowArray();
        $res = (new IncidenciaModel())->aprobar((int)$id, $tipo, $comentario, (int)($u['id'] ?? $op));

        AuditLibrary::log($op, $tipo === 1 ? 'APROBAR_INCIDENCIA' : 'RECHAZAR_INCIDENCIA', 'incidencias', (string)$id, ($tipo === 1 ? 'Aprobada' : 'Rechazada') . ' desde el kiosko');
        return $this->respond($res);
    }

    /* ─────────────── Alta de usuario del sistema desde la app ─────────────── */

    public function crearUsuario()
    {
        $op = $this->operador('alta_usuario');
        if ($op === null) return $this->negado();

        $idEmp  = (int)($this->request->getVar('id_empleado') ?? 0);
        $correo = trim((string)($this->request->getVar('correo') ?? ''));
        if ($idEmp <= 0) return $this->respond(['status' => 'error', 'message' => 'Falta el empleado'], 422);
        if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) return $this->respond(['status' => 'error', 'message' => 'Correo inválido'], 422);

        $db  = \Config\Database::connect();
        $emp = $db->query('SELECT nombre, paterno, materno FROM empleados WHERE id = ? AND estatus = 1 AND is_deleted = 0', [$idEmp])->getRowArray();
        if (!$emp) return $this->respond(['status' => 'error', 'message' => 'Empleado no encontrado'], 404);

        $model = new UsuarioSistemaModel();
        $chk = $model->vincularEmpleado(0, $idEmp);   // solo valida que no tenga ya un usuario
        if (($chk['status'] ?? '') !== 'ok') {
            return $this->respond(['status' => 'error', 'message' => $chk['message'] ?? 'Ese empleado ya tiene usuario'], 409);
        }

        $nombre = trim($emp['nombre']); $paterno = trim($emp['paterno']); $materno = trim((string)$emp['materno']);
        $userName = $model->generarUsername($nombre, $paterno, $materno);
        if (!empty($model->getUsr($userName)['data']))  return $this->respond(['status' => 'error', 'message' => 'El nombre de usuario ya está registrado'], 409);
        if (!empty($model->getCorreo($correo)['data'])) return $this->respond(['status' => 'error', 'message' => 'El correo ya está registrado'], 409);

        $password = random_int(100000, 999999);
        $res = $model->registro($nombre, $correo, $userName, $paterno, $materno, password_hash((string)$password, PASSWORD_ARGON2ID), 1, 3);
        if (($res['status'] ?? '') !== 'ok') return $this->respond($res, 500);
        $model->vincularEmpleado((int)$res['last_insert_id'], $idEmp);

        AuditLibrary::log($op, 'CREAR_USUARIO_SISTEMA', 'usuario', (string)($res['last_insert_id'] ?? ''), "Creó usuario {$userName} desde el kiosko (empleado {$idEmp})");

        return $this->respond([
            'status'   => 'ok',
            'mensaje'  => 'Usuario creado',
            'userName' => $userName,
            'password' => $password,
        ], 201);
    }
}
