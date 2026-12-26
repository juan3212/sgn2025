<?php

namespace App\Models;

use Illuminate\Container\Attributes\Auth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;


class Usuario extends Authenticatable
{
    //
    use HasFactory, Notifiable, HasRoles;

    protected $table = 'usuarios';

    protected $fillable = [
        'nombre',
        'apellido',
        'nuip',
        'correo',
        'password_hash'
    ];

    protected $hidden = [
        'password_hash',
        'remember_token',
    ];

    protected $attributes = [
        'retirado' => false,
    ];

    protected function casts(): array
    {
        return [
            'password_hash' => 'hashed',
            'retirado' => 'boolean',
        ];
    }

    public function getAuthPassword()
    {
        return $this->password_hash;
    }

    // Relación muchos-a-muchos con Roles
    /*public function roles() {
        return $this->belongsToMany(Rol::class, 'usuario_rol');
    }*/

    // Relación muchos-a-muchos con Grados y Grupos (a través de usuario_grado)
    public function grados() {
        return $this->belongsToMany(Grado::class, 'usuario_grado', 'usuario_id');
    }

    public function grupos() {
        return $this->belongsToMany(Grupo::class, 'usuario_grado', 'usuario_id');
    }

    // Relación con Notas (como estudiante)
    public function notas() {
        return $this->hasMany(Nota::class, 'estudiante_id');
    }

    // Relación con Materias (como profesor)
    public function materiasComoProfesor() {
        return $this->hasMany(Materia::class, 'profesor_id');
    }

    public function childs()
    {
        return $this->hasMany(Usuario::class, 'parent_id');
    }

    // Relación con Archivos
    public function archivos() {
        return $this->hasMany(UsuarioArchivo::class, 'usuario_id');
    }

    public function informacion() {
        return $this->hasOne(UsuarioInformacion::class, 'usuario_id');
    }

    public function infoMedica() {
        return $this->hasOne(UsuarioInfoMedica::class, 'usuario_id');
    }

    public function estadoLaboral() {
        return $this->hasOne(UsuarioEstadoLaboral::class, 'usuario_id');
    }

    public function infoDocumentos() {
        return $this->hasMany(UsuarioInfoDocumento::class, 'usuario_id');
    }
    public function bloqueos()
    {
        return $this->hasOne(UsuarioBLoqueado::class, 'usuario_id');
    }
    public function notasMateria()
    {
        return $this->hasMany(NotaFinalMateria::class, 'estudiante_id', 'id');
    }
    public function comentariosPeriodo()
    {
        return $this->hasMany(ComentarioEstudiantePeriodo::class, 'estudiante_id', 'id');
    }
    public function retirados()
    {
        return $this->hasOne(UsuarioRetirado::class, 'usuario_id');
    }

    public function marcarComoRetirado(?string $motivoRetiro = null): void
    {
        DB::transaction(function () use ($motivoRetiro): void {
            $this->retirado = true;
            $this->save();

            if ($motivoRetiro !== null) {
                UsuarioRetirado::updateOrCreate(
                    ['usuario_id' => $this->id],
                    ['motivo_retiro' => $motivoRetiro],
                );
            } else {
                UsuarioRetirado::firstOrCreate(
                    ['usuario_id' => $this->id],
                    ['motivo_retiro' => ' '],
                );
            }
        });
    }

    public function reactivar(): void
    {
        DB::transaction(function (): void {
            $this->retirado = false;
            $this->save();

            UsuarioRetirado::where('usuario_id', $this->id)->delete();
        });
    }

    protected static function booted()
    {
        static::addGlobalScope('usuarioRetirado', function (Builder $builder) {
            $builder->where($builder->qualifyColumn('retirado'), false);
        });
    }
}
