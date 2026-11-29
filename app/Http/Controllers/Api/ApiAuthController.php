<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PuntoVenta;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ApiAuthController extends Controller
{
    /**
     * Inicia sesión de mesero/cajero y retorna token Sanctum con acceso a puntos de venta activos.
     */
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
            'device_name' => 'nullable|string',
        ]);

        $user = User::withTrashed()->where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'message' => 'Las credenciales proporcionadas son incorrectas.'
            ], 401);
        }

        if (!$user->estaActivo()) {
            return response()->json([
                'message' => 'Esta cuenta ha sido inhabilitada. Contacta al departamento de sistemas.'
            ], 403);
        }

        // Verificar permisos en PV o superadmin SIS
        $permisoPv = DB::table('users_permisos')
            ->where('id_user', $user->id)
            ->where('clave_departamento', 'PV')
            ->first();

        $esSistemas = DB::table('users_permisos')
            ->where('id_user', $user->id)
            ->where('clave_departamento', 'SIS')
            ->exists();

        $rolesPermitidos = ['MES', 'CAJ'];
        $rolEfectivo = null;

        if ($permisoPv && in_array($permisoPv->clave_rol, $rolesPermitidos, true)) {
            $rolEfectivo = $permisoPv->clave_rol;
        } elseif ($esSistemas) {
            $rolEfectivo = 'CAJ';
        }

        if (!$rolEfectivo) {
            return response()->json([
                'message' => 'No tienes permisos para usar la aplicación.'
            ], 403);
        }

        // Con permiso de departamento PV (o SIS), el usuario accede a todos los puntos de venta activos
        $queryPv = PuntoVenta::query()->orderBy('nombre', 'asc');
        if (Schema::hasColumn('puntos_venta', 'activo')) {
            $queryPv->where('activo', true);
        }

        $permisos = $queryPv->get()->map(function ($pv) use ($rolEfectivo) {
            return [
                'clave_punto_venta' => $pv->clave,
                'punto_venta_nombre' => $pv->nombre,
                'clave_rol' => $rolEfectivo,
            ];
        });

        // Crear token de Sanctum
        $token = $user->createToken($request->device_name ?? 'mobile_app')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'permisos' => $permisos
            ]
        ]);
    }

    /**
     * Cierra la sesión activa revocando el token actual.
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Sesión cerrada correctamente.'
        ]);
    }
}

