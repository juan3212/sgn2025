<x-app-layout>

    <link rel="stylesheet" href="{{ asset('css/notas.css') }}">


    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ $materia }}
        </h2>
    </x-slot>

    <div id="loading-overlay" class="hidden fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
        <div class="bg-white p-6 rounded-lg shadow-lg flex flex-col items-center">
            <div class="loader"></div>
            <p class="mt-3 text-gray-700 font-semibold">Procesando...</p>
        </div>
    </div>

    <div class="py-12 bg-gray-50 min-h-screen">
        <div class="max-w-full mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-lg sm:rounded-lg p-6">

                <div class="flex flex-col space-y-4">
                    <!-- Mensaje de alerta -->
                    <p id="messageContent"
                       class="hidden px-4 py-2 text-red-700 bg-red-100 border border-red-400 rounded">
                    </p>

                    <!-- Tabla -->
                    <div class="overflow-x-auto">
                        <table class="dataTable table display w-full text-sm text-left">
                            <thead class="bg-gray-100 text-gray-700 uppercase">
                                <tr>
                                    <th class="px-4 py-2">Nombre</th>
                                    <th class="px-4 py-2">Apellido</th>
                                    @foreach ($actividades['actividades_nombre'] as $actividad)
                                        <th class="px-4 py-2">{{ $actividad }}</th>
                                    @endforeach
                                    <th class="px-4 py-2">Promedio</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200">
                                @foreach ($estudiantesNotas as $estudiante)
                                    <tr class="hover:bg-gray-50">
                                        <td class="px-4 py-2">{{ $estudiante['nombre'] }}</td>
                                        <td class="px-4 py-2">{{ $estudiante['apellido'] }}</td>
                                        @foreach ($estudiante['actividades'] as $actividad)
                                            @php
                                                $initialObservacion = isset($actividad['comment']) && $actividad['comment'] !== null
                                                    ? trim((string) $actividad['comment'])
                                                    : '';
                                                $displayNota = $initialObservacion !== ''
                                                    ? $initialObservacion
                                                    : trim((string) ($actividad['valor'] ?? ''));
                                            @endphp
                                            <td class="px-4 py-2">
                                                <span contenteditable="true"
                                                      class="editable-cell border rounded px-2 py-1 focus:outline-none focus:ring-2 focus:ring-blue-400"
                                                      data-estudiante_id="{{ $estudiante['estudiante_id'] }}"
                                                      data-id="{{ $actividad['actividad_id'] }}"
                                                      data-initial-value="{{ $displayNota }}"
                                                      data-initial-observacion="{{ $initialObservacion }}">{{ $displayNota }}</span>
                                            </td>
                                        @endforeach
                                        <td class="px-4 py-2 font-semibold">{{ $estudiante['promedio'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <!-- Botón -->
                    <div class="grid mt-2 p-2">
                        <button id="saveNotas"
                                class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-400 disabled:opacity-50 disabled:cursor-not-allowed">
                            Guardar
                        </button>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <script src="{{ asset('js/notas.js') }}"></script>

    <script type="module">
        import sweetalert2 from 'https://cdn.jsdelivr.net/npm/sweetalert2@11.19.1/+esm';

        const tableEl = document.querySelector('.dataTable');
        if (tableEl) {
            new DataTable(tableEl, {
                scrollCollapse: true,
                paging: false,
                info: false,
                searching: true,
                ordering: true,
            });

            if (window.SgnNotas && typeof window.SgnNotas.initNotasTable === 'function') {
                window.SgnNotas.initNotasTable();
            }
        }

        const messageContent = document.getElementById('messageContent');
        const saveButton = document.getElementById('saveNotas');
        const overlay = document.getElementById('loading-overlay');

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
            const errores = document.querySelectorAll('.editable-cell.outRange');
            if (errores.length > 0) {
                messageContent.textContent = 'La nota debe ser un número entre 0.1 y 10 o NA';
                messageContent.classList.remove('hidden');
                saveButton.disabled = true;
            } else {
                messageContent.textContent = '';
                messageContent.classList.add('hidden');
                saveButton.disabled = false;
            }
        }

        function validateCell(cell) {
            if (!cell || !cell.classList || !cell.classList.contains('editable-cell')) return;

            const textVal = (cell.textContent || '').trim();
            cell.classList.remove('outRange');

            // P-12: no bloquear el guardado por celdas sin modificar con observación preexistente no-NA
            if (isUnmodifiedNonNaObservation(cell, textVal)) {
                syncValidationState();
                return;
            }

            const result = validateGrade(textVal);
            if (!result.valid) {
                cell.classList.add('outRange');
            }

            syncValidationState();
        }

        function hasAllNaCompetenciaViolation() {
            const porEstudiante = new Map();
            const cells = document.querySelectorAll('.editable-cell');

            cells.forEach(cell => {
                const estudianteId = cell.dataset.estudiante_id;
                if (!porEstudiante.has(estudianteId)) {
                    porEstudiante.set(estudianteId, { naCount: 0, numericCount: 0 });
                }

                const stats = porEstudiante.get(estudianteId);
                const result = validateGrade((cell.textContent || '').trim());
                if (result.valid && !result.isEmpty) {
                    if (result.isNA) {
                        stats.naCount++;
                    } else {
                        stats.numericCount++;
                    }
                }
            });

            for (const stats of porEstudiante.values()) {
                if (stats.naCount > 0 && stats.numericCount === 0) {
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
                    actividad_id: cell.dataset.id,
                    estudiante_id: cell.dataset.estudiante_id,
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

        async function parseJsonSafe(response) {
            try {
                return await response.json();
            } catch (err) {
                return {};
            }
        }

        document.addEventListener('input', (e) => {
            validateCell(e.target);
        });

        document.addEventListener('sgn:cell-updated', (e) => {
            validateCell(e.target);
        });

        saveButton.addEventListener('click', saveNotas);

        async function saveNotas() {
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
            if (notas.length === 0) {
                sweetalert2.fire('Info', 'No hay cambios válidos para guardar', 'info');
                return;
            }

            saveButton.disabled = true;
            saveButton.textContent = 'Guardando...';
            overlay.classList.remove('hidden');

            try {
                const response = await fetch('/notas/saveNotasActividades', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        notas: notas,
                    }),
                });

                const data = await parseJsonSafe(response);

                if (response.ok && data.success) {
                    await sweetalert2.fire({
                        title: 'Éxito',
                        text: data.message || 'Notas guardadas correctamente',
                        icon: 'success',
                    });
                    location.reload();
                } else {
                    sweetalert2.fire({
                        title: 'Error',
                        text: data.message || 'Hubo un problema al guardar las notas',
                        icon: 'error',
                    });
                }
            } catch (error) {
                console.error('Error:', error);
                sweetalert2.fire({
                    title: 'Error',
                    text: error.message || 'Hubo un problema al guardar las notas',
                    icon: 'error',
                });
            } finally {
                overlay.classList.add('hidden');
                saveButton.textContent = 'Guardar';
                syncValidationState();
            }
        }
    </script>
</x-app-layout>
