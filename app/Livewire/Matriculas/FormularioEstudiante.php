<?php

namespace App\Livewire\Matriculas;

use App\Services\MatriculaAuthorizationService;
use Livewire\Attributes\Locked;
use Livewire\Component;

class FormularioEstudiante extends Component
{
    #[Locked]
    public $estudianteId;

    public function mount($estudianteId = null): void
    {
        $this->estudianteId = $estudianteId;
        app(MatriculaAuthorizationService::class)->authorizeEstudiante(
            $this->estudianteId !== null ? (int) $this->estudianteId : null
        );
    }

    public function render()
    {
        return view('livewire.matriculas.formulario-estudiante');
    }
}
