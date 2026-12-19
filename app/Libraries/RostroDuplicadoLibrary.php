<?php

namespace App\Libraries;

/**
 * Evita que el MISMO rostro quede enrolado con dos empleados distintos
 * (por ejemplo, alguien que se enrola con el nombre de otra persona).
 *
 * Compara el vector que se va a guardar contra los rostros activos de los demás empleados activos.
 * Umbral: distancia euclidiana <= 0.45 (la verificación normal acepta hasta ~0.52, así que dos fotos de la
 * misma persona quedan muy por debajo y dos personas distintas casi siempre muy por arriba).
 * Se puede ajustar con ROSTRO_DUP_UMBRAL en el .env.
 */
class RostroDuplicadoLibrary
{
    public static function umbral(): float
    {
        $v = (float)(env('ROSTRO_DUP_UMBRAL') ?: 0.45);
        return ($v > 0.2 && $v < 0.6) ? $v : 0.45;
    }

    /**
     * @param \CodeIgniter\Database\BaseConnection $db
     * @param array[] $descriptores  vectores de 128 valores a revisar (alcanza con que uno coincida)
     * @return array|null  ['id' => empleado con el mismo rostro, 'distancia' => float] o null si no hay duplicado
     */
    public static function buscar($db, array $descriptores, int $idEmpleado): ?array
    {
        $vectores = [];
        foreach ($descriptores as $d) {
            if (is_array($d) && count($d) === 128) $vectores[] = array_map('floatval', array_values($d));
        }
        if (!$vectores) return null;

        $limite2 = self::umbral() ** 2;
        $mejorId = null;
        $mejor2  = INF;

        $filas = $db->query(
            "SELECT ere.id_empleado, ere.descriptor
               FROM empleado_rostro_embeddings ere
               INNER JOIN empleados e ON e.id = ere.id_empleado
              WHERE ere.is_active = 1 AND ere.id_empleado <> ? AND e.estatus = 1 AND e.is_deleted = 0",
            [$idEmpleado]
        )->getResultArray();

        foreach ($filas as $f) {
            $otro = json_decode((string)$f['descriptor'], true);
            if (!is_array($otro) || count($otro) !== 128) continue;
            foreach ($vectores as $v) {
                $s = 0.0;
                for ($i = 0; $i < 128; $i++) {
                    $d = $v[$i] - (float)$otro[$i];
                    $s += $d * $d;
                    if ($s > $limite2) break;          // ya está más lejos que el umbral: no hace falta seguir
                }
                if ($s <= $limite2 && $s < $mejor2) { $mejor2 = $s; $mejorId = (int)$f['id_empleado']; }
            }
        }

        return $mejorId === null ? null : ['id' => $mejorId, 'distancia' => round(sqrt($mejor2), 4)];
    }

    /** Respuesta estándar (HTTP 409) cuando el rostro ya pertenece a otro empleado. */
    public static function respuesta(array $dup): array
    {
        return [
            'status'  => 'error',
            'code'    => 'rostro_duplicado',
            'message' => 'Este rostro ya está enrolado con otro empleado (No. ' . str_pad((string)$dup['id'], 6, '0', STR_PAD_LEFT)
                       . '). Si es un error, avisa a Recursos Humanos para que lo revisen.',
            'distancia' => $dup['distancia'],
        ];
    }
}
