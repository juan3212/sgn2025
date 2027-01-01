<div>

    <div x-data="{ open: false, competenciaForm: false }">

        <div x-show="open" x-cloak style="display: none;"
            class="fixed h-screen inset-0 z-50 flex items-center justify-center overflow-scroll bg-gray-900 bg-opacity-50 backdrop-blur-sm p-4">

            <div x-on:click.away="open = false"
                class="relative w-full max-w-2xl overflow-scroll rounded-lg bg-white shadow-xl ring-1 ring-gray-900/5">


                <button x-on:click="open = false" type="button"
                    class="absolute top-3 right-2.5 text-gray-400 bg-transparent hover:bg-gray-200 hover:text-gray-900 rounded-lg text-sm w-8 h-8 ml-auto inline-flex justify-center items-center">
                    <svg class="w-3 h-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none"
                        viewBox="0 0 14 14">
                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
                            stroke-width="2" d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6" />
                    </svg>
                    <span class="sr-only">Cerrar modal</span>
                </button>

                <div class="p-4">
                    <livewire:forms.actividades-form
                        wire:key="actividad-form{{ count($competencias).count($actividades) }}"
                        :periodo="$periodo_id"
                        :materia="$materia_id" />
                </div>
            </div>
        </div>

        <div x-show="competenciaForm" x-cloak style="display: none;"
            class="fixed h-screen inset-0 z-50 flex items-center justify-center overflow-scroll bg-gray-900 bg-opacity-50 backdrop-blur-sm p-4">

            <div x-on:click.away="competenciaForm = false"
                class="relative w-full max-w-2xl overflow-scroll rounded-lg bg-white shadow-xl ring-1 ring-gray-900/5">


                <button x-on:click="competenciaForm = false" type="button"
                    class="absolute top-3 right-2.5 text-gray-400 bg-transparent hover:bg-gray-200 hover:text-gray-900 rounded-lg text-sm w-8 h-8 ml-auto inline-flex justify-center items-center">
                    <svg class="w-3 h-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none"
                        viewBox="0 0 14 14">
                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
                            stroke-width="2" d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6" />
                    </svg>
                    <span class="sr-only">Cerrar modal</span>
                </button>

                <div class="p-4 max-h-[95vh] overflow-y-auto my-2">
                    <livewire:forms.competencias-form wire:key="competencia-form{{ count($competencias).count($actividades) }}"/>
                </div>
            </div>
        </div>

        <div>
            <h2></h2>
        </div>

        <!-- Informacion de competencias -->
        <div class="w-[95%] mx-auto my-4 overflow-x-auto shadow-md sm:rounded-lg bg-white">
            <table class="w-full text-sm text-left text-gray-500 border-collapse">
                <thead class="text-xs text-gray-700 uppercase bg-gray-50">
                    <tr>
                        <th scope="col" class="px-6 py-3 w-[15%] font-bold border-b border-gray-200 border-x-0">
                            Nombre
                        </th>
                        <th scope="col" class="px-6 py-3 w-[75%] font-bold border-b border-gray-200 border-x-0">
                            Descripción
                        </th>
                        <th scope="col" class="px-6 py-3 w-[10%] text-center font-bold border-b border-gray-200 border-x-0">
                            Peso
                        </th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($competencias as $competencia)
                            <tr class="bg-white hover:bg-gray-50 transition duration-150 ease-in-out">
                                <td class="px-6 py-4 font-medium text-gray-900 border-b border-gray-100 border-x-0">
                                    {{ $competencia->nombre }}
                                </td>
                                <td class="px-6 py-4 text-gray-700 border-b border-gray-100 border-x-0">
                                    {{ $competencia->descripcion }}
                                </td>
                                <td class="px-6 py-4 text-center font-bold text-blue-600 border-b border-gray-100 border-x-0">
                                    {{ $competencia->porcentaje }}%
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="text-center py-4">No hay competencias</td>
                            </tr>
                        @endforelse
                </tbody>
            </table>
        </div>

        <!-- Informacion de actividades -->
        <div class="flex justify-between items-center mb-4 mx-auto my-8 w-[95%]">
            <h2 class="text-2xl font-bold">{{ $nombre_materia }} {{ $grado_nombre }} {{ $grupo_nombre }} - PERIODO {{ $periodo_id }}</h2>

            <div class="flex flex-wrap items-center gap-2">
                <button type="button" x-on:click="competenciaForm = true"
                    class="bg-sky-100 hover:bg-sky-200 text-blue-800 font-bold border border-blue-400 py-2 px-4 rounded focus:outline-none focus:shadow-outline transition">
                    Agregar Competencia
                </button>

                <button type="button" x-on:click="open = true"
                    x-bind:disabled="{{ $competencias->isEmpty() }}"
                    class="bg-blue-600 hover:bg-blue-700 text-white font-bold py-2 px-4 rounded focus:outline-none focus:shadow-outline disabled:opacity-50 disabled:cursor-not-allowed transition">
                    Agregar Actividad
                </button>

                <!-- Botón Exportar Planilla a Excel -->
                <button type="button" wire:click="exportarPlanilla"
                    x-bind:disabled="{{ $actividades->isEmpty() }}"
                    class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold py-2 px-4 rounded focus:outline-none focus:shadow-outline disabled:opacity-50 disabled:cursor-not-allowed inline-flex items-center gap-2 shadow transition"
                    title="Descargar toda la planilla en Excel">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                    </svg>
                    <span wire:loading.remove wire:target="exportarPlanilla">Exportar a Excel</span>
                    <span wire:loading wire:target="exportarPlanilla" class="inline-flex items-center gap-1">
                        <svg class="animate-spin h-4 w-4 text-white" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                        </svg>
                        Descargando...
                    </span>
                </button>

                <button id="saveNotas" type="button"
                    x-bind:disabled="{{ $actividades->isEmpty() }}"
                    class="bg-green-600 hover:bg-green-700 text-white font-bold py-2 px-4 rounded focus:outline-none focus:shadow-outline disabled:opacity-50 disabled:cursor-not-allowed transition">
                    Guardar Notas
                </button>
            </div>
        </div>

        @if(!$actividades->isEmpty())
            <div class="w-[95%] mx-auto mb-4 p-3 bg-emerald-50 border-l-4 border-emerald-500 text-emerald-900 text-xs rounded-r-lg shadow-sm flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <svg class="w-5 h-5 text-emerald-600 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span>Puede descargar la planilla con el botón <strong>"Exportar a Excel"</strong> y luego copiar las notas (<code>Ctrl + C</code>) y pegarlas (<code>Ctrl + V</code>).</span>
                </div>
            </div>
        @endif

        <div id="loading-overlay"
            class="fixed inset-0 bg-gray-900 bg-opacity-50 flex items-center justify-center z-50 hidden">
            <div class="animate-spin rounded-full h-12 w-12 border-t-2 border-b-2 border-white"></div>
        </div>

        <div id="messageContent" class="w-[95%] mx-auto text-red-500 text-sm font-bold h-6 mb-2"></div>


        <div class="w-[95%] mx-auto my-4 overflow-x-auto shadow-md sm:rounded-lg">
            @if($actividades->isEmpty())
            <table>
                <thead>
                    <tr>
                        <th>No hay actividades</th>
                    </tr>
                </thead>
            </table>
            @else
            <table class="dataTable w-full text-sm text-left text-gray-500 border-collapse" id="notasPeriodo">
                <thead class="text-xs text-gray-900 uppercase bg-gray-100">
                    <tr>
                        <th rowspan="2"
                            class="sticky  left-0 z-20 bg-gray-200 px-4 py-3 border-b border-gray-300 shadow-sm min-w-[200px] max-sm:left-0">
                            Nombre
                        </th>
                        <th rowspan="2"
                            class="sticky left-[200px] z-20 bg-gray-200 px-4 py-3 border-b border-gray-300 shadow-sm min-w-[200px] max-sm:left-0">
                            Apellido
                        </th>
                        <th rowspan="2"
                            class="sticky left-[400px] z-20 bg-gray-200 px-4 py-3 border-b border-gray-300 shadow-sm min-w-[100px] max-sm:left-0 max-sm:z-10">
                            Nota Final
                        </th>

                        @foreach ($competencias as $competencia)
                            @php
                                $actividadesComp = $competencia->actividades ? $competencia->actividades->filter(function($act) use ($materia_id, $periodo_id) {
                                    return (int)$act->materia_id === (int)$materia_id && (int)$act->periodo_id === (int)$periodo_id;
                                })->unique('id')->values() : collect();
                            @endphp
                            @if($actividadesComp->count() > 0)
                                <th class="text-center px-4 py-2 border-b border-l border-gray-300 bg-gray-200 whitespace-nowrap"
                                    colspan="{{ $actividadesComp->count() }}"
                                    title="{{ $competencia->descripcion }}">
                                    {{ $competencia->nombre . ' - ' . substr($competencia->descripcion, 0, 30) . '...' }}
                                </th>
                            @endif
                        @endforeach
                        @if($nombre_materia == "SCHOOL BEHAVIOR")
                        <th rowspan="2" class="sticky left-[600px] z-20 bg-gray-200 px-4 py-3 border-b border-gray-300 shadow-sm min-w-[100px] max-sm:left-0 max-sm:z-10">
                            Comentarios
                        </th>
                        @endif

                    </tr>
                    <tr>
                        @foreach ($competencias as $competencia)
                            @php
                                $actividadesComp = $competencia->actividades ? $competencia->actividades->filter(function($act) use ($materia_id, $periodo_id) {
                                    return (int)$act->materia_id === (int)$materia_id && (int)$act->periodo_id === (int)$periodo_id;
                                })->unique('id')->values() : collect();
                            @endphp
                            @foreach ($actividadesComp as $index => $actividad)
                                <th title="{{ $actividad->descripcion }}"
                                    class="px-4 py-2 border-b border-l border-gray-300 bg-gray-50 whitespace-nowrap min-w-[100px] text-center">
                                    Actividad {{ $index + 1 }}
                                </th>
                            @endforeach
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($estudiantes as $estudiante)
                        <tr class="bg-white border-b hover:bg-gray-50">
                            <td
                                class="sticky left-0 z-10 bg-white px-4 py-3 font-medium text-gray-900 border-r border-gray-200 shadow-sm whitespace-nowrap max-sm:left-0">
                                {{ $estudiante->nombre }}
                            </td>

                            <td
                                class="sticky left-[200px] z-10 bg-white px-4 py-3 font-medium text-gray-900 border-r border-gray-200 shadow-sm whitespace-nowrap max-sm:left-0">
                                {{ $estudiante->apellido }}
                            </td>
                            <td
                                class="sticky left-[400px] bg-indigo-200 z-10 px-2 py-2 border border-gray-200 text-gray-900 text-center align-middle max-sm:left-0 max-sm:z-0">
                              {{ $estudiante->notasMateria[0]->nota_final ?? '' }}
                            </td>

                            @foreach ($competencias as $competencia)
                                @php
                                    $actividadesComp = $competencia->actividades ? $competencia->actividades->filter(function($act) use ($materia_id, $periodo_id) {
                                        return (int)$act->materia_id === (int)$materia_id && (int)$act->periodo_id === (int)$periodo_id;
                                    })->unique('id')->values() : collect();
                                @endphp
                                @foreach ($actividadesComp as $actividad)
                                    @php
                                        $notaRegistro = $estudiante->notas->firstWhere('actividad_id', $actividad->id);
                                        $initialObservacion = $notaRegistro?->observacion !== null ? trim((string) $notaRegistro->observacion) : '';
                                        $displayNota = $initialObservacion !== ''
                                            ? $initialObservacion
                                            : ($notaRegistro?->valor !== null ? trim((string) $notaRegistro->valor) : '');
                                    @endphp
                                    <td class="px-2 py-2 border border-gray-200 text-gray-900 text-center align-middle">
                                        <span contenteditable="true"
                                            class="editable-cell block w-full rounded border border-transparent hover:border-gray-300 focus:border-blue-500 focus:ring-2 focus:ring-blue-200 focus:outline-none px-2 py-1 transition-all cursor-text"
                                            data-estudiante_id="{{ $estudiante->id }}"
                                            data-actividad_id="{{ $actividad->id }}"
                                            data-competencia_id="{{ $competencia->id }}"
                                            data-initial-value="{{ $displayNota }}"
                                            data-initial-observacion="{{ $initialObservacion }}">{{ $displayNota }}</span>
                                    </td>
                                @endforeach
                            @endforeach
                            @if($nombre_materia == 'SCHOOL BEHAVIOR')
                            @php
                                $initialComment = trim((string) ($estudiante->comentariosPeriodo->firstWhere('periodo_id', $periodo_id)?->comentario ?? ''));
                            @endphp
                            <td class="px-2 py-2 border border-gray-200 text-gray-900 text-center align-middle">
                                <span contenteditable="true"
                                    class="comentario-periodo block w-full rounded border border-transparent hover:border-gray-300 focus:border-blue-500 focus:ring-2 focus:ring-blue-200 focus:outline-none px-2 py-1 transition-all cursor-text"
                                    data-estudiante_id="{{ $estudiante->id }}"
                                    data-actividad_id="comentario_periodo"
                                    data-periodo_id="{{ $periodo_id }}"
                                    data-initial-comment="{{ $initialComment }}">{{ $initialComment }}</span>
                            </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @endif
        </div>

    </div>

    <script src="{{ asset('js/notas.js') }}"></script>

    <script type="module">
        import sweetalert2 from 'https://cdn.jsdelivr.net/npm/sweetalert2@11.19.1/+esm';

        function getTableEl() {
            return document.getElementById('notasPeriodo') || document.querySelector('.dataTable');
        }

        function getMessageContent() {
            return document.getElementById('messageContent');
        }

        function getSaveButton() {
            return document.getElementById('saveNotas');
        }

        function getOverlay() {
            return document.getElementById('loading-overlay');
        }

        function validateGrade(raw) {
            if (window.SgnNotas && typeof window.SgnNotas.validateGradeCell === 'function') {
                return window.SgnNotas.validateGradeCell(raw, { allowNA: true });
            }

            const trimmed = (raw ?? '').toString().trim();
            if (trimmed === '') {
                return { valid: true, isEmpty: true, isNA: false, value: null, message: '' };
            }
            if (trimmed.toLowerCase() === 'na') {
                return { valid: true, isEmpty: false, isNA: true, value: 0, message: '' };
            }
            if (!/^-?\d+([.,]\d+)?$/.test(trimmed)) {
                return { valid: false, isEmpty: false, isNA: false, value: NaN, message: 'La nota debe ser un número entre 0.1 y 10 o NA' };
            }
            const num = parseFloat(trimmed.replace(',', '.'));
            if (Number.isFinite(num) && num >= 0.1 && num <= 10) {
                return { valid: true, isEmpty: false, isNA: false, value: num, message: '' };
            }
            return { valid: false, isEmpty: false, isNA: false, value: NaN, message: 'La nota debe ser un número entre 0.1 y 10 o NA' };
        }

        function normalizeCompare(raw) {
            if (window.SgnNotas && typeof window.SgnNotas.normalizeDisplayValue === 'function') {
                return window.SgnNotas.normalizeDisplayValue(raw);
            }
            return (raw ?? '').toString().trim();
        }

        function isUnmodifiedNonNaObservation(cell, rawText) {
            const initialObs = (cell.dataset.initialObservacion || '').trim();
            if (initialObs === '' || initialObs.toUpperCase() === 'NA') {
                return false;
            }
            const initialVal = (cell.dataset.initialValue || '').trim();
            return rawText === initialVal;
        }

        function syncValidationState() {
            const messageContent = getMessageContent();
            const saveButton = getSaveButton();
            const tableEl = getTableEl();
            const errores = document.querySelectorAll('.editable-cell.outRange');

            if (errores.length > 0) {
                if (messageContent) {
                    messageContent.textContent = 'La nota debe ser un número entre 0.1 y 10 o NA';
                }
                if (saveButton) {
                    saveButton.disabled = true;
                    saveButton.classList.add('opacity-50', 'cursor-not-allowed');
                }
            } else {
                if (messageContent) {
                    messageContent.textContent = '';
                }
                if (saveButton && tableEl) {
                    saveButton.disabled = false;
                    saveButton.classList.remove('opacity-50', 'cursor-not-allowed');
                }
            }
        }

        function validateCell(cell) {
            if (!cell || !cell.classList || !cell.classList.contains('editable-cell')) return;

            const textVal = (cell.textContent || '').trim();
            cell.classList.remove('bg-red-200', 'text-red-800', 'outRange');

            // P-12: no bloquear el guardado por celdas sin modificar con observación preexistente no-NA
            if (isUnmodifiedNonNaObservation(cell, textVal)) {
                syncValidationState();
                return;
            }

            const result = validateGrade(textVal);
            if (!result.valid) {
                cell.classList.add('bg-red-200', 'text-red-800', 'outRange');
            }

            syncValidationState();
        }

        function hasAllNaCompetenciaViolation() {
            const groups = new Map();
            const cells = document.querySelectorAll('.editable-cell');

            cells.forEach(cell => {
                const estudianteId = cell.dataset.estudiante_id;
                const competenciaId = cell.dataset.competencia_id;
                const key = `${estudianteId}:${competenciaId}`;

                if (!groups.has(key)) {
                    groups.set(key, { naCount: 0, numericCount: 0 });
                }

                const group = groups.get(key);
                const result = validateGrade((cell.textContent || '').trim());
                if (result.valid && !result.isEmpty) {
                    if (result.isNA) {
                        group.naCount++;
                    } else {
                        group.numericCount++;
                    }
                }
            });

            for (const group of groups.values()) {
                if (group.naCount > 0 && group.numericCount === 0) {
                    return true;
                }
            }

            return false;
        }

        function collectData() {
            const notasParaGuardar = [];
            const cells = document.querySelectorAll('.editable-cell');

            cells.forEach(cell => {
                const valorRaw = (cell.textContent || '').trim();
                if (valorRaw === '' || cell.classList.contains('outRange')) {
                    return;
                }

                if (isUnmodifiedNonNaObservation(cell, valorRaw)) {
                    return;
                }

                const initialVal = cell.dataset.initialValue ?? '';
                if (normalizeCompare(valorRaw) === normalizeCompare(initialVal)) {
                    return;
                }

                const validation = validateGrade(valorRaw);
                if (!validation.valid || validation.isEmpty) {
                    return;
                }

                const initialObs = (cell.dataset.initialObservacion || '').trim();
                const item = {
                    estudiante_id: cell.dataset.estudiante_id,
                    actividad_id: cell.dataset.actividad_id,
                    valor: validation.isNA ? 0 : validation.value,
                };

                if (validation.isNA) {
                    item.observacion = 'NA';
                } else if (initialObs !== '') {
                    item.observacion = null;
                }

                notasParaGuardar.push(item);
            });

            return notasParaGuardar;
        }

        function collectComentarios() {
            const comentariosParaGuardar = [];
            const cells = document.querySelectorAll('.comentario-periodo');

            cells.forEach(cell => {
                const valorRaw = (cell.textContent || '').trim();
                const initialComment = (cell.dataset.initialComment || '').trim();

                if (valorRaw !== '' && valorRaw !== initialComment) {
                    comentariosParaGuardar.push({
                        estudiante_id: cell.dataset.estudiante_id,
                        actividad_id: cell.dataset.actividad_id,
                        periodo_id: cell.dataset.periodo_id,
                        comentario: valorRaw,
                    });
                }
            });

            return comentariosParaGuardar;
        }

        async function parseJsonSafe(response) {
            try {
                return await response.json();
            } catch (err) {
                return {};
            }
        }

        async function saveComentarios(comentarios) {
            if (!comentarios || comentarios.length === 0) {
                return { skipped: true, success: true };
            }

            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const response = await fetch('/notas/saveComentarios', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    comentarios: comentarios,
                }),
            });

            const data = await parseJsonSafe(response);
            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Error al guardar los comentarios');
            }

            return data;
        }

        async function saveNotas() {
            const saveButton = getSaveButton();
            const overlay = getOverlay();

            document.querySelectorAll('.editable-cell').forEach(validateCell);

            if (document.querySelectorAll('.editable-cell.outRange').length > 0) {
                sweetalert2.fire({
                    title: 'Error',
                    text: 'Corrige las notas marcadas en rojo antes de guardar.',
                    icon: 'warning',
                });
                return;
            }

            if (hasAllNaCompetenciaViolation()) {
                sweetalert2.fire({
                    title: 'Error',
                    text: 'El estudiante debe tener al menos una nota',
                    icon: 'error',
                });
                return;
            }

            const notas = collectData();
            const comentarios = collectComentarios();

            if (notas.length === 0 && comentarios.length === 0) {
                sweetalert2.fire('Info', 'No hay cambios válidos para guardar', 'info');
                return;
            }

            if (saveButton) {
                saveButton.disabled = true;
                saveButton.textContent = 'Guardando...';
            }
            if (overlay) {
                overlay.classList.remove('hidden');
            }

            try {
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                let successMessage = 'Cambios guardados correctamente';

                if (notas.length > 0) {
                    const responseNotas = await fetch('/notas/saveNotasActividades', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({
                            notas: notas,
                        }),
                    });

                    const dataNotas = await parseJsonSafe(responseNotas);
                    if (!responseNotas.ok || !dataNotas.success) {
                        throw new Error(dataNotas.message || 'Error al guardar las notas');
                    }
                    successMessage = dataNotas.message || successMessage;
                }

                if (comentarios.length > 0) {
                    const dataComentarios = await saveComentarios(comentarios);
                    if (notas.length === 0 && dataComentarios.message) {
                        successMessage = dataComentarios.message;
                    }
                }

                await sweetalert2.fire({
                    title: 'Éxito',
                    text: successMessage,
                    icon: 'success',
                    timer: 1500,
                    showConfirmButton: false,
                });
                location.reload();
            } catch (error) {
                console.error('Error:', error);
                sweetalert2.fire({
                    title: 'Error',
                    text: error.message || 'Hubo un problema al guardar',
                    icon: 'error',
                });
            } finally {
                if (overlay) {
                    overlay.classList.add('hidden');
                }
                if (saveButton) {
                    saveButton.textContent = 'Guardar Notas';
                }
                syncValidationState();
            }
        }

        function registerLivewireHooks() {
            if (window.__sgnNotasPeriodoLivewireHook) return;
            if (window.Livewire && typeof window.Livewire.on === 'function') {
                window.__sgnNotasPeriodoLivewireHook = true;
                window.Livewire.on('actividad-competencia-guardada', () => {
                    window.location.reload();
                });
            }
        }

        function initNotasPeriodo() {
            const tableEl = getTableEl();
            if (tableEl && tableEl.dataset.sgnDataTableInit !== 'true') {
                tableEl.dataset.sgnDataTableInit = 'true';
                new DataTable(tableEl, {
                    scrollCollapse: true,
                    paging: false,
                    info: false,
                    searching: false,
                    ordering: true,
                    order: [[1, 'asc'], [0, 'asc']],
                });
            }

            if (tableEl && window.SgnNotas && typeof window.SgnNotas.initNotasTable === 'function') {
                window.SgnNotas.initNotasTable();
            }

            const saveButton = getSaveButton();
            if (saveButton && saveButton.dataset.sgnSaveInit !== 'true') {
                saveButton.dataset.sgnSaveInit = 'true';
                saveButton.addEventListener('click', saveNotas);
            }

            if (!window.__sgnNotasPeriodoDocListeners) {
                window.__sgnNotasPeriodoDocListeners = true;
                document.addEventListener('input', (e) => {
                    validateCell(e.target);
                });
                document.addEventListener('sgn:cell-updated', (e) => {
                    validateCell(e.target);
                });
            }

            registerLivewireHooks();
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initNotasPeriodo, { once: true });
        } else {
            initNotasPeriodo();
        }

        if (!window.__sgnNotasPeriodoNavInit) {
            window.__sgnNotasPeriodoNavInit = true;
            document.addEventListener('livewire:navigated', initNotasPeriodo);
            document.addEventListener('livewire:init', registerLivewireHooks);
        }
    </script>

</div>
