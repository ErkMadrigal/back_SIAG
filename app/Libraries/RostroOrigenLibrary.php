<?php

namespace App\Libraries;

/**
 * empleados.rostro_enrolado + empleados.rostro_origen ('app' | 'biometrico' | 'ambos').
 *
 * - biometrico(): primera marcación del empleado en un biométrico físico -> queda enrolado con origen
 *   'biometrico' (o 'ambos' si ya lo estaba por la app). Solo toca la fila la primera vez.
 * - app():        enrolamiento por la app/panel -> 'app' (o 'ambos' si ya venía del biométrico).
 * - quitarApp():  se restablece el enrolamiento de la app; si el biométrico lo conoce, sigue enrolado como 'biometrico'.
 *
 * Todo funciona aunque aún no se haya corrido migracion_rostro_origen.sql (solo se guarda rostro_enrolado).
 */
class RostroOrigenLibrary
{
    private static ?bool $hay = null;

    public static function disponible($db): bool
    {
        if (self::$hay === null) {
            try { self::$hay = (bool)$db->fieldExists('rostro_origen', 'empleados'); } catch (\Throwable $e) { self::$hay = false; }
        }
        return self::$hay;
    }

    /** Fragmento para SELECT: la columna si existe, o NULL si falta la migración. */
    public static function sel($db, string $alias = 'e'): string
    {
        return self::disponible($db) ? $alias . '.rostro_origen' : 'NULL';
    }

    public static function biometrico($db, int $idEmp): void
    {
        if ($idEmp <= 0) return;
        try {
            if (self::disponible($db)) {
                // El orden de las asignaciones importa: rostro_origen se calcula con el rostro_enrolado de ANTES
                $db->query("UPDATE empleados
                               SET rostro_origen = CASE WHEN rostro_origen IN ('app','ambos') OR (rostro_origen IS NULL AND rostro_enrolado = 1) THEN 'ambos' ELSE 'biometrico' END,
                                   rostro_enrolado = 1,
                                   rostro_biometrico_at = COALESCE(rostro_biometrico_at, NOW())
                             WHERE id = ? AND (rostro_origen IS NULL OR rostro_origen = 'app')", [$idEmp]);
            } else {
                $db->query('UPDATE empleados SET rostro_enrolado = 1 WHERE id = ? AND rostro_enrolado = 0', [$idEmp]);
            }
        } catch (\Throwable $e) {
            log_message('error', 'RostroOrigen biometrico: ' . $e->getMessage());
        }
    }

    public static function app($db, int $idEmp): void
    {
        if ($idEmp <= 0) return;
        if (self::disponible($db)) {
            $db->query("UPDATE empleados
                           SET rostro_origen = CASE WHEN rostro_origen IN ('biometrico','ambos') THEN 'ambos' ELSE 'app' END,
                               rostro_enrolado = 1
                         WHERE id = ?", [$idEmp]);
        } else {
            $db->table('empleados')->where('id', $idEmp)->update(['rostro_enrolado' => 1]);
        }
    }

    public static function quitarApp($db, int $idEmp): void
    {
        if ($idEmp <= 0) return;
        if (self::disponible($db)) {
            $db->query("UPDATE empleados
                           SET rostro_enrolado = CASE WHEN rostro_origen IN ('biometrico','ambos') THEN 1 ELSE 0 END,
                               rostro_origen   = CASE WHEN rostro_origen IN ('biometrico','ambos') THEN 'biometrico' ELSE NULL END
                         WHERE id = ?", [$idEmp]);
        } else {
            $db->table('empleados')->where('id', $idEmp)->update(['rostro_enrolado' => 0]);
        }
    }
}
