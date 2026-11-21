<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UserPermisos extends Model
{
    use HasFactory;
    //Nombre de tabla
    protected $table = 'users_permisos';
    //Desactivar los timestamps para este modelo
    public $timestamps = false;
    //Propiedades restringidas para asignacion masiva
    protected $guarded = ['id'];
    //Clave primaria
    protected $primaryKey = 'id';

    public function user()
    {
        return $this->belongsTo(User::class, 'id_user', 'id');
    }

    public function departamento()
    {
        return $this->belongsTo(Departamentos::class, 'clave_departamento', 'clave');
    }

    public function rol()
    {
        return $this->belongsTo(Rol::class, 'clave_rol', 'clave');
    }
}
