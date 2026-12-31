<?php

namespace App\Libraries;

/**
 * URL pública de la API (https://dominio/api/v1/...), tomada del dominio REAL de la petición.
 * Antes se usaba site_url()/base_url(), que dependen de app.baseURL del .env y en producción daba
 * "http://localhost/SkyNet-SIA/public/...". Se puede forzar con API_PUBLIC_URL en el .env
 * (p. ej. https://serprosep.vinculasag.com/api/v1).
 */
class UrlLibrary
{
    public static function api(string $ruta = ''): string
    {
        $fija = trim((string)env('API_PUBLIC_URL', ''));
        if ($fija !== '') return rtrim($fija, '/') . '/' . ltrim($ruta, '/');

        $host = (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') return rtrim(base_url('api/v1'), '/') . '/' . ltrim($ruta, '/');   // sin petición web (CLI): lo mejor posible
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
              || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
              || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
        // En producción siempre https (el dominio no es localhost ni una IP)
        if (!$https && !preg_match('/^(localhost|127\.|192\.168\.|10\.)/', $host)) $https = true;
        return ($https ? 'https' : 'http') . '://' . $host . '/api/v1/' . ltrim($ruta, '/');
    }
}
