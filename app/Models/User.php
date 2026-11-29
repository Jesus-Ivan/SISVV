<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'activo',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'activo' => 'boolean',
    ];

    public function estaActivo(): bool
    {
        if ($this->trashed()) {
            return false;
        }

        // Si la columna activo existe, validar su valor; por defecto true si aún no migra
        return $this->activo ?? true;
    }

    public function esSistemas(): bool
    {
        return $this->permisos()
            ->where('clave_departamento', 'SIS')
            ->exists();
    }

    public function tieneDepartamento(string $claveDepartamento): bool
    {
        return $this->permisos()
            ->whereIn('clave_departamento', [$claveDepartamento, 'SIS'])
            ->exists();
    }

    public function cajas(): HasMany
    {
        return $this->hasMany(Caja::class);
    }

    public function traspaso(): HasMany
    {
        return $this->hasMany(Traspaso::class);
    }

    public function permisos(): HasMany
    {
        return $this->hasMany(UserPermisos::class, 'id_user', 'id');
    }
    public function tareasProgramadas(): HasMany
    {
        return $this->hasMany(TareaProgramada::class, 'id_usuario_creador');
    }
}
