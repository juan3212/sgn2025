<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                {{ __('Notas') }}
            </h2>

            <div class="flex items-center gap-2">
                <label for="notaForAll" class="block text-md font-medium text-gray-700">Agregar una nota a todos los estudiantes:</label>
                <input type="text" id="notaForAll" class="mt-1 block px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring focus:border-blue-300">
                <button class="btn btn-primary btn-md" disabled id="agregarNotaButton">Guardar</button>
            </div>

            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
            <link href="//cdn.datatables.net/2.2.2/css/dataTables.dataTables.min.css" rel="stylesheet">
            <script src="https://code.jquery.com/jquery-3.7.0.js"></script>
            <script src="//cdn.datatables.net/2.2.2/js/dataTables.min.js"></script>
        </div>

        <style>
            .editable-cell {
                display: block;
                width: 100%;
                height: 100%;
                padding: 5px;
                box-sizing: border-box;
                border: 1px solid #ccc;
            }

            table.dataTable td {
                min-height: 40px;
                vertical-align: middle;
            }

            .outRange {
                border: 2px solid red;
                color: red;
                font-weight: bold;
            }
        </style>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg">
                <div class="container overflow-x-scroll">
                    <div class="m-2 p-2 grid">
                        <p class="hidden px-4 py-2 text-red-700 bg-red-100 border border-red-400 rounded" id="messageContent"></p>
                    </div>

                    <table id="notas-table" class="display dataTable">
                        <thead>
                            <tr>
                                <th>Nombre</th>
                                <th>Apellido</th>
                                <th>NUIP</th>
                                <th>Notas</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                    <div class="grid m-2 p-2">
                        <button class="btn btn-primary" id="guardarButton">Guardar</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="{{ asset('js/notas.js') }}"></script>

    <script type="module">
        import sweetalert2 from 'https://cdn.jsdelivr.net/npm/sweetalert2@11.19.1/+esm';

        // si scrollX esta activado, no funcionan moveToCell
        const button = document.getElementById('guardarButton');
        const messageContent = document.getElementById('messageContent');
        const notaForAllInput = document.getElementById('notaForAll');
        const notaForAllButton = document.getElementById('agregarNotaButton');

        const table = $('#notas-table').DataTable({
            processing: true,
            serverSide: true,
            responsive: true,
            pageLength: 30,
            ajax: {
                url: "{{ route('tabla-notas') }}",
                data: function (d) {
                    d.actividad_id = {{ $actividad_id }};
                },
            },
            columns: [
                { data: 'nombre', name: 'nombre' },
                { data: 'apellido', name: 'apellido' },
                { data: 'nuip', name: 'nuip' },
                { data: 'rates', name: 'notas', orderable: false, searchable: false },
            ],
        });

        if (window.SgnNotas && typeof window.SgnNotas.initNotasTable === 'function') {
            window.SgnNotas.initNotasTable();
        }

        const pendingChanges = new Map();
        const invalidCells = new Map();

        function validateGrade(raw, allowNA = true) {
            if (window.SgnNotas && typeof window.SgnNotas.validateGradeCell === 'function') {
                return window.SgnNotas.validateGradeCell(raw, { allowNA });
            }

            const trimmed = (raw ?? '').toString().trim();
            if (trimmed === '') {
                return { valid: true, isEmpty: true, isNA: false, value: null, message: '' };
            }
            if (allowNA && trimmed.toLowerCase() === 'na') {
                return { valid: true, isEmpty: false, isNA: true, value: 0, message: '' };
            }
            if (!/^-?\d+([.,]\d+)?$/.test(trimmed)) {
                return {
                    valid: false,
                    isEmpty: false,
                    isNA: false,
                    value: NaN,
                    message: allowNA
                        ? 'La nota debe ser un número entre 0.1 y 10 o NA'
                        : 'La nota debe ser un número entre 0.1 y 10',
                };
            }
            const num = parseFloat(trimmed.replace(',', '.'));
            if (Number.isFinite(num) && num >= 0.1 && num <= 10) {
                return { valid: true, isEmpty: false, isNA: false, value: num, message: '' };
            }
            return {
                valid: false,
                isEmpty: false,
                isNA: false,
                value: NaN,
                message: allowNA
                    ? 'La nota debe ser un número entre 0.1 y 10 o NA'
                    : 'La nota debe ser un número entre 0.1 y 10',
            };
        }

        function normalizeCompare(raw) {
            if (window.SgnNotas && typeof window.SgnNotas.normalizeDisplayValue === 'function') {
                return window.SgnNotas.normalizeDisplayValue(raw);
            }
            return (raw ?? '').toString().trim();
        }

        function syncValidationState() {
            const hasErrors = invalidCells.size > 0 || document.querySelectorAll('.editable-cell.outRange').length > 0;
            if (hasErrors) {
                messageContent.textContent = 'La nota debe ser un número entre 0.1 y 10 o NA';
                messageContent.classList.remove('hidden');
                button.disabled = true;
            } else {
                messageContent.textContent = '';
                messageContent.classList.add('hidden');
                button.disabled = false;
            }
        }

        function ensureInitialMetadata(cell) {
            if (cell.dataset.initialValue === undefined) {
                const raw = (cell.textContent || '').trim();
                cell.dataset.initialValue = raw;
                const check = validateGrade(raw, true);
                cell.dataset.initialObservacion = (raw !== '' && (check.isNA || !check.valid)) ? raw : '';
            }
        }

        function isUnmodifiedNonNaObservation(cell, rawText) {
            const initialObs = (cell.dataset.initialObservacion || '').trim();
            if (initialObs === '' || initialObs.toUpperCase() === 'NA') {
                return false;
            }
            const initialVal = (cell.dataset.initialValue || '').trim();
            return rawText === initialVal;
        }

        function validateCell(cell) {
            if (!cell || !cell.classList || !cell.classList.contains('editable-cell')) return;

            ensureInitialMetadata(cell);

            const id = cell.dataset.id;
            const rawText = (cell.textContent || '').trim();
            cell.classList.remove('outRange');

            // P-12: no bloquear el guardado por celdas sin modificar con observación preexistente no-NA
            if (isUnmodifiedNonNaObservation(cell, rawText)) {
                invalidCells.delete(id);
                pendingChanges.delete(id);
                syncValidationState();
                return;
            }

            const validation = validateGrade(rawText, true);

            if (!validation.valid) {
                cell.classList.add('outRange');
                invalidCells.set(id, rawText);
                pendingChanges.delete(id);
                syncValidationState();
                return;
            }

            invalidCells.delete(id);

            const initialVal = cell.dataset.initialValue ?? '';
            if (validation.isEmpty || normalizeCompare(rawText) === normalizeCompare(initialVal)) {
                pendingChanges.delete(id);
            } else {
                const initialObs = (cell.dataset.initialObservacion || '').trim();
                const entry = {
                    id: id,
                    displayValue: validation.isNA ? 'NA' : rawText,
                    valor: validation.isNA ? 0 : validation.value,
                    hasObservacion: false,
                    observacion: null,
                };

                if (validation.isNA) {
                    entry.hasObservacion = true;
                    entry.observacion = 'NA';
                } else if (initialObs !== '') {
                    entry.hasObservacion = true;
                    entry.observacion = null;
                }

                pendingChanges.set(id, entry);
            }

            syncValidationState();
        }

        function buildNotasPayload() {
            const payload = [];
            pendingChanges.forEach((entry) => {
                const item = {
                    id: entry.id,
                    valor: entry.valor,
                };
                if (entry.hasObservacion) {
                    item.observacion = entry.observacion;
                }
                payload.push(item);
            });
            return payload;
        }

        function updateCellsWithStoredValues() {
            table.rows({ page: 'current' }).every(function () {
                const row = this.node();
                if (!row) return;
                const cells = row.querySelectorAll('.editable-cell');

                cells.forEach((cell) => {
                    ensureInitialMetadata(cell);
                    const id = cell.dataset.id;

                    if (invalidCells.has(id)) {
                        cell.textContent = invalidCells.get(id);
                        cell.classList.add('outRange');
                    } else if (pendingChanges.has(id)) {
                        cell.textContent = pendingChanges.get(id).displayValue;
                        cell.classList.remove('outRange');
                    }
                });
            });

            syncValidationState();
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

        // Agregar misma nota a todos los estudiantes (listener registrado una sola vez)
        notaForAllInput.addEventListener('input', () => {
            notaForAllButton.disabled = notaForAllInput.value.trim() === '';
        });

        notaForAllButton.addEventListener('click', notasForAll);

        function notasForAll() {
            const validation = validateGrade(notaForAllInput.value, false);

            if (!validation.valid || validation.isEmpty) {
                sweetalert2.fire('Error', 'La nota debe ser un número entre 0.1 y 10', 'error');
                return;
            }

            sweetalert2.fire({
                title: '¿Seguro que desea aplicar esta nota a todos los estudiantes?',
                text: `Se asignará ${validation.value} a todos los estudiantes activos del grupo.`,
                showDenyButton: true,
                showCancelButton: true,
                confirmButtonText: 'Guardar',
                denyButtonText: 'Cancelar',
            }).then((result) => {
                if (result.isConfirmed) {
                    saveNotasForAll(validation.value);
                } else if (result.isDenied) {
                    sweetalert2.fire('No se guardaron los cambios', '', 'info');
                }
            });
        }

        // Escuchar eventos de actualizacion de la tabla
        table.on('draw.dt order.dt search.dt page.dt xhr.dt', function () {
            updateCellsWithStoredValues();
        });

        async function saveNotasForAll(valorParaTodos) {
            button.disabled = true;
            notaForAllButton.disabled = true;

            try {
                const response = await fetch('/notas/save', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        actividad_id: {{ $actividad_id }},
                        apply_to_all: true,
                        valor_para_todos: valorParaTodos,
                    }),
                });

                const data = await parseJsonSafe(response);

                if (response.ok && data.success) {
                    pendingChanges.clear();
                    invalidCells.clear();
                    notaForAllInput.value = '';
                    table.ajax.reload(null, false);

                    sweetalert2.fire({
                        title: 'Éxito',
                        text: data.message || 'Notas guardadas exitosamente',
                        icon: 'success',
                    });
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
                notaForAllButton.disabled = notaForAllInput.value.trim() === '';
                syncValidationState();
            }
        }

        async function saveNotas() {
            document.querySelectorAll('.editable-cell').forEach(validateCell);

            if (invalidCells.size > 0 || document.querySelectorAll('.editable-cell.outRange').length > 0) {
                sweetalert2.fire({
                    title: 'Error',
                    text: 'Corrige las notas marcadas en rojo antes de guardar.',
                    icon: 'warning',
                });
                return;
            }

            const notasPayload = buildNotasPayload();
            if (notasPayload.length === 0) {
                sweetalert2.fire('Info', 'No hay cambios válidos para guardar', 'info');
                return;
            }

            button.disabled = true;

            try {
                const response = await fetch('/notas/save', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        actividad_id: {{ $actividad_id }},
                        notas: notasPayload,
                    }),
                });

                const data = await parseJsonSafe(response);

                if (response.ok && data.success) {
                    pendingChanges.clear();
                    invalidCells.clear();
                    table.ajax.reload(null, false);

                    sweetalert2.fire({
                        title: 'Éxito',
                        text: data.message || 'Notas guardadas exitosamente',
                        icon: 'success',
                    });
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
                syncValidationState();
            }
        }

        button.addEventListener('click', (e) => {
            e.preventDefault();
            saveNotas();
        });
    </script>
</x-app-layout>
