<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                {{ $nombreMateria }} - {{ $periodo }} PERIODO
            </h2>

            @canany(['create', 'deleteAny'], [\App\Models\Actividad::class, $materiaModel])
            <x-botones-header :createRoute="route('create-actividad', ['materia' => $materia, 'periodo' => $periodo, 'competencia' => $competencia])"/>
            @endcanany
        </div>
    </x-slot>

  

    <div class="py-12">

        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">

        @canany(['create', 'deleteAny'], [\App\Models\Actividad::class, $materiaModel])
            <div class="w-full">
                <div class="max-w-full mx-auto px-4 sm:px-6 lg:px-8 py-4 bg-white rounded-t-lg">
                    <div class="grid grid-cols-1 w-full sm:flex-row sm:items-center sm:justify-between">
                        <div class="grid w-full gap-2 h-full">
                            <a href="{{ route('notas-actividades', ['materia_id' => $materia, 'competencia_id' => $competencia]) }}" class="btn btn-success shadow-md rounded-lg @if($actividades == 0) disabled @endif">Notas</a>
                        </div>
                    </div>
                </div>
            </div>
        @endcanany

            <div class="bg-white shadow-sm sm:rounded-b-lg">
                <div class="w-full px-4 pb-4">
                <div class="flex flex-row"></div>
                    <table id="actividades-table" class="display w-full">
                        <thead>
                            <tr>
                                @can('deleteAny', [\App\Models\Actividad::class, $materiaModel])
                                <th><input type="checkbox" id="select-all"></th>
                                @endcan
                                @canany(['create', 'deleteAny'], [\App\Models\Actividad::class, $materiaModel])
                                <th>Nombre</th>
                                @endcanany
                                <th>Descripcion</th>
                                @canany(['create', 'deleteAny'], [\App\Models\Actividad::class, $materiaModel])
                                <th>Tipo de nota</th>
                                @endcanany
                                @can('ver notas')
                                <th>Notas</th>
                                @endcan
                                @canany(['create', 'deleteAny'], [\App\Models\Actividad::class, $materiaModel])
                                <th>Acciones</th>
                                @endcanany
                            </tr>
                        </thead> 
                        <tbody></tbody>
                        <tfoot>
                            <tr>
                                @can('deleteAny', [\App\Models\Actividad::class, $materiaModel])
                                <th></th>
                                @endcan
                                @canany(['create', 'deleteAny'], [\App\Models\Actividad::class, $materiaModel])
                                <th>Nombre</th>
                                @endcanany
                                <th>Descripcion</th>
                                @canany(['create', 'deleteAny'], [\App\Models\Actividad::class, $materiaModel])
                                <th>Tipo de nota</th>
                                @endcanany
                                @can('ver notas')
                                <th>Notas</th>
                                @endcan
                                @canany(['create', 'deleteAny'], [\App\Models\Actividad::class, $materiaModel])
                                <th>Acciones</th>
                                @endcanany
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>



    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link  href="//cdn.datatables.net/2.2.2/css/dataTables.dataTables.min.css" rel="stylesheet">
    <script src="https://code.jquery.com/jquery-3.7.0.js"></script>
    <script src="//cdn.datatables.net/2.2.2/js/dataTables.min.js"></script>

    <script type="module">

        import {deleteResource} from '/js/delete-resource.js';
        import {Delete} from '/js/bulk-delete.js';


        $('#actividades-table').DataTable({
            processing: true,
            serverSide: true,
            responsive:true,
            scrollX: true,
            ajax: "{{ route('tabla-prueba', ['materia' => $materia, 'periodo' => $periodo, 'competencia' => $competencia]) }}",
            columns: [
                @can('deleteAny', [\App\Models\Actividad::class, $materiaModel])
                { data: 'checkbox', name: 'checkbox', orderable: false, searchable: false},
                @endcan
                @canany(['create', 'deleteAny'], [\App\Models\Actividad::class, $materiaModel])
                { data: 'nombre', name: 'nombre' },
                @endcanany
                { data: 'descripcion', name: 'descripcion' },
                @canany(['create', 'deleteAny'], [\App\Models\Actividad::class, $materiaModel])
                { data: 'tipo_nota.tipo', name: 'tipo_nota' },
                @endcanany
                @can('ver notas')
                { data: 'notas', name: 'notas'},
                @endcan
                @canany(['create', 'deleteAny'], [\App\Models\Actividad::class, $materiaModel])
                { data: 'action', name: 'acciones', orderable: false, searchable: false},
                @endcanany
            ]
        });

        @can('deleteAny', [\App\Models\Actividad::class, $materiaModel])
        const bulk = new Delete('actividades-table', 'Actividad', {
            url: "{{ route('actividades.bulk-destroy') }}",
            method: 'POST',
        });

        const actividadDestroyUrlTemplate = "{{ route('actividades.destroy', ['actividad' => '__ID__']) }}";

        $('#actividades-table').on('click', '.delete', function(){
            const actividadId = $(this).data('id');
            deleteResource({
                url: actividadDestroyUrlTemplate.replace('__ID__', actividadId),
                method: 'DELETE',
                onSuccessCallback:() => {
                    $('#actividades-table').DataTable().ajax.reload();
                }
            });
        });
        @endcan


        @can('administrar notas')
        $('#actividades-table').on('click', 'tr', function(event) {
                // Evitar la redirección si se hizo clic en un checkbox o en un botón dentro de la fila
                if ($(event.target).is('input:checkbox') || $(event.target).is('button') || $(event.target).closest('button').length) {
                    return;
                }
                var data = $('#actividades-table').DataTable().row(this).data();
                if (data && data.id) {
                    window.location.href = '/notas/' + data.id;
                }
            });
        @endcan
    </script>

</x-app-layout>