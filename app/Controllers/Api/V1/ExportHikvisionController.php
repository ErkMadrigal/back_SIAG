<?php

namespace App\Controllers\Api\V1;

use CodeIgniter\RESTful\ResourceController;

/**
 * Exporta empleados con foto para cargarlos en Hikvision (plantilla de alta masiva).
 *
 *   GET /api/v1/mantenimiento/exportar-hikvision?key=CRON_KEY
 *       &depto=asipona veracruz  &inicio=01-12-2026  &fin=01-12-2028   (opcionales; estos son los valores por defecto, dd-mm-aaaa)
 *       &limite=10               (opcional; por defecto 150 por lote, máximo 200)
 *       &ids=177,178,220         (opcional, solo esos empleados)
 *       &desde_id=33078          (opcional; por defecto solo empleados con id > 33078 y con foto; 0 = todos)
 *       &zona=1                  (opcional; ID de la zona -> todos los ACTIVOS con foto de los servicios de esa zona; también acepta el nombre: MEXIBUS LINEA 3)
 *                                 el departamento sale con el nombre de la zona si no mandas depto
 *       &enviados_desde=2026-12-06  (opcional; vuelve a bajar los que se MARCARON como enviados ese día en adelante; para la 2ª tanda usa &desde_id=<último ID de la 1ª>)
 *       &solo_fotos=1           (opcional; el ZIP trae únicamente la carpeta fotos/, sin el Excel)
 *       &marcar=1                (opcional; al terminar marca los exportados con enviado_hikvision_at para no repetirlos)
 *       &incluir_enviados=1      (opcional; por defecto se omiten los ya enviados)
 *
 * Descarga un ZIP con:  empleados.xlsx  +  fotos/<Nombres> + <Apellidos>_<000220>.jpg  (+ faltantes.txt si alguna foto no existe)
 */
class ExportHikvisionController extends ResourceController
{
    protected $format = 'json';

    /** Nombre de archivo: conserva acentos y espacios; solo quita lo que Windows/Linux no permiten en un nombre. */
    private function nombreArchivo(string $s): string
    {
        $s = (string)preg_replace('/[\x00-\x1F\x7F\\\\\/:*?"<>|]+/u', ' ', $s);
        return trim((string)preg_replace('/\s+/u', ' ', $s));
    }

    /**
     * Descarga una foto por URL, solo de los dominios permitidos (FOTOS_HOSTS en .env; por defecto arma2.com.mx).
     * Devuelve el contenido o false si no se pudo.
     */
    /** Por qué falló la última foto (se anota en faltantes.txt). */
    private string $motivo = '';

    private function descargarFoto(string $url)
    {
        $p = parse_url($url);
        $host = strtolower((string)($p['host'] ?? ''));
        if (!$host || strtolower((string)($p['scheme'] ?? '')) !== 'https') { $this->motivo = 'no es una URL https'; return false; }
        $permitidos = array_filter(array_map('trim', explode(',', strtolower((string)env('FOTOS_HOSTS', 'arma2.com.mx')))));
        if (!in_array($host, $permitidos, true)) { $this->motivo = "dominio {$host} no permitido (agrégalo a FOTOS_HOSTS en .env)"; return false; }
        if (!function_exists('curl_init')) { $this->motivo = 'el servidor no tiene curl'; return false; }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($body === false)  { $this->motivo = 'no se pudo conectar: ' . ($err ?: 'sin detalle'); return false; }
        if ($code !== 200)    { $this->motivo = 'el sitio respondió HTTP ' . $code; return false; }
        if ($body === '')     { $this->motivo = 'respuesta vacía'; return false; }
        return $body;
    }

    /** Devuelve la imagen como JPG de hasta ~190 KB (límite de Hikvision), o null si no se puede leer. */
    private function aJpg(string $bin): ?string
    {
        $img = @imagecreatefromstring($bin);
        if (!$img) return null;
        $w = imagesx($img); $h = imagesy($img); $max = 800;
        if (max($w, $h) > $max) {
            $k = $max / max($w, $h);
            $n = imagecreatetruecolor((int)round($w * $k), (int)round($h * $k));
            imagecopyresampled($n, $img, 0, 0, 0, 0, imagesx($n), imagesy($n), $w, $h);
            imagedestroy($img); $img = $n;
        }
        $out = '';
        foreach ([90, 80, 70, 60, 50, 40] as $q) {
            ob_start(); imagejpeg($img, null, $q); $out = (string)ob_get_clean();
            if (strlen($out) <= 190000) break;
        }
        imagedestroy($img);
        return $out;
    }

    public function exportar()
    {
        $esperada = (string)env('CRON_KEY', '');
        if ($esperada === '' || !hash_equals($esperada, (string)($this->request->getGet('key') ?? ''))) {
            return $this->respond(['status' => 'error', 'message' => 'No autorizado'], 403);
        }
        if (!class_exists('ZipArchive')) return $this->respond(['status' => 'error', 'message' => 'El servidor no tiene ZipArchive'], 500);
        if (!function_exists('imagecreatefromstring')) return $this->respond(['status' => 'error', 'message' => 'El servidor no tiene GD'], 500);
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $depto  = (string)($this->request->getGet('depto')  ?: 'asipona veracruz');
        $inicio = (string)($this->request->getGet('inicio') ?: '01-12-2026');   // dd-mm-aaaa
        $fin    = (string)($this->request->getGet('fin')    ?: '01-12-2028');
        // Por lote: 150 por defecto y nunca más de 200 (aunque se pida más)
        $limite = (int)$this->request->getGet('limite');
        $limite = $limite > 0 ? min($limite, 200) : 150;

        // ids=177,178,33660  -> solo esos empleados (números sin ceros a la izquierda; los ceros se aceptan y se ignoran)
        $ids = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;]+/', (string)$this->request->getGet('ids'), -1, PREG_SPLIT_NO_EMPTY)))));
        $filtroIds = $ids ? ' AND e.id IN (' . implode(',', $ids) . ')' : '';

        // zona=MEXIBUS LINEA 3 -> solo empleados ACTIVOS cuyo servicio principal es de esa zona
        // (acepta espacios o guiones bajos; el número final debe coincidir exacto: LINEA 1 no trae LINEA 10)
        $zona = trim((string)preg_replace('/[^A-Za-z0-9 ]+/', ' ', (string)$this->request->getGet('zona')));
        $zona = trim((string)preg_replace('/\s+/', ' ', $zona));
        $joinZona = ''; $filtroZona = ''; $parZona = [];
        if ($zona !== '') {
            $joinZona = ' JOIN servicios s ON s.id = e.id_ubicacion_principal JOIN zonas z ON z.id = s.id_zona';
            if (ctype_digit($zona)) {
                // zona=1 -> por ID de zona (recomendado: la zona tiene muchos servicios y cada servicio sus guardias)
                $filtroZona = ' AND e.estatus = 1 AND z.id = ?';
                $parZona[]  = (int)$zona;
            } else {
                $filtroZona = ' AND e.estatus = 1 AND z.zona REGEXP ?';
                $parZona[]  = implode('[ _]*', explode(' ', $zona)) . '$';
            }
        }

        // Por defecto: empleados con id > 33078 que tengan foto (desde_id=0 para traer todos).
        // Con zona= se trae toda la zona (desde_id=0) salvo que se pida otro valor.
        $getDesde = $this->request->getGet('desde_id');
        $desdeId  = ($getDesde === null || $getDesde === '') ? (($zona !== '' || $ids) ? 0 : 33078) : max(0, (int)$getDesde);

        $db = \Config\Database::connect();
        $hayBandera = $db->fieldExists('enviado_hikvision_at', 'empleados');
        // Con ids= se bajan esos empleados aunque ya estén marcados como enviados
        $filtroEnv  = ($hayBandera && !$ids && !$this->request->getGet('incluir_enviados')) ? ' AND e.enviado_hikvision_at IS NULL' : '';
        // enviados_desde=2026-12-06 -> los que se MARCARON como enviados ese día en adelante (para volver a bajar un lote)
        $parEnv = [];
        $envDesde = (string)$this->request->getGet('enviados_desde');
        if ($hayBandera && preg_match('/^\d{4}-\d{2}-\d{2}$/', $envDesde)) {
            $filtroEnv = ' AND e.enviado_hikvision_at >= ?';
            $parEnv[]  = $envDesde . ' 00:00:00';
        }

        $sql = "SELECT e.id, e.nombre, CONCAT_WS(' ', e.paterno, e.materno) AS apellidos, e.fotos"
                . ($zona !== '' ? ', z.zona AS zona_nombre' : '') . "
                FROM empleados e" . $joinZona . "
                WHERE e.id > ? AND e.fotos IS NOT NULL AND e.fotos <> ''" . $filtroIds . $filtroZona . $filtroEnv . "
                ORDER BY e.id" . ($limite > 0 ? ' LIMIT ' . $limite : '');
        $rows = $db->query($sql, array_merge([$desdeId], $parZona, $parEnv))->getResultArray();

        // Departamento = nombre de la zona (en minúsculas) si no se mandó depto
        if ($zona !== '' && !$this->request->getGet('depto') && $rows && !empty($rows[0]['zona_nombre'])) {
            $depto = strtolower(trim((string)$rows[0]['zona_nombre']));
        }

        $base = rtrim((string)env('FOTOS_PATH', FCPATH . 'fotos/'), '/\\');
        $tmp  = sys_get_temp_dir() . '/hikexp_' . bin2hex(random_bytes(6));
        mkdir($tmp . '/fotos', 0700, true);

        $hoja = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sh = $hoja->getActiveSheet();
        $sh->setTitle('Personas');
        $cab = ['ID', '*Nombre', '*Apellido', '*Departamento', 'Fecha de inicio del periodo efectivo', 'Fecha final del periodo efectivo', 'Autoservicio', 'Correo electrónico'];
        foreach ($cab as $i => $t) $sh->setCellValueExplicit([$i + 1, 1], $t, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sh->getStyle('A1:H1')->getFont()->setBold(true);

        $faltan = []; $r = 2; $fotosOk = 0; $idsOk = [];
        $TXT = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
        foreach ($rows as $e) {
            $id6 = str_pad((string)$e['id'], 6, '0', STR_PAD_LEFT);
            $nom = trim((string)$e['nombre']); $ape = trim((string)$e['apellidos']);
            $archivo = $base . '/' . rawurldecode(basename((string)parse_url((string)$e['fotos'], PHP_URL_PATH)));
            $this->motivo = '';
            $bin = is_file($archivo) ? @file_get_contents($archivo) : false;
            // Fotos viejas del sistema anterior (https://arma2.com.mx/SIA/app/photos/...): no están en esta carpeta, se descargan
            if ($bin === false || $bin === '') $bin = $this->descargarFoto((string)$e['fotos']);
            $jpg = $bin !== false ? $this->aJpg($bin) : null;
            if ($jpg === null && $bin !== false && $this->motivo === '') $this->motivo = 'el archivo no es una imagen válida';

            $sh->setCellValueExplicit([1, $r], $id6, $TXT);
            $sh->setCellValueExplicit([2, $r], $nom, $TXT);
            $sh->setCellValueExplicit([3, $r], $ape, $TXT);
            $sh->setCellValueExplicit([4, $r], $depto, $TXT);
            $sh->setCellValueExplicit([5, $r], $inicio, $TXT);
            $sh->setCellValueExplicit([6, $r], $fin, $TXT);
            $r++;

            if ($jpg === null) { $faltan[] = "$id6 $nom $ape  ({$e['fotos']})  -> " . ($this->motivo ?: 'sin detalle'); continue; }
            // Nombres + apellidos_numeroEmpleado.jpg   ->   Marco Alejandro + Hernández Sanchez_000220.jpg  (el "+" va literal)
            file_put_contents($tmp . '/fotos/' . $this->nombreArchivo($nom) . ' + ' . $this->nombreArchivo($ape) . '_' . $id6 . '.jpg', $jpg);
            $fotosOk++; $idsOk[] = (int)$e['id'];
        }
        // Marca solo los que salieron con foto (los sin foto quedan pendientes)
        if ($hayBandera && $this->request->getGet('marcar') && $idsOk) {
            $db->query('UPDATE empleados SET enviado_hikvision_at = NOW() WHERE id IN (' . implode(',', $idsOk) . ')');
        }
        foreach (range('A', 'H') as $c) $sh->getColumnDimension($c)->setAutoSize(true);
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($hoja))->save($tmp . '/empleados.xlsx');
        if ($faltan) file_put_contents($tmp . '/faltantes.txt', "Empleados sin foto legible en el servidor:\r\n" . implode("\r\n", $faltan));

        $zipPath = $tmp . '/export.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $soloFotos = (bool)$this->request->getGet('solo_fotos');   // solo_fotos=1 -> el ZIP trae únicamente las fotos (sin Excel)
        if (!$soloFotos) $zip->addFile($tmp . '/empleados.xlsx', 'empleados.xlsx');
        if ($faltan) $zip->addFile($tmp . '/faltantes.txt', 'faltantes.txt');
        foreach (glob($tmp . '/fotos/*.jpg') as $f) $zip->addFile($f, 'fotos/' . basename($f));
        $zip->close();

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="hikvision_personas_' . date('Ymd') . '.zip"');
        header('Content-Length: ' . filesize($zipPath));
        header('X-Empleados: ' . count($rows) . '; fotos: ' . $fotosOk . '; sin foto: ' . count($faltan));
        readfile($zipPath);

        foreach (glob($tmp . '/fotos/*') as $f) @unlink($f);
        foreach (glob($tmp . '/*.*') as $f) @unlink($f);
        @rmdir($tmp . '/fotos'); @rmdir($tmp);
        exit;
    }
}
