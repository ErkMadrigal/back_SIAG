<?php

namespace App\Libraries;

/**
 * Hora de México para lo que se guarda y se le muestra a la gente.
 * El servidor corre en UTC (Config\App::$appTimezone), así que date() sale 6 horas adelantada.
 * NO usar para caducidades que se comparan con NOW() de MySQL o con date() (tokens, paquetes): esas siguen en UTC.
 */
class TiempoLibrary
{
    private static function mx(): \DateTime
    {
        return new \DateTime('now', new \DateTimeZone('America/Mexico_City'));
    }

    /** AAAA-MM-DD HH:MM:SS en hora de México */
    public static function ahora(): string { return self::mx()->format('Y-m-d H:i:s'); }

    /** AAAA-MM-DD en hora de México */
    public static function hoy(): string { return self::mx()->format('Y-m-d'); }

    /** HH:MM:SS en hora de México */
    public static function hora(): string { return self::mx()->format('H:i:s'); }
}
