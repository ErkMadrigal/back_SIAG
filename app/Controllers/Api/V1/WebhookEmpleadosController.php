<?php

namespace App\Controllers\Api\V1;

use CodeIgniter\RESTful\ResourceController;

/**
 * Webhook: la plataforma de empleados avisa de altas y cambios.
 *
 *   POST /api/v1/webhooks/empleados        header X-API-KEY = WEBHOOK_EMPLEADOS_KEY (.env)
 *
 * Cuerpo JSON: un empleado, o {"empleados":[ ... ]} (máx. 500):
 *   {
 *     "evento":     "empleado.creado" | "empleado.actualizado"   (opcional; ambos son "crear o actualizar")
 *     "numero_empleado": "032808",       número de empleado que asigna la otra plataforma (6 dígitos o sin ceros). ES el id de SIAG.
 *     "id_externo": "ABC-123",          id interno (uuid) del empleado en la otra plataforma (opcional)
 *     "curp":       "XXXX000000HXXXXX00",  obligatorio, 18 caracteres
 *     "nombre":     "JUAN", "paterno": "PEREZ", "materno": "LOPEZ",
 *                   (o solo "nombre_completo": "PEREZ LOPEZ JUAN", en orden paterno, materno, nombre(s); mejor mandarlos separados)
 *     "turno":      "12x12"              texto del turno: 12x12, 12 X 24, 24x24, 8x8, 07:00 a 19:00, 19:00 a 07:00 ...
 *                   (un turno NxN que no exista en el catálogo se da de alta solo; la respuesta trae "turno" y "horario")
 *                   (o "id_turno": 1367 si ya conocen el id del turno en SIAG)
 *     "foto":       base64 (o data-URI "data:image/jpeg;base64,...") jpg/png, máx. 5 MB   (opcional)
 *     "foto_url":   https://... que SIAG descarga (jpg/png, máx. 5 MB)                      (opcional, alternativa a "foto")
 *   }
 *   La foto se guarda como {CURP}.jpg|png y actualiza empleados.fotos, tanto en alta como en actualización.
 *   La respuesta trae "foto_guardada": true/false (y "aviso" si no se pudo guardar; el empleado se guarda igual).
 *   Cuidado con el tamaño: con lotes grandes mandar fotos por "foto_url" o en lotes chicos (límite del servidor por petición).
 *
 * Reglas:
 *  - Si viene numero_empleado, el empleado se crea con ESE id (no se usa el autoincremental). Si ese número ya
 *    existe con otra CURP, o la CURP ya existe con otro número, se rechaza con error (no se pisa nada).
 *  - Se busca por numero_empleado, luego id_externo y luego CURP. Si existe se actualizan SOLO nombre, apellidos y turno
 *    (si vienen). La ubicación, el estatus y el rostro enrolado se quedan en SIAG y nunca se tocan aquí.
 *  - Si no existe se crea activo y con el rostro SIN enrolar (la tablet lo manda a enrolarse).
 *  - WEBHOOK_NUMERO_MINIMO (.env): último número creado a mano en SIAG. Un empleado NUEVO con numero_empleado menor o
 *    igual a ese se rechaza (los existentes se siguen actualizando normal).
 *  - Es idempotente: mandar el mismo aviso dos veces no duplica nada.
 *  - Cada aviso queda en la bitácora webhook_empleados_log.
 *
 *   GET  /api/v1/webhooks/empleados/estado?curp=A,B&numero=033063&id_externo=uuid   (hasta 100)
 *        ¿ya tiene rostro enrolado? Regresa rostro_enrolado, rostro_origen ('app' | 'biometrico' | 'ambos': con qué se
 *        enroló; 'biometrico' = su primera marcación fue en un biométrico físico) y si ya fue confirmado como migrado.
 *   GET  /api/v1/webhooks/empleados/asistencias?numero=033063&periodo=hoy|semana|quincena|mes|rango[&desde=&hasta=&fecha=]
 *        entradas y salidas de UN empleado (identificado por numero, curp o id_externo) en el periodo pedido.
 *   POST /api/v1/webhooks/empleados/confirmar   {"empleados":[{"numero_empleado":"033063","curp":"..."}]}
 *        la otra plataforma confirma "ya lo tengo": SIAG marca la fecha (migrado_at). No borra nada.
 */
class WebhookEmpleadosController extends ResourceController
{
    protected $format = 'json';

    private function autorizado(): bool
    {
        $key = (string)env('WEBHOOK_EMPLEADOS_KEY', '');
        $rec = $this->request->getHeaderLine('X-API-KEY');
        return $key !== '' && $rec !== '' && hash_equals($key, $rec);
    }

    public function recibir()
    {
        if (!$this->autorizado()) {
            return $this->respond(['status' => 'error', 'message' => 'API Key inválida o no proporcionada'], 401);
        }

        $json = $this->request->getJSON(true);
        if (!is_array($json) || !$json) {
            return $this->respond(['status' => 'error', 'message' => 'Se esperaba un JSON con el empleado o con "empleados": [...]'], 422);
        }
        $items = isset($json['empleados']) && is_array($json['empleados']) ? $json['empleados'] : [$json];
        if (count($items) > 500) {
            return $this->respond(['status' => 'error', 'message' => 'Máximo 500 empleados por aviso'], 422);
        }

        $db   = \Config\Database::connect();
        $ip   = $this->request->getIPAddress();
        $hoy  = (new \DateTime('now', new \DateTimeZone('America/Mexico_City')))->format('Y-m-d');
        $admin = $db->query(
            'SELECT u.id FROM usuario u INNER JOIN rol_sistema rs ON rs.id = u.id_rol_sistema
             WHERE u.estatus = 1 AND u.is_deleted = 0 ORDER BY rs.nivel ASC, u.id ASC LIMIT 1'
        )->getRowArray();
        $creadoPor = (int)($admin['id'] ?? 0);

        $res = []; $resumen = ['creados' => 0, 'actualizados' => 0, 'errores' => 0];
        foreach ($items as $i => $it) {
            $r = is_array($it) ? $this->procesar($db, $it, $hoy, $creadoPor) : ['resultado' => 'error', 'mensaje' => 'Elemento inválido'];
            $r['indice'] = $i;
            if (is_array($it) && isset($it['id_externo'])) $r['id_externo'] = (string)$it['id_externo'];
            $this->bitacora($db, $ip, is_array($it) ? $it : [], $r);
            if ($r['resultado'] === 'creado') $resumen['creados']++;
            elseif ($r['resultado'] === 'actualizado') $resumen['actualizados']++;
            else $resumen['errores']++;
            $res[] = $r;
        }

        return $this->respond(['status' => 'ok', 'resumen' => $resumen, 'data' => $res]);
    }

    /**
     * POST /api/v1/webhooks/empleados/editar   (también PUT / PATCH)   header X-API-KEY = WEBHOOK_EMPLEADOS_KEY
     *
     * Edita un empleado que YA existe (nunca crea). Un empleado, o {"empleados":[ ... ]} (máx. 500).
     * Cómo se identifica (el primero que venga):  numero_empleado  |  id_externo  |  curp_actual
     * Solo se cambia lo que se manda; lo que no viene no se toca. Campos editables:
     *   nombre, paterno, materno   (o nombre_completo "PATERNO MATERNO NOMBRE(S)")
     *   curp            la CURP NUEVA (18 caracteres; si ya la tiene otro empleado se rechaza)
     *   rfc, nss
     *   turno ("12x12", "24 X 24"...) o id_turno
     *   estatus         "activo" | "inactivo"  (o 1 | 0, true | false)
     *   id_ubicacion_principal   id del servicio
     *   acceso_biometrico        1 | 0
     *   id_externo, id_biometrico
     *   foto (base64) o foto_url
     * La respuesta trae "cambios": {campo: {antes, despues}} con lo que realmente cambió ("sin_cambios" si no hubo nada).
     * Cada aviso queda en la bitácora webhook_empleados_log.
     */
    public function editar()
    {
        if (!$this->autorizado()) {
            return $this->respond(['status' => 'error', 'message' => 'API Key inválida o no proporcionada'], 401);
        }
        $json = $this->request->getJSON(true);
        if (!is_array($json) || !$json) {
            return $this->respond(['status' => 'error', 'message' => 'Se esperaba un JSON con el empleado o con "empleados": [...]'], 422);
        }
        $items = isset($json['empleados']) && is_array($json['empleados']) ? $json['empleados'] : [$json];
        if (count($items) > 500) {
            return $this->respond(['status' => 'error', 'message' => 'Máximo 500 empleados por aviso'], 422);
        }

        @set_time_limit(0);   // lotes con fotos por foto_url: cada descarga tarda; que PHP no corte a medias
        $db = \Config\Database::connect();
        $ip = $this->request->getIPAddress();
        $res = []; $resumen = ['editados' => 0, 'sin_cambios' => 0, 'errores' => 0];
        foreach ($items as $i => $it) {
            if (is_array($it) && empty($it['evento'])) $it['evento'] = 'empleado.editado';
            $r = is_array($it) ? $this->editarUno($db, $it) : ['resultado' => 'error', 'mensaje' => 'Elemento inválido'];
            $r['indice'] = $i;
            $this->bitacora($db, $ip, is_array($it) ? $it : [], $r);
            if ($r['resultado'] === 'editado') $resumen['editados']++;
            elseif ($r['resultado'] === 'sin_cambios') $resumen['sin_cambios']++;
            else $resumen['errores']++;
            $res[] = $r;
        }
        return $this->respond(['status' => 'ok', 'resumen' => $resumen, 'data' => $res]);
    }

    private function editarUno($db, array $it): array
    {
        try {
            // ── Quién es ──
            $numRaw = $it['numero_empleado'] ?? ($it['numero'] ?? null);
            $idExt  = isset($it['id_externo']) && $it['id_externo'] !== '' ? mb_substr((string)$it['id_externo'], 0, 60) : null;
            $curpAct = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($it['curp_actual'] ?? '')));
            $emp = null;
            if ($numRaw !== null && trim((string)$numRaw) !== '') {
                $n = (int)preg_replace('/\D/', '', (string)$numRaw);
                if ($n <= 0) return ['resultado' => 'error', 'mensaje' => 'numero_empleado inválido'];
                $emp = $db->query('SELECT * FROM empleados WHERE id = ? LIMIT 1', [$n])->getRowArray();
            } elseif ($idExt !== null) {
                $emp = $db->query('SELECT * FROM empleados WHERE id_externo = ? ORDER BY is_deleted ASC, id DESC LIMIT 1', [$idExt])->getRowArray();
            } elseif ($curpAct !== '') {
                $emp = $db->query('SELECT * FROM empleados WHERE curp = ? ORDER BY is_deleted ASC, id DESC LIMIT 1', [$curpAct])->getRowArray();
            } else {
                return ['resultado' => 'error', 'mensaje' => 'Manda numero_empleado, id_externo o curp_actual para identificar al empleado'];
            }
            if (!$emp) return ['resultado' => 'error', 'mensaje' => 'No se encontró el empleado'];
            $id = (int)$emp['id'];
            $eliminado = (int)($emp['is_deleted'] ?? 0) === 1;
            $col = fn(string $c) => $db->fieldExists($c, 'empleados');
            $set = []; $aviso = null;

            // ── Nombre ──
            $tieneNombre = array_key_exists('nombre', $it) || array_key_exists('paterno', $it) || array_key_exists('materno', $it);
            if (!$tieneNombre && trim((string)($it['nombre_completo'] ?? '')) !== '') {
                [$n1, $p1, $m1] = $this->partirNombre((string)$it['nombre_completo']);
                $it['nombre'] = $n1; $it['paterno'] = $p1; $it['materno'] = $m1;
            }
            if (array_key_exists('nombre', $it)) {
                $v = trim((string)$it['nombre']);
                if ($v === '') return ['resultado' => 'error', 'mensaje' => 'El nombre no puede ir vacío', 'id' => $id];
                $set['nombre'] = $v;
            }
            if (array_key_exists('paterno', $it)) {
                $v = trim((string)$it['paterno']);
                if ($v === '') return ['resultado' => 'error', 'mensaje' => 'El apellido paterno no puede ir vacío', 'id' => $id];
                $set['paterno'] = $v;
            }
            if (array_key_exists('materno', $it)) $set['materno'] = trim((string)$it['materno']);   // puede ir vacío

            // ── CURP nueva ──
            $curpFinal = strtoupper((string)$emp['curp']);
            if (array_key_exists('curp', $it) && trim((string)$it['curp']) !== '') {
                $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$it['curp']));
                if (strlen($c) !== 18) return ['resultado' => 'error', 'mensaje' => 'CURP inválida (debe tener 18 caracteres)', 'id' => $id];
                $otro = $db->query('SELECT id FROM empleados WHERE curp = ? AND id <> ? AND is_deleted = 0 LIMIT 1', [$c, $id])->getRowArray();
                if ($otro) return ['resultado' => 'error', 'mensaje' => 'Esa CURP ya la tiene el empleado ' . str_pad((string)$otro['id'], 6, '0', STR_PAD_LEFT), 'id' => $id];
                $set['curp'] = $c; $curpFinal = $c;
            }

            // ── RFC / NSS ──
            foreach (['rfc', 'nss'] as $k) {
                if (array_key_exists($k, $it) && $col($k)) $set[$k] = strtoupper(mb_substr(trim((string)$it[$k]), 0, 20));
            }

            // ── Turno ──
            $turno = isset($it['id_turno']) && (int)$it['id_turno'] > 0 ? (int)$it['id_turno'] : null;
            if ($turno === null && trim((string)($it['turno'] ?? '')) !== '') {
                $turno = $this->turnoPorTexto($db, (string)$it['turno']);
                if ($turno === null) $aviso = 'Turno no reconocido: "' . mb_substr((string)$it['turno'], 0, 40) . '". No se cambió el turno.';
            }
            if ($turno !== null) $set['id_turno'] = $turno;

            // ── Activo / inactivo ──
            if (array_key_exists('estatus', $it)) {
                $e = $it['estatus'];
                $t = is_string($e) ? strtolower(trim($e)) : $e;
                if (in_array($t, [1, '1', true, 'activo', 'alta', 'true'], true))       $set['estatus'] = 1;
                elseif (in_array($t, [0, '0', false, 'inactivo', 'baja', 'false'], true)) $set['estatus'] = 0;
                else return ['resultado' => 'error', 'mensaje' => 'estatus inválido: usa "activo" o "inactivo" (o 1 / 0)', 'id' => $id];
            }
            // Un empleado dado de baja (is_deleted = 1) solo se puede editar para reactivarlo: estatus "activo".
            if ($eliminado) {
                if (($set['estatus'] ?? null) !== 1) {
                    return ['resultado' => 'error', 'mensaje' => 'El empleado está dado de baja. Manda "estatus":"activo" para reactivarlo', 'id' => $id];
                }
                $otroAct = $db->query('SELECT id FROM empleados WHERE curp = ? AND id <> ? AND is_deleted = 0 LIMIT 1', [$curpFinal, $id])->getRowArray();
                if ($otroAct) {
                    return ['resultado' => 'error', 'mensaje' => 'No se puede reactivar: la CURP ya la tiene el empleado activo ' . str_pad((string)$otroAct['id'], 6, '0', STR_PAD_LEFT) . '. Edita o da de baja ese primero', 'id' => $id];
                }
                $set['is_deleted'] = 0;
                if ($col('deleted_at')) $set['deleted_at'] = null;
                if ($col('deleted_by')) $set['deleted_by'] = null;
                if ($col('acceso_biometrico') && !array_key_exists('acceso_biometrico', $it)) $set['acceso_biometrico'] = 1;
                $aviso = $aviso ?? 'Empleado reactivado (estaba dado de baja).';
            }

            // ── Servicio principal ──
            if (array_key_exists('id_ubicacion_principal', $it) && $col('id_ubicacion_principal')) {
                $s = (int)$it['id_ubicacion_principal'];
                if ($s <= 0 || !$db->query('SELECT id FROM servicios WHERE id = ? LIMIT 1', [$s])->getRowArray()) {
                    return ['resultado' => 'error', 'mensaje' => 'id_ubicacion_principal: ese servicio no existe', 'id' => $id];
                }
                $set['id_ubicacion_principal'] = $s;
            }

            // ── Acceso biométrico ──
            if (array_key_exists('acceso_biometrico', $it) && $col('acceso_biometrico')) {
                $a = $it['acceso_biometrico'];
                $set['acceso_biometrico'] = in_array(is_string($a) ? strtolower(trim($a)) : $a, [1, '1', true, 'true', 'si', 'sí'], true) ? 1 : 0;
            }

            // ── Identificadores externos ──
            if ($idExt !== null && $col('id_externo') && ($emp['id_externo'] ?? null) !== $idExt && isset($it['numero_empleado'])) {
                $otro = $db->query('SELECT id FROM empleados WHERE id_externo = ? AND id <> ? LIMIT 1', [$idExt, $id])->getRowArray();
                if ($otro) return ['resultado' => 'error', 'mensaje' => 'Ese id_externo ya lo tiene otro empleado', 'id' => $id];
                $set['id_externo'] = $idExt;
            }
            if (array_key_exists('id_biometrico', $it) && $col('id_biometrico')) {
                $b = mb_substr(trim((string)$it['id_biometrico']), 0, 40);
                if ($b !== '') {
                    $otro = $db->query('SELECT id FROM empleados WHERE id_biometrico = ? AND id <> ? LIMIT 1', [$b, $id])->getRowArray();
                    if ($otro) return ['resultado' => 'error', 'mensaje' => 'Ese id_biometrico ya lo tiene el empleado ' . str_pad((string)$otro['id'], 6, '0', STR_PAD_LEFT), 'id' => $id];
                }
                $set['id_biometrico'] = $b === '' ? null : $b;
            }

            // ── Foto ──
            $fotoGuardada = false;
            if (!empty($it['foto']) || !empty($it['foto_url'])) {
                [$urlFoto, $avisoFoto] = $this->guardarFoto($it, $curpFinal);
                if ($urlFoto !== null) { $set['fotos'] = $urlFoto; $fotoGuardada = true; }
                $aviso = $aviso ?? $avisoFoto;
            }

            // ── Solo lo que de verdad cambió ──
            $cambios = [];
            foreach ($set as $c => $nuevo) {
                $antes = $emp[$c] ?? null;
                if ((string)$antes === (string)$nuevo) { unset($set[$c]); continue; }
                $cambios[$c] = ['antes' => $antes, 'despues' => $nuevo];
            }
            if (!$set) {
                return ['resultado' => 'sin_cambios', 'aviso' => $aviso, 'id' => $id, 'numero_empleado' => str_pad((string)$id, 6, '0', STR_PAD_LEFT)];
            }
            $set['updated_at'] = \App\Libraries\TiempoLibrary::ahora();
            $db->table('empleados')->where('id', $id)->update($set);
            if ($eliminado) {
                try {
                    $db->query("UPDATE baja_empleado SET status = 'cancelado'
                                WHERE id = (SELECT id2 FROM (SELECT id AS id2 FROM baja_empleado WHERE id_empleado = ? ORDER BY fecha_efectiva DESC, id DESC LIMIT 1) x)", [$id]);
                } catch (\Throwable $e) { log_message('error', 'Webhook editar: no se pudo cancelar la baja de ' . $id . ': ' . $e->getMessage()); }
            }

            $r = $this->ficha($db, $id, 'editado', $aviso, $fotoGuardada);
            $r['cambios'] = $cambios;
            return $r;
        } catch (\Throwable $e) {
            log_message('error', 'Webhook editar empleado: ' . $e->getMessage());
            if ($m = $this->mensajeDuplicado($e)) return ['resultado' => 'error', 'mensaje' => $m];
            return ['resultado' => 'error', 'mensaje' => 'Error al guardar el cambio'];
        }
    }

    /** Traduce el error 1062 (llave duplicada) a un mensaje que la otra plataforma pueda entender. */
    private function mensajeDuplicado(\Throwable $e): ?string
    {
        $m = $e->getMessage();
        if ((int)$e->getCode() !== 1062 && stripos($m, 'Duplicate entry') === false) return null;
        if (stripos($m, 'uq_empleados_curp_activo') !== false) return 'Ya existe un empleado activo con esa CURP. Usa su numero_empleado o curp_actual para editarlo';
        if (stripos($m, "'PRIMARY'") !== false) return 'Ese numero_empleado ya está en uso por otro empleado';
        if (stripos($m, 'id_externo') !== false) return 'Ese id_externo ya está ligado a otro empleado';
        return 'Dato duplicado: ya existe un empleado con ese valor';
    }

    private function procesar($db, array $it, string $hoy, int $creadoPor): array
    {
        try {
            $curp = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($it['curp'] ?? '')));
            if (strlen($curp) !== 18) return ['resultado' => 'error', 'mensaje' => 'CURP inválida (debe tener 18 caracteres)'];

            $idExt   = isset($it['id_externo']) && $it['id_externo'] !== '' ? mb_substr((string)$it['id_externo'], 0, 60) : null;
            $nombre  = trim((string)($it['nombre'] ?? ''));
            $paterno = trim((string)($it['paterno'] ?? ''));
            $materno = trim((string)($it['materno'] ?? ''));
            if ($paterno === '' && $materno === '' && trim((string)($it['nombre_completo'] ?? '')) !== '') {
                [$nombre, $paterno, $materno] = $this->partirNombre((string)$it['nombre_completo']);
            }

            $aviso = null;
            $turno = isset($it['id_turno']) && (int)$it['id_turno'] > 0 ? (int)$it['id_turno'] : null;
            if ($turno === null && trim((string)($it['turno'] ?? '')) !== '') {
                $turno = $this->turnoPorTexto($db, (string)$it['turno']);
                if ($turno === null) $aviso = 'Turno no reconocido: "' . mb_substr((string)$it['turno'], 0, 40) . '". Se guardó sin turno.';
            }

            // Número de empleado que asigna la otra plataforma (acepta "032808", "32808" o 32808)
            $num = null;
            $numRaw = $it['numero_empleado'] ?? ($it['numero'] ?? null);
            if ($numRaw !== null && trim((string)$numRaw) !== '') {
                $d = preg_replace('/\D/', '', (string)$numRaw);
                $num = $d !== '' ? (int)$d : 0;
                if ($num <= 0) return ['resultado' => 'error', 'mensaje' => 'numero_empleado inválido'];
            }

            $emp = null;
            if ($num !== null) $emp = $db->query('SELECT id, curp, id_externo FROM empleados WHERE id = ? LIMIT 1', [$num])->getRowArray();
            if (!$emp && $idExt !== null) $emp = $db->query('SELECT id, curp, id_externo FROM empleados WHERE id_externo = ? LIMIT 1', [$idExt])->getRowArray();
            if (!$emp) $emp = $db->query('SELECT id, curp, id_externo FROM empleados WHERE curp = ? AND is_deleted = 0 ORDER BY id DESC LIMIT 1', [$curp])->getRowArray();

            if ($emp) {
                if (strtoupper((string)$emp['curp']) !== $curp) {
                    return ['resultado' => 'error', 'mensaje' => 'Ese número o id_externo ya pertenece a otro empleado con distinta CURP', 'id' => (int)$emp['id']];
                }
                if ($num !== null && (int)$emp['id'] !== $num) {
                    return ['resultado' => 'error', 'mensaje' => 'La CURP ya existe en SIAG con el número ' . str_pad((string)$emp['id'], 6, '0', STR_PAD_LEFT) . ', distinto al enviado', 'id' => (int)$emp['id']];
                }
                $set = ['updated_at' => \App\Libraries\TiempoLibrary::ahora()];
                if ($nombre !== '')  $set['nombre']  = $nombre;
                if ($paterno !== '') $set['paterno'] = $paterno;
                if ($materno !== '') $set['materno'] = $materno;
                if ($turno !== null) $set['id_turno'] = $turno;
                if ($idExt !== null && ($emp['id_externo'] === null || $emp['id_externo'] === '')) $set['id_externo'] = $idExt;
                [$urlFoto, $avisoFoto] = $this->guardarFoto($it, $curp);
                if ($urlFoto !== null) $set['fotos'] = $urlFoto;
                $aviso = $aviso ?? $avisoFoto;
                $db->table('empleados')->where('id', (int)$emp['id'])->update($set);
                return $this->ficha($db, (int)$emp['id'], 'actualizado', $aviso, $urlFoto !== null);
            }

            if ($nombre === '' || $paterno === '') return ['resultado' => 'error', 'mensaje' => 'Para crear un empleado se requiere nombre y paterno'];

            // Números hasta WEBHOOK_NUMERO_MINIMO son de SIAG (último creado a mano): no se asignan a empleados nuevos
            $piso = (int)env('WEBHOOK_NUMERO_MINIMO', 0);
            if ($num !== null && $piso > 0 && $num <= $piso) {
                return ['resultado' => 'error', 'mensaje' => 'El número ' . str_pad((string)$num, 6, '0', STR_PAD_LEFT) . ' está reservado (SIAG llegó hasta el ' . str_pad((string)$piso, 6, '0', STR_PAD_LEFT) . '). Usa un número mayor.'];
            }

            $fila = [
                'nombre' => $nombre, 'paterno' => $paterno, 'materno' => $materno, 'curp' => $curp,
                'id_turno' => $turno,
                'estatus' => 1, 'acceso_biometrico' => 1, 'is_deleted' => 0,
                'created_by' => $creadoPor, 'id_externo' => $idExt,
            ];
            // Columnas viejas (ya sin uso): solo se llenan si todavía existen en la tabla
            $viejas = ['rfc' => '', 'nss' => '', 'CP_fiscal' => '00000', 'alergias' => 'N/A',
                       'telefonoEmergencia' => '', 'nombreEmergencia' => '', 'fecha_ingreso' => $hoy, 'fecha_efectiva' => $hoy];
            foreach ($viejas as $col => $val) { if ($db->fieldExists($col, 'empleados')) $fila[$col] = $val; }
            if ($num !== null) $fila['id'] = $num;   // el número lo asigna la otra plataforma
            [$urlFoto, $avisoFoto] = $this->guardarFoto($it, $curp);
            if ($urlFoto !== null) $fila['fotos'] = $urlFoto;
            $aviso = $aviso ?? $avisoFoto;
            $db->table('empleados')->insert($fila);
            $id = $num !== null ? $num : (int)$db->insertID();
            if ($id <= 0) return ['resultado' => 'error', 'mensaje' => 'No se pudo crear el empleado'];
            return $this->ficha($db, $id, 'creado', $aviso, $urlFoto !== null);
        } catch (\Throwable $e) {
            log_message('error', 'Webhook empleados: ' . $e->getMessage());
            if ($m = $this->mensajeDuplicado($e)) return ['resultado' => 'error', 'mensaje' => $m];
            return ['resultado' => 'error', 'mensaje' => 'Error al guardar (¿falta correr migracion_webhook_empleados.sql?)'];
        }
    }


    /** Lee listas separadas por comas del query string. */
    private function lista(string $k): array
    {
        $v = trim((string)($this->request->getGet($k) ?? ''));
        return $v === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $v)), fn($x) => $x !== ''));
    }

    /** GET estado: ¿ya tiene rostro enrolado? (por CURP, número de empleado o id_externo; una o varias) */
    public function estado()
    {
        if (!$this->autorizado()) return $this->respond(['status' => 'error', 'message' => 'API Key inválida o no proporcionada'], 401);

        $curps = array_map(fn($c) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c)), $this->lista('curp'));
        $nums  = array_values(array_filter(array_map(fn($n) => (int)preg_replace('/\D/', '', $n), $this->lista('numero'))));
        $exts  = $this->lista('id_externo');
        if (!$curps && !$nums && !$exts) {
            return $this->respond(['status' => 'error', 'message' => 'Manda curp, numero o id_externo (uno o varios separados por coma)'], 422);
        }
        if (count($curps) + count($nums) + count($exts) > 100) {
            return $this->respond(['status' => 'error', 'message' => 'Máximo 100 por consulta'], 422);
        }

        try {
            $db = \Config\Database::connect();
            $b = $db->table('empleados e')
                ->select("e.id, e.curp, e.id_externo, CONCAT_WS(' ', e.paterno, e.materno, e.nombre) AS nombre_completo, e.rostro_enrolado, e.migrado_at, " . \App\Libraries\RostroOrigenLibrary::sel($db, 'e') . " AS rostro_origen", false)
                ->where('e.is_deleted', 0)->groupStart();
            $primero = true;
            foreach ([['e.id', $nums], ['e.curp', $curps], ['e.id_externo', $exts]] as [$col, $vals]) {
                if (!$vals) continue;
                $primero ? $b->whereIn($col, $vals) : $b->orWhereIn($col, $vals);
                $primero = false;
            }
            $rows = $b->groupEnd()->get()->getResultArray();
        } catch (\Throwable $e) {
            log_message('error', 'Webhook estado: ' . $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => 'No se pudo consultar (¿falta correr migracion_webhook_empleados_2.sql?)'], 500);
        }

        $hallados = []; $data = [];
        foreach ($rows as $r) {
            $hallados['n:' . (int)$r['id']] = 1; $hallados['c:' . strtoupper((string)$r['curp'])] = 1;
            if ($r['id_externo'] !== null) $hallados['e:' . $r['id_externo']] = 1;
            $data[] = [
                'numero_empleado' => str_pad((string)$r['id'], 6, '0', STR_PAD_LEFT),
                'id_externo'      => $r['id_externo'],
                'curp'            => $r['curp'],
                'nombre_completo' => $r['nombre_completo'],
                'rostro_enrolado' => (int)$r['rostro_enrolado'] === 1,
                'rostro_origen'   => $r['rostro_origen'] ?? null,   // 'app' | 'biometrico' | 'ambos' | null
                'migrado'         => !empty($r['migrado_at']),
                'migrado_at'      => $r['migrado_at'],
            ];
        }
        $no = [];
        foreach ($nums as $n)   if (!isset($hallados['n:' . $n])) $no[] = str_pad((string)$n, 6, '0', STR_PAD_LEFT);
        foreach ($curps as $c)  if (!isset($hallados['c:' . $c])) $no[] = $c;
        foreach ($exts as $x)   if (!isset($hallados['e:' . $x])) $no[] = $x;

        return $this->respond(['status' => 'ok', 'total' => count($data), 'data' => $data, 'no_encontrados' => $no]);
    }

    /** GET asistencias: entradas y salidas de un empleado (hoy, semana, quincena, mes o rango de fechas). */
    public function asistencias()
    {
        if (!$this->autorizado()) return $this->respond(['status' => 'error', 'message' => 'API Key inválida o no proporcionada'], 401);

        $g = fn($k) => trim((string)($this->request->getGet($k) ?? ''));
        $numero = (int)preg_replace('/\D/', '', $g('numero'));
        $curp   = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $g('curp')));
        $ext    = $g('id_externo');
        if ($numero <= 0 && $curp === '' && $ext === '') {
            return $this->respond(['status' => 'error', 'message' => 'Manda numero, curp o id_externo del empleado'], 422);
        }

        // ── Periodo (fechas en hora de México) ──
        $tz  = new \DateTimeZone('America/Mexico_City');
        $ref = $g('fecha') !== '' ? \DateTime::createFromFormat('Y-m-d', $g('fecha'), $tz) : new \DateTime('now', $tz);
        if (!$ref) return $this->respond(['status' => 'error', 'message' => 'fecha inválida (usa AAAA-MM-DD)'], 422);
        $periodo = strtolower($g('periodo') ?: 'hoy');
        $d = clone $ref; $h = clone $ref;
        switch ($periodo) {
            case 'hoy': break;
            case 'semana':   // lunes a domingo de la semana de la fecha
                $d->modify('monday this week'); $h = (clone $d)->modify('+6 days');
                if ($ref->format('N') === '7') { $d = (clone $ref)->modify('-6 days'); $h = clone $ref; }
                break;
            case 'quincena': // 1 al 15, o 16 al último día del mes
                if ((int)$ref->format('j') <= 15) { $d->setDate((int)$ref->format('Y'), (int)$ref->format('n'), 1); $h->setDate((int)$ref->format('Y'), (int)$ref->format('n'), 15); }
                else { $d->setDate((int)$ref->format('Y'), (int)$ref->format('n'), 16); $h->modify('last day of this month'); }
                break;
            case 'mes': $d->modify('first day of this month'); $h->modify('last day of this month'); break;
            case 'rango':
                $d = \DateTime::createFromFormat('Y-m-d', $g('desde'), $tz); $h = \DateTime::createFromFormat('Y-m-d', $g('hasta'), $tz);
                if (!$d || !$h) return $this->respond(['status' => 'error', 'message' => 'Para periodo=rango manda desde y hasta (AAAA-MM-DD)'], 422);
                break;
            default: return $this->respond(['status' => 'error', 'message' => 'periodo debe ser hoy, semana, quincena, mes o rango'], 422);
        }
        if ($h < $d) return $this->respond(['status' => 'error', 'message' => 'hasta no puede ser anterior a desde'], 422);
        if ($d->diff($h)->days > 92) return $this->respond(['status' => 'error', 'message' => 'El rango máximo es de 93 días'], 422);
        $desde = $d->format('Y-m-d'); $hasta = $h->format('Y-m-d');

        try {
            $db = \Config\Database::connect();
            if ($numero > 0)       $emp = $db->query('SELECT id, curp, id_externo, paterno, materno, nombre FROM empleados WHERE id = ? AND is_deleted = 0', [$numero])->getRowArray();
            elseif ($ext !== '')   $emp = $db->query('SELECT id, curp, id_externo, paterno, materno, nombre FROM empleados WHERE id_externo = ? AND is_deleted = 0', [$ext])->getRowArray();
            else                   $emp = $db->query('SELECT id, curp, id_externo, paterno, materno, nombre FROM empleados WHERE curp = ? AND is_deleted = 0 ORDER BY id DESC LIMIT 1', [$curp])->getRowArray();
            if (!$emp) return $this->respond(['status' => 'error', 'message' => 'Empleado no encontrado'], 404);

            $rows = $db->query(
                "SELECT a.fecha, a.hora, a.id_status, a.estado_entrada, a.minutos_retardo, a.estado_salida, s.servicio
                 FROM asistencias a
                 LEFT JOIN servicios s ON s.id = a.id_ubicacion
                 WHERE a.id_empleado = ? AND a.fecha BETWEEN ? AND ?
                 ORDER BY a.fecha, a.hora, a.id", [(int)$emp['id'], $desde, $hasta]
            )->getResultArray();
        } catch (\Throwable $e) {
            log_message('error', 'Webhook asistencias: ' . $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => 'No se pudo consultar'], 500);
        }

        $mov = []; $dias = []; $res = ['entradas' => 0, 'salidas' => 0, 'retardos' => 0, 'salidas_anticipadas' => 0];
        foreach ($rows as $r) {
            $esEntrada = (int)$r['id_status'] === 1;
            $esEntrada ? $res['entradas']++ : $res['salidas']++;
            if ($esEntrada && in_array($r['estado_entrada'], ['retardo_leve', 'retardo_grave'], true)) $res['retardos']++;
            if (!$esEntrada && $r['estado_salida'] === 'anticipada') $res['salidas_anticipadas']++;
            $dias[$r['fecha']] = 1;
            $mov[] = [
                'fecha'           => $r['fecha'],
                'hora'            => $r['hora'],
                'tipo'            => $esEntrada ? 'entrada' : 'salida',
                'estado'          => $esEntrada ? $r['estado_entrada'] : $r['estado_salida'],
                'minutos_retardo' => $esEntrada ? (int)$r['minutos_retardo'] : null,
                'servicio'        => $r['servicio'],
            ];
        }
        $res['dias_con_registro'] = count($dias);

        return $this->respond([
            'status'   => 'ok',
            'empleado' => [
                'numero_empleado' => str_pad((string)$emp['id'], 6, '0', STR_PAD_LEFT),
                'id_externo'      => $emp['id_externo'],
                'curp'            => $emp['curp'],
                'nombre_completo' => trim($emp['paterno'] . ' ' . $emp['materno'] . ' ' . $emp['nombre']),
            ],
            'periodo'  => ['tipo' => $periodo, 'desde' => $desde, 'hasta' => $hasta],
            'resumen'  => $res,
            'data'     => $mov,
        ]);
    }

    /** POST confirmar: la otra plataforma avisa "ya tengo los datos de este empleado". No borra nada en SIAG. */
    public function confirmar()
    {
        if (!$this->autorizado()) return $this->respond(['status' => 'error', 'message' => 'API Key inválida o no proporcionada'], 401);

        $json = $this->request->getJSON(true);
        if (!is_array($json) || !$json) return $this->respond(['status' => 'error', 'message' => 'Se esperaba un JSON con el empleado o con "empleados": [...]'], 422);
        $items = isset($json['empleados']) && is_array($json['empleados']) ? $json['empleados'] : [$json];
        if (count($items) > 500) return $this->respond(['status' => 'error', 'message' => 'Máximo 500 por aviso'], 422);

        $db = \Config\Database::connect(); $ip = $this->request->getIPAddress();
        $res = []; $resumen = ['confirmados' => 0, 'ya_confirmados' => 0, 'errores' => 0];
        foreach ($items as $i => $it) {
            $r = is_array($it) ? $this->confirmarUno($db, $it) : ['resultado' => 'error', 'mensaje' => 'Elemento inválido'];
            $r['indice'] = $i;
            $this->bitacora($db, $ip, is_array($it) ? $it + ['evento' => 'confirmar'] : [], $r);
            if ($r['resultado'] === 'confirmado') $resumen['confirmados']++;
            elseif ($r['resultado'] === 'ya_confirmado') $resumen['ya_confirmados']++;
            else $resumen['errores']++;
            $res[] = $r;
        }
        return $this->respond(['status' => 'ok', 'resumen' => $resumen, 'data' => $res]);
    }

    private function confirmarUno($db, array $it): array
    {
        try {
            $curp = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($it['curp'] ?? '')));
            $num  = (int)preg_replace('/\D/', '', (string)($it['numero_empleado'] ?? ($it['numero'] ?? '')));
            $ext  = isset($it['id_externo']) ? trim((string)$it['id_externo']) : '';
            if ($curp === '' && $num <= 0 && $ext === '') return ['resultado' => 'error', 'mensaje' => 'Manda numero_empleado, curp o id_externo'];

            $emp = null;
            if ($num > 0)  $emp = $db->query('SELECT id, curp, id_externo, migrado_at FROM empleados WHERE id = ? AND is_deleted = 0', [$num])->getRowArray();
            if (!$emp && $ext !== '')  $emp = $db->query('SELECT id, curp, id_externo, migrado_at FROM empleados WHERE id_externo = ? AND is_deleted = 0', [$ext])->getRowArray();
            if (!$emp && $curp !== '') $emp = $db->query('SELECT id, curp, id_externo, migrado_at FROM empleados WHERE curp = ? AND is_deleted = 0 ORDER BY id DESC LIMIT 1', [$curp])->getRowArray();
            if (!$emp) return ['resultado' => 'no_encontrado', 'mensaje' => 'No existe ese empleado en SIAG'];
            if ($curp !== '' && strtoupper((string)$emp['curp']) !== $curp) return ['resultado' => 'error', 'mensaje' => 'Los datos enviados apuntan a empleados distintos', 'id' => (int)$emp['id']];

            $base = ['numero_empleado' => str_pad((string)$emp['id'], 6, '0', STR_PAD_LEFT)];
            if (!empty($emp['migrado_at'])) return $base + ['resultado' => 'ya_confirmado', 'migrado_at' => $emp['migrado_at'], 'id' => (int)$emp['id']];

            $ahora = \App\Libraries\TiempoLibrary::ahora();
            $db->table('empleados')->where('id', (int)$emp['id'])->update(['migrado_at' => $ahora]);
            return $base + ['resultado' => 'confirmado', 'migrado_at' => $ahora, 'id' => (int)$emp['id']];
        } catch (\Throwable $e) {
            log_message('error', 'Webhook confirmar: ' . $e->getMessage());
            return ['resultado' => 'error', 'mensaje' => 'Error al guardar (¿falta correr migracion_webhook_empleados_2.sql?)'];
        }
    }

    /** "12x12", "12 X 12", "24*24", "07:00 a 19:00"... -> id del turno en el catálogo (o null si no coincide). */
    private function turnoPorTexto($db, string $texto): ?int
    {
        $norm = fn(string $t) => preg_replace('/[^A-Z0-9:]/', '', str_replace('*', 'X', strtoupper($t)));
        $buscado = $norm($texto);
        if ($buscado === '') return null;
        try {
            foreach ($db->query('SELECT id, valor FROM multicatalogo WHERE id_catalogo = 7')->getResultArray() as $r) {
                if ($norm((string)$r['valor']) === $buscado) return (int)$r['id'];
            }
        } catch (\Throwable $e) { /* sin catálogo: se usa el respaldo */ }
        $respaldo = ['12X12' => 1382, '12X24' => 1398, '24X24' => 1367, '07:00A19:00' => 1399, '19:00A07:00' => 1400];
        if (isset($respaldo[$buscado])) return $respaldo[$buscado];

        // Turno tipo "8x8", "8 X 16", "48x48" que aún no está en el catálogo: se da de alta ("8 X 8") y se usa
        if (preg_match('/^(\d{1,2})X(\d{1,2})$/', $buscado, $m) && (int)$m[1] > 0 && (int)$m[1] <= 48 && (int)$m[2] <= 96) {
            $valor = (int)$m[1] . ' X ' . (int)$m[2];
            try {
                $r = (new \App\Models\CatalogoModel())->newMultiCatalogo(7, $valor, 'Alta automática desde el webhook de empleados');
                if (($r['status'] ?? '') === 'ok' && !empty($r['last_insert_id'])) return (int)$r['last_insert_id'];
            } catch (\Throwable $e) { log_message('error', 'Webhook empleados: no se pudo crear el turno ' . $valor . ': ' . $e->getMessage()); }
        }
        return null;
    }

    /**
     * nombre_completo viene como "APELLIDO PATERNO, APELLIDO MATERNO, NOMBRE(S)" (con o sin comas).
     * Con comas se respeta cada parte; sin comas: 1.ª palabra = paterno, 2.ª = materno, el resto = nombre(s).
     * Aproximado con apellidos compuestos ("DE LA CRUZ"): para esos casos conviene mandar los campos separados.
     */
    private function partirNombre(string $completo): array
    {
        if (str_contains($completo, ',')) {
            $p = array_map('trim', explode(',', $completo));
            if (count($p) >= 3) return [implode(' ', array_slice($p, 2)), $p[0], $p[1]];   // [nombre, paterno, materno]
            if (count($p) === 2) return [$p[1], $p[0], ''];
        }
        $t = preg_split('/\s+/', trim(str_replace(',', ' ', $completo)), -1, PREG_SPLIT_NO_EMPTY);
        $n = count($t);
        if ($n >= 3) return [implode(' ', array_slice($t, 2)), $t[0], $t[1]];
        if ($n === 2) return [$t[1], $t[0], ''];
        return ['', $t[0] ?? '', ''];
    }

    /**
     * Guarda la foto que manda la otra plataforma. Acepta:
     *   "foto": base64 puro o data-URI ("data:image/jpeg;base64,...")   (jpg/png, máx. 5 MB)
     *   "foto_url": https://... que SIAG descarga (jpg/png, máx. 5 MB)
     * Se guarda como {CURP}.jpg|png en FOTOS_PATH (igual que las fotos subidas desde el panel).
     * @return array{0:?string,1:?string} [url guardada o null, aviso o null]
     */
    private function guardarFoto(array $it, string $curp): array
    {
        $b64 = isset($it['foto']) && is_string($it['foto']) ? trim($it['foto']) : '';
        $url = isset($it['foto_url']) && is_string($it['foto_url']) ? trim($it['foto_url']) : '';
        if ($url === '' && preg_match('#^https?://#i', $b64)) { $url = $b64; $b64 = ''; }   // "foto" también puede traer un link
        if ($b64 === '' && $url === '') return [null, null];

        $max = 5 * 1024 * 1024;
        $bin = false;
        if ($b64 !== '') {
            if (preg_match('/^data:[^;,]*;base64,/i', $b64)) $b64 = substr($b64, strpos($b64, ',') + 1);
            if (strlen($b64) > (int)($max * 1.4)) return [null, 'Foto no guardada: pesa más de 5 MB'];
            $bin = base64_decode(preg_replace('/\s+/', '', $b64), true);
        } else {
            $bin = $this->descargar($url, $max);
        }
        if ($bin === false || $bin === '' || strlen($bin) > $max) return [null, 'Foto no guardada: no se pudo leer la imagen (base64/URL inválida o mayor a 5 MB)'];

        $info = @getimagesizefromstring($bin);
        $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png'][$info['mime'] ?? ''] ?? null;
        if (!$ext) return [null, 'Foto no guardada: el formato debe ser jpg o png'];

        try {
            $base = rtrim((string)env('FOTOS_PATH', FCPATH . 'fotos/'), '/\\');
            if (!is_dir($base) && !mkdir($base, 0755, true)) return [null, 'Foto no guardada: no se pudo crear la carpeta'];
            foreach (['jpg', 'png'] as $e) { $f = $base . '/' . $curp . '.' . $e; if (is_file($f)) @unlink($f); }
            if (file_put_contents($base . '/' . $curp . '.' . $ext, $bin) === false) return [null, 'Foto no guardada: error al escribir el archivo'];
        } catch (\Throwable $e) {
            log_message('error', 'Webhook empleados foto: ' . $e->getMessage());
            return [null, 'Foto no guardada: error interno'];
        }
        return [rtrim((string)env('FOTOS_URL', base_url('fotos/')), '/') . '/' . $curp . '.' . $ext, null];
    }

    /** Descarga una imagen por https (bloquea IPs privadas/locales) con límite de tamaño. */
    private function descargar(string $url, int $max)
    {
        $p = parse_url($url);
        if (!$p || strtolower($p['scheme'] ?? '') !== 'https' || empty($p['host'])) return false;
        $ip = gethostbyname($p['host']);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$p['host'] . ':' . ($p['port'] ?? 443) . ':' . $ip],
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => fn($r, $dt, $dl) => $dl > $max ? 1 : 0,
        ]);
        $bin  = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($bin !== false && $code === 200) ? $bin : false;
    }

    private function ficha($db, int $id, string $resultado, ?string $aviso = null, bool $fotoGuardada = false): array
    {
        $e = $db->query('SELECT e.id, e.rostro_enrolado, ' . \App\Libraries\RostroOrigenLibrary::sel($db, 'e') . ' AS rostro_origen, e.id_turno, mt.valor AS turno
                         FROM empleados e LEFT JOIN multicatalogo mt ON mt.id = e.id_turno WHERE e.id = ?', [$id])->getRowArray();
        $h = \App\Libraries\TurnosLibrary::horario((int)($e['id_turno'] ?? 0), (string)($e['turno'] ?? ''));
        unset($h['cruza_dia']);
        return [
            'resultado'       => $resultado,
            'aviso'           => $aviso,
            'id'              => $id,
            'numero_empleado' => str_pad((string)$id, 6, '0', STR_PAD_LEFT),
            'rostro_enrolado' => (int)($e['rostro_enrolado'] ?? 0) === 1,
            'rostro_origen'   => $e['rostro_origen'] ?? null,   // 'app' | 'biometrico' | 'ambos' | null
            'foto_guardada'   => $fotoGuardada,
            'turno'           => $e['turno'] ?? null,
            'horario'         => $h,
        ];
    }

    /** Para la bitácora: si "foto" viene en base64 solo se anota su tamaño (un link sí se conserva). */
    private function sinFoto(array $it): array
    {
        if (isset($it['foto']) && is_string($it['foto']) && !preg_match('#^https?://#i', $it['foto']) && strlen($it['foto']) > 200) {
            $it['foto'] = '[base64 ' . strlen($it['foto']) . ' caracteres]';
        }
        return $it;
    }

    private function bitacora($db, string $ip, array $it, array $r): void
    {
        try {
            $db->table('webhook_empleados_log')->insert([
                'ip' => $ip, 'evento' => mb_substr((string)($it['evento'] ?? ''), 0, 40),
                'id_externo' => isset($it['id_externo']) ? mb_substr((string)$it['id_externo'], 0, 60) : null,
                'curp' => isset($it['curp']) ? mb_substr((string)$it['curp'], 0, 20) : null,
                'resultado' => $r['resultado'], 'id_empleado' => $r['id'] ?? null,
                'mensaje' => $r['mensaje'] ?? null, 'payload' => json_encode($this->sinFoto($it), JSON_UNESCAPED_UNICODE),
                // Hora de México (el servidor trabaja en UTC y salía 6 horas adelantada)
                'created_at' => (new \DateTime('now', new \DateTimeZone('America/Mexico_City')))->format('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) { /* bitácora aún sin migrar: no se pierde el aviso */ }
    }
}
