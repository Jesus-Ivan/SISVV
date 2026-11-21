<?php

namespace App\Http\Middleware;

use App\Models\UserPermisos;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LockersPermisos
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $tieneAcceso = UserPermisos::where('id_user', auth()->user()->id)
            ->whereIn('clave_departamento', ['LOC', 'SIS'])
            ->exists();
        if (! $tieneAcceso) {
            return redirect()->route('home')->with('error_permisos', 'No tienes permisos para Lockers');
        }
        return $next($request);
    }
}
