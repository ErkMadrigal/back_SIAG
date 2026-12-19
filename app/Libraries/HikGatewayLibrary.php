<?php

namespace App\Libraries;

/**
 * Cliente del gateway ISUP de Hikvision. Manda comandos ISAPI a los equipos a través del gateway.
 *
 * .env:
 *   HIKGW_URL            = https://IP-O-DOMINIO:PUERTO           (base del gateway)
 *   HIKGW_AUTH           = Bearer xxxx  |  Basic base64  |  vacío  (valor completo del encabezado Authorization)
 *   HIKGW_USER / HIKGW_PASS = usuario y clave del Device Gateway (Digest/Basic)
 *   HIKGW_DEVINDEX_PARAM = devIndex   (parámetro que identifica el equipo; vacío = usar HIKGW_ISAPI_PATH)
 *   HIKGW_ISAPI_PATH     = /api/isapi/{device}{path}              (solo si HIKGW_DEVINDEX_PARAM va vacío)
 *   HIKGW_DEVICES        = 001:Equipo 1,003:Asipona02,004:Asipona03,005:Asipona04
 *   HIKGW_VERIFY_SSL     = false (si el gateway usa certificado propio)
 *
 * {device} = Device ID del gateway; {path} = ruta ISAPI del equipo (p. ej. /ISAPI/AccessControl/UserInfo/Search?format=json)
 */
class HikGatewayLibrary
{
    public static function configurado(): bool
    {
        return (string)env('HIKGW_URL', '') !== '';
    }

    /**
     * Equipos del gateway (id = devIndex). Se leen del propio gateway, así el nombre es el que tienen allá y no hay
     * que mantener HIKGW_DEVICES. Se guarda 60 s en caché; si el gateway no responde se usa HIKGW_DEVICES del .env.
     * @return array<int,array{id:string,nombre:string}>
     */
    public static function equipos(): array
    {
        $c = cache('hikgw_equipos');
        if (is_array($c)) return $c;
        $lista = [];
        if (self::configurado()) {
            try { $lista = self::catalogo(); } catch (\Throwable $e) { log_message('error', 'HikGW catalogo: ' . $e->getMessage()); }
        }
        if (!$lista) $lista = self::equiposEnv();
        cache()->save('hikgw_equipos', $lista, 60);   // también se guarda el respaldo: evita golpear el gateway si falla
        return $lista;
    }

    /** Lista de equipos tal como los reporta el gateway (nombre, estado, modelo, versión). */
    public static function catalogo(): array
    {
        $r = self::json('', 'POST', '/ISAPI/ContentMgmt/DeviceMgmt/deviceList?format=json', ['SearchDescription' => [
            'position' => 0, 'maxResult' => 100,
            'Filter' => ['key' => '', 'devType' => '', 'protocolType' => ['ehomeV5'], 'devStatus' => ['online', 'offline']],
        ]]);
        if ($r['status'] === 401) throw new \RuntimeException('Gateway: HTTP 401');
        $out = [];
        foreach (($r['json']['SearchResult']['MatchList'] ?? []) as $m) {
            $d = $m['Device'] ?? [];
            if (empty($d['devIndex'])) continue;
            $out[] = [
                'id'      => (string)$d['devIndex'],
                'nombre'  => trim((string)($d['devName'] ?? '')) ?: (string)($d['EhomeParams']['EhomeID'] ?? $d['devIndex']),
                'online'  => ($d['devStatus'] ?? '') === 'online',
                'modelo'  => $d['devMode'] ?? null,
                'version' => $d['devVersion'] ?? null,
                'ehome'   => $d['EhomeParams']['EhomeID'] ?? null,
            ];
        }
        usort($out, fn($a, $b) => strcmp($a['nombre'], $b['nombre']));
        return $out;
    }

    /** @return array<int,array{id:string,nombre:string}> */
    private static function equiposEnv(): array
    {
        $out = [];
        foreach (explode(',', (string)env('HIKGW_DEVICES', '')) as $p) {
            $p = trim($p);
            if ($p === '') continue;
            [$id, $n] = array_pad(explode(':', $p, 2), 2, '');
            $out[] = ['id' => trim($id), 'nombre' => trim($n) ?: trim($id)];
        }
        return $out;
    }

    private static function url(string $device, string $path): string
    {
        $base = rtrim((string)env('HIKGW_URL', ''), '/');
        if ($device === '') return $base . $path;   // consulta general del gateway (sin equipo)
        // Modo Device Gateway: ruta ISAPI normal + ?devIndex=<id del equipo>
        $param = (string)env('HIKGW_DEVINDEX_PARAM', 'devIndex');
        if ($param !== '') {
            return $base . $path . (strpos($path, '?') === false ? '?' : '&') . $param . '=' . rawurlencode($device);
        }
        $tpl = (string)env('HIKGW_ISAPI_PATH', '/api/isapi/{device}{path}');
        return $base . str_replace(['{device}', '{path}'], [rawurlencode($device), $path], $tpl);
    }

    /** @return array{status:int, body:string, json:?array} */
    public static function isapi(string $device, string $method, string $path, $body = null, array $headers = []): array
    {
        $h = $headers;
        $auth = (string)env('HIKGW_AUTH', '');
        if ($auth !== '') $h[] = 'Authorization: ' . $auth;
        // env() convierte "false" en booleano: se acepta false, 'false', '0', 'no', 'off'
        $v = env('HIKGW_VERIFY_SSL', true);
        $verificar = !($v === false || in_array(strtolower(trim((string)$v)), ['false', '0', 'no', 'off'], true));
        $ch = curl_init(self::url($device, $path));
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_HTTPHEADER     => $h,
            CURLOPT_SSL_VERIFYPEER => $verificar,
            CURLOPT_SSL_VERIFYHOST => $verificar ? 2 : 0,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $user = (string)env('HIKGW_USER', '');
        if ($user !== '') {
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_ANY);   // Digest o Basic, según pida el gateway
            curl_setopt($ch, CURLOPT_USERPWD, $user . ':' . (string)env('HIKGW_PASS', ''));
        }
        $res = curl_exec($ch);
        $st = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new \RuntimeException('Gateway: ' . $err);
        $j = json_decode($res, true);
        return ['status' => $st, 'body' => $res, 'json' => is_array($j) ? $j : null];
    }

    private static function json(string $device, string $method, string $path, ?array $obj = null): array
    {
        return self::isapi($device, $method, $path, $obj !== null ? json_encode($obj) : null, ['Content-Type: application/json']);
    }

    /** Estado y datos del equipo (deviceInfo). */
    public static function estado(string $device): array
    {
        try {
            $r = self::isapi($device, 'GET', '/ISAPI/System/deviceInfo');
            if ($r['status'] !== 200) return ['online' => false, 'error' => 'HTTP ' . $r['status']];
            preg_match('/<model>(.*?)<\/model>/', $r['body'], $m);
            preg_match('/<serialNumber>(.*?)<\/serialNumber>/', $r['body'], $s);
            return ['online' => true, 'modelo' => $m[1] ?? null, 'serie' => $s[1] ?? null];
        } catch (\Throwable $e) {
            return ['online' => false, 'error' => $e->getMessage()];
        }
    }

    /** Todas las personas registradas en el equipo. */
    public static function personas(string $device): array
    {
        $out = []; $pos = 0;
        for ($i = 0; $i < 200; $i++) {
            $r = self::json($device, 'POST', '/ISAPI/AccessControl/UserInfo/Search?format=json',
                ['UserInfoSearchCond' => ['searchID' => 'siag', 'searchResultPosition' => $pos, 'maxResults' => 30]]);
            $s = $r['json']['UserInfoSearch'] ?? null;
            if (!$s) throw new \RuntimeException('Respuesta inválida del equipo ' . $device . ' (HTTP ' . $r['status'] . ')');
            $lista = $s['UserInfo'] ?? [];
            foreach ($lista as $u) $out[] = $u;
            $pos += count($lista);
            if (!$lista || $pos >= (int)($s['totalMatches'] ?? 0)) break;
        }
        return $out;
    }

    /** Eventos de acceso del equipo entre dos fechas ISO (con zona). Devuelve la lista de eventos con employeeNoString. */
    public static function eventos(string $device, string $desdeIso, string $hastaIso): array
    {
        $out = []; $pos = 0;
        for ($i = 0; $i < 100; $i++) {
            $r = self::json($device, 'POST', '/ISAPI/AccessControl/AcsEvent?format=json', ['AcsEventCond' => [
                'searchID' => 'siag' . $i, 'searchResultPosition' => $pos, 'maxResults' => 30,
                'major' => 5, 'minor' => 0, 'startTime' => $desdeIso, 'endTime' => $hastaIso,
            ]]);
            $s = $r['json']['AcsEvent'] ?? null;
            if (!$s) throw new \RuntimeException('Respuesta inválida (HTTP ' . $r['status'] . ') ' . substr($r['body'], 0, 120));
            $lista = $s['InfoList'] ?? [];
            foreach ($lista as $e) {
                if (trim((string)($e['employeeNoString'] ?? '')) !== '') { $e['_serie'] = $s['deviceSerial'] ?? ''; $out[] = $e; }
            }
            $pos += count($lista);
            if (!$lista || ($s['responseStatusStrg'] ?? '') !== 'MORE') break;
        }
        return $out;
    }

    public static function persona(string $device, string $no): ?array
    {
        $r = self::json($device, 'POST', '/ISAPI/AccessControl/UserInfo/Search?format=json',
            ['UserInfoSearchCond' => ['searchID' => 'u' . $no, 'searchResultPosition' => 0, 'maxResults' => 1, 'EmployeeNoList' => [['employeeNo' => $no]]]]);
        return $r['json']['UserInfoSearch']['UserInfo'][0] ?? null;
    }

    /** Foto del rostro (binario JPG) o null. */
    public static function rostro(string $device, string $no): ?string
    {
        $r = self::json($device, 'POST', '/ISAPI/Intelligent/FDLib/FDSearch?format=json',
            ['searchResultPosition' => 0, 'maxResults' => 1, 'faceLibType' => 'blackFD', 'FDID' => '1', 'FPID' => $no]);
        $url = $r['json']['MatchList'][0]['faceURL'] ?? null;
        if (!$url) return null;
        $p = parse_url($url);
        $img = self::isapi($device, 'GET', ($p['path'] ?? '') . (isset($p['query']) ? '?' . $p['query'] : ''));
        return $img['status'] === 200 ? $img['body'] : null;
    }

    /** Alta/actualización de la persona y su rostro en un equipo. */
    public static function subir(string $device, array $u, ?string $foto): string
    {
        $no = (string)$u['employeeNo'];
        $info = [
            'employeeNo' => $no,
            'name'       => $u['name'] ?? $no,
            'userType'   => $u['userType'] ?? 'normal',
            'Valid'      => $u['Valid'] ?? ['enable' => true, 'beginTime' => '2020-01-01T00:00:00', 'endTime' => '2037-12-31T23:59:59'],
            'doorRight'  => $u['doorRight'] ?? '1',
            'RightPlan'  => $u['RightPlan'] ?? [['doorNo' => 1, 'planTemplateNo' => '1']],
        ];
        $r = self::json($device, 'PUT', '/ISAPI/AccessControl/UserInfo/SetUp?format=json', ['UserInfo' => $info]);
        if ($r['status'] !== 200) $r = self::json($device, 'POST', '/ISAPI/AccessControl/UserInfo/Record?format=json', ['UserInfo' => $info]);
        if ($r['status'] !== 200) throw new \RuntimeException('alta: HTTP ' . $r['status'] . ' ' . substr($r['body'], 0, 150));
        if (!$foto) return 'sin rostro';

        // Algunos firmware (V4.4x+) exigen Content-Length en cada parte del multipart; sin él responden 400 "badJsonFormat".
        // Si falla el alta del rostro, se reintenta por FDSetUp (modificar) por si la persona ya tenía rostro.
        $intentos = [
            ['POST', '/ISAPI/Intelligent/FDLib/FaceDataRecord?format=json', ['faceLibType' => 'blackFD', 'FDID' => '1', 'FPID' => $no]],
            ['PUT',  '/ISAPI/Intelligent/FDLib/FDSetUp?format=json',        ['faceLibType' => 'blackFD', 'FDID' => '1', 'FPID' => $no, 'deleteFP' => false]],
        ];
        $errores = [];
        foreach ($intentos as [$metodo, $ruta, $metaArr]) {
            $b = '----siag' . bin2hex(random_bytes(8));
            $meta = json_encode($metaArr);
            $body = "--$b\r\nContent-Disposition: form-data; name=\"FaceDataRecord\";\r\nContent-Type: application/json\r\nContent-Length: " . strlen($meta) . "\r\n\r\n$meta\r\n"
                  . "--$b\r\nContent-Disposition: form-data; name=\"FaceImage\";\r\nContent-Type: image/jpeg\r\nContent-Length: " . strlen($foto) . "\r\n\r\n"
                  . $foto . "\r\n--$b--\r\n";
            $f = self::isapi($device, $metodo, $ruta, $body, ['Content-Type: multipart/form-data; boundary=' . $b]);
            if ($f['status'] === 200) return 'ok';
            $errores[] = $metodo . ' HTTP ' . $f['status'] . ' ' . substr(preg_replace('/\s+/', ' ', $f['body']), 0, 260);
        }
        $dim = @getimagesizefromstring($foto);
        throw new \RuntimeException('rostro (foto ' . round(strlen($foto) / 1024) . ' KB' . ($dim ? ', ' . $dim[0] . 'x' . $dim[1] . ' px' : '') . '): ' . implode(' | ', $errores));
    }
}
