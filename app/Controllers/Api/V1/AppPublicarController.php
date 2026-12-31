<?php

namespace App\Controllers\Api\V1;

use App\Libraries\AuditLibrary;
use CodeIgniter\RESTful\ResourceController;

/**
 * Publicar una versión nueva de la app del kiosko desde el panel (solo administradores, jwt:admin).
 * El APK se sube por TROZOS (el hosting limita el tamaño de cada petición) y al final se valida y se publica:
 *   POST app-publicar/trozo      multipart: upload_id, index, tam (bytes por trozo), total_bytes, trozo (archivo)
 *   POST app-publicar/finalizar  json: upload_id, total_bytes, versionName, versionCode, notas, obligatoria
 * El resultado vive en writable/app_publicada (fuera de git: un "git reset" del deploy ya no lo pisa).
 * Se conserva la versión anterior (kiosko_SIAG_anterior.apk y version.anterior.json) por si hay que regresar.
 */
class AppPublicarController extends ResourceController
{
    protected $format = 'json';
    private const MAX_BYTES = 400 * 1024 * 1024;

    public static function carpetaPublica(): string
    {
        $d = rtrim(WRITEPATH, '/\\') . DIRECTORY_SEPARATOR . 'app_publicada' . DIRECTORY_SEPARATOR;
        if (!is_dir($d)) @mkdir($d, 0775, true);
        return $d;
    }

    private function carpetaSubida(): string
    {
        $d = rtrim(WRITEPATH, '/\\') . DIRECTORY_SEPARATOR . 'apk_subida' . DIRECTORY_SEPARATOR;
        if (!is_dir($d)) @mkdir($d, 0775, true);
        return $d;
    }

    private function admin(): ?object
    {
        $u = $this->request->jwtUser ?? null;
        return ($u && (int)($u->nivel ?? 99) <= 2) ? $u : null;
    }

    private function err(string $m, int $c = 400)
    {
        return $this->respond(['status' => 'error', 'message' => $m], $c);
    }

    private function idSubida(): ?string
    {
        $id = (string)($this->request->getPost('upload_id') ?? $this->request->getJsonVar('upload_id') ?? '');
        return preg_match('/^[A-Za-z0-9_-]{8,48}$/', $id) ? $id : null;
    }

    private function limpiarViejos(): void
    {
        foreach (glob($this->carpetaSubida() . '*.part') ?: [] as $f) {
            if (filemtime($f) < time() - 86400) @unlink($f);
        }
    }

    /** POST app-publicar/trozo */
    public function trozo()
    {
        if (!$this->admin()) return $this->err('Solo administradores', 403);
        $id    = $this->idSubida();
        $index = (int)$this->request->getPost('index');
        $tam   = (int)$this->request->getPost('tam');
        $total = (int)$this->request->getPost('total_bytes');
        $f     = $this->request->getFile('trozo');
        if (!$id) return $this->err('Datos del trozo inválidos: upload_id');
        if ($tam < 65536 || $tam > 4 * 1024 * 1024) return $this->err("Datos del trozo inválidos: tamaño de trozo ({$tam})");
        if ($total <= 0 || $total > self::MAX_BYTES) return $this->err("Datos del trozo inválidos: tamaño total ({$total}); máximo " . (self::MAX_BYTES / 1048576) . ' MB');
        if ($index < 0) return $this->err('Datos del trozo inválidos: índice');
        if (!$f) {
            return $this->err('No llegó el trozo al servidor. Casi siempre es el límite de PHP (post_max_size / upload_max_filesize = '
                . ini_get('post_max_size') . ' / ' . ini_get('upload_max_filesize') . ')', 413);
        }
        if (!$f->isValid()) return $this->err('El servidor rechazó el trozo: ' . $f->getErrorString() . ' (upload_max_filesize = ' . ini_get('upload_max_filesize') . ')', 413);
        if ($index * $tam >= $total) return $this->err('Trozo fuera de rango');
        $this->limpiarViejos();

        $bin = file_get_contents($f->getTempName());
        $esperado = min($tam, $total - $index * $tam);
        if ($bin === false || strlen($bin) !== $esperado) return $this->err("El trozo {$index} llegó incompleto, reintenta");

        $ruta = $this->carpetaSubida() . $id . '.part';
        $fh = fopen($ruta, 'c+b');
        if (!$fh) return $this->err('No se pudo escribir en el servidor', 500);
        flock($fh, LOCK_EX);
        fseek($fh, $index * $tam);
        fwrite($fh, $bin);
        fflush($fh); flock($fh, LOCK_UN); fclose($fh);
        return $this->respond(['status' => 'ok', 'index' => $index]);
    }

    /** POST app-publicar/finalizar */
    public function finalizar()
    {
        $u = $this->admin();
        if (!$u) return $this->err('Solo administradores', 403);
        $id    = $this->idSubida();
        $total = (int)($this->request->getJsonVar('total_bytes') ?? $this->request->getPost('total_bytes'));
        $name  = trim((string)($this->request->getJsonVar('versionName') ?? $this->request->getPost('versionName')));
        $code  = (int)($this->request->getJsonVar('versionCode') ?? $this->request->getPost('versionCode'));
        $notas = trim((string)($this->request->getJsonVar('notas') ?? $this->request->getPost('notas')));
        $oblig = filter_var($this->request->getJsonVar('obligatoria') ?? $this->request->getPost('obligatoria'), FILTER_VALIDATE_BOOLEAN);

        if (!$id) return $this->err('upload_id inválido');
        if (!preg_match('/^\d+(\.\d+){1,3}$/', $name)) return $this->err('La versión debe verse como 2.3.7');
        if ($code <= 0) return $this->err('versionCode inválido');
        if (mb_strlen($notas) > 400) return $this->err('Las notas son muy largas (máx. 400 caracteres)');

        $parte = $this->carpetaSubida() . $id . '.part';
        if (!is_file($parte)) return $this->err('No se encontró la subida; vuelve a empezar');
        if (filesize($parte) !== $total) return $this->err('El archivo está incompleto (' . filesize($parte) . ' de ' . $total . ' bytes); vuelve a subirlo');

        // Debe ser un APK de verdad: zip con AndroidManifest.xml
        $fh = fopen($parte, 'rb'); $magia = fread($fh, 4); fclose($fh);
        if ($magia !== "PK\x03\x04") { @unlink($parte); return $this->err('Ese archivo no es un APK'); }
        if (class_exists('ZipArchive')) {
            $z = new \ZipArchive();
            if ($z->open($parte) !== true || $z->locateName('AndroidManifest.xml') === false) { @unlink($parte); return $this->err('El APK no es válido (falta AndroidManifest.xml)'); }
            $z->close();
        }

        $dir = self::carpetaPublica();
        $actual = AppVersionController::leerJson() ?? [];
        $codeActual = (int)($actual['versionCode'] ?? 0);
        $forzar = filter_var($this->request->getJsonVar('forzar') ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($code <= $codeActual && !$forzar) {
            return $this->err("El versionCode ({$code}) debe ser mayor al publicado ({$codeActual}); si no, los teléfonos no ven la actualización");
        }

        // Respaldo de lo anterior (solo UNA versión atrás, para no llenar el disco)
        if (is_file($dir . 'kiosko_SIAG.apk')) @rename($dir . 'kiosko_SIAG.apk', $dir . 'kiosko_SIAG_anterior.apk');
        if (is_file($dir . 'version.json'))    @copy($dir . 'version.json', $dir . 'version.anterior.json');
        if (!@rename($parte, $dir . 'kiosko_SIAG.apk')) {
            if (!@copy($parte, $dir . 'kiosko_SIAG.apk')) return $this->err('No se pudo guardar el APK en el servidor', 500);
            @unlink($parte);
        }

        $nuevo = [
            'versionCode' => $code,
            'versionName' => $name,
            'notas'       => $notas,
            'obligatoria' => $oblig,
            'tamano'      => (int)filesize($dir . 'kiosko_SIAG.apk'),
            'apk_url'     => '',   // vacío = descarga directa desde este servidor (api/v1/app/descargar)
        ];
        // La prueba piloto se conserva solo si sigue siendo más nueva que lo que se publica
        if (!empty($actual['piloto']) && (int)($actual['piloto']['versionCode'] ?? 0) > $code) $nuevo['piloto'] = $actual['piloto'];

        $tmp = $dir . 'version.json.tmp';
        file_put_contents($tmp, json_encode($nuevo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
        rename($tmp, $dir . 'version.json');

        try { AuditLibrary::log((int)($u->id ?? 0), 'APP_PUBLICADA', 'app', $name, "versionCode {$code}, " . round($nuevo['tamano'] / 1048576, 1) . ' MB'); } catch (\Throwable $e) { /* sin bitácora */ }

        return $this->respond(['status' => 'ok', 'data' => $nuevo + ['url_descarga' => \App\Libraries\UrlLibrary::api('app/descargar')]]);
    }
}
