<?php

namespace App\Http\Middleware;

use App\Models\UserPermisos;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecepcionPermisos
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $userId = auth()->user()->id;

        // Permisos de sistemas (superadmin o acciones específicas dentro del departamento)
        $permisos_sistemas = UserPermisos::where('id_user', $userId)
            ->where('clave_departamento', 'SIS')
            ->first();

        $tieneAcceso = $permisos_sistemas || UserPermisos::where('id_user', $userId)
            ->where('clave_departamento', 'RECEP')
            ->exists();

        if (! $tieneAcceso) {
            return redirect()->route('home')->with('error_permisos', 'No tienes permisos para recepcion');
        }
        $request->merge(['permisos_sistemas' => $permisos_sistemas]);
        return $next($request);
    }
}
