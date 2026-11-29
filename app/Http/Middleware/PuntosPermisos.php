<?php

namespace App\Http\Middleware;

use App\Models\UserPermisos;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PuntosPermisos
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $userId = auth()->user()->id;

        $permisoPv = UserPermisos::where('id_user', $userId)
            ->where('clave_departamento', 'PV')
            ->first();

        $permisoSis = UserPermisos::where('id_user', $userId)
            ->where('clave_departamento', 'SIS')
            ->first();

        if (! $permisoPv && ! $permisoSis) {
            return redirect()->route('home')->with('error_permisos', 'No tienes permisos para el departamento de Punto de Venta.');
        }

        // Si es superadmin SIS sin permiso PV explícito, operar con rol Cajero (CAJ)
        if (! $permisoPv && $permisoSis) {
            $permisoPv = new UserPermisos([
                'id_user' => $userId,
                'clave_departamento' => 'PV',
                'clave_rol' => 'CAJ',
            ]);
        }

        $request->merge(['permisos_pv' => $permisoPv]);
        return $next($request);
    }
}
