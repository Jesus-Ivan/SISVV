<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Rol extends Model
{
    use HasFactory;

    protected $table = 'roles';
    protected $primaryKey = 'clave';
    public $incrementing = false;
    protected $keyType = 'string';
    public $timestamps = false;

    protected $fillable = [
        'clave',
        'descripcion',
        'clave_departamento',
    ];

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(Departamentos::class, 'clave_departamento', 'clave');
    }

    public function permisos(): HasMany
    {
        return $this->hasMany(UserPermisos::class, 'clave_rol', 'clave');
    }
}
