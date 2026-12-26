<?php

namespace App\Services;

use App\Models\Usuario;
use Illuminate\Support\Facades\Auth;

class getUserDataService
{
    public $user;

    public $isAdmin;

    public $isTeacher;

    public function __construct()
    {
        //
    }

    public function getUserDataFromAuth()
    {
        $user = Auth::user();
        $this->user = $user;
        $this->isAdmin = $user->hasRole('Super-Admin');
        $this->isTeacher = $user->hasRole('profesor');

        return [
            'isAdmin' => $this->isAdmin,
            'isTeacher' => $this->isTeacher,
            'id' => $user->id,
        ];
    }

    public function getUserDataFromID($userID)
    {
        $user = Usuario::find($userID);
        if (! $user) {
            return null;
        }

        $this->user = $user;
        $this->isAdmin = $user->hasRole('Super-Admin');
        $this->isTeacher = $user->hasRole('profesor');
        $grados = null;
        $grupos = null;
        $gradoID = null;
        $grupoID = null;

        if (! $this->isTeacher) {
            $grado = $this->user->grados()->first();
            $grupo = $this->user->grupos()->first();
            $grados = $grado?->grado;
            $gradoID = $grado?->id;
            $grupos = $grupo?->grupo;
            $grupoID = $grupo?->id;
        }

        return [
            'id' => $this->user->id,
            'nombre' => $this->user->nombre,
            'apellido' => $this->user->apellido,
            'nuip' => $this->user->nuip,
            'correo' => $this->user->correo,
            'grados' => $grados,
            'grupos' => $grupos,
            'gradoID' => $gradoID,
            'grupoID' => $grupoID,
        ];
    }
}
