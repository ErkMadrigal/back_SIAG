<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Altas, ediciones y bajas de empleados deshabilitadas: los empleados solo entran y cambian por el webhook de Grupo SS
 * (POST webhooks/empleados). Se aplica a las rutas de crear / editar / foto / baja / importaciones masivas.
 * Para reabrir todo: ALTA_EMPLEADOS_MANUAL=true en el .env.
 */
class BloqueoEmpleadosFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null): mixed
    {
        if (filter_var(env('ALTA_EMPLEADOS_MANUAL', false), FILTER_VALIDATE_BOOLEAN)) return null;

        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status'  => 'error',
            'message' => 'Altas, ediciones y bajas de empleados están deshabilitadas. Los empleados se administran desde la plataforma de Grupo SS.',
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null): mixed
    {
        return null;
    }
}
