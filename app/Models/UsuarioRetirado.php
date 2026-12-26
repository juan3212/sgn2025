<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UsuarioRetirado extends Model
{
    protected $table = 'usuario_retirado';

    protected $fillable = ['usuario_id', 'motivo_retiro'];

    protected static function booted(): void
    {
        static::saved(function (self $retirado): void {
            Usuario::withoutGlobalScope('usuarioRetirado')
                ->whereKey($retirado->usuario_id)
                ->where('retirado', false)
                ->update(['retirado' => true]);
        });

        static::deleted(function (self $retirado): void {
            if (self::where('usuario_id', $retirado->usuario_id)->exists()) {
                return;
            }

            Usuario::withoutGlobalScope('usuarioRetirado')
                ->whereKey($retirado->usuario_id)
                ->where('retirado', true)
                ->update(['retirado' => false]);
        });
    }
}
