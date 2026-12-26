<x-app-layout>
    <x-slot name="header">
    <div class="flex flex-wrap justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                @canany(['create', 'deleteAny'], \App\Models\Materia::class)
                {{ __('MATERIAS: ') }}
                @endcanany
                @if($grado && $grupo)
                <span class="text-gray-800">{{ $grado->grado }} {{ $grupo->grupo }}</span>
                @endif
                @can('ver notas')
                <span class="text-gray-800">- PERIODO {{ $periodo }}</span>
                @endcan
                
            </h2>
            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
           
            <link rel="stylesheet" href="/js/Datatables/datatables.css">
            

            @canany(['create', 'deleteAny'], \App\Models\Materia::class)
            <x-botones-header :createRoute="'create-materia'"/>
            @endcanany
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg">
            <div class="container">
                <div class="flex flex-row">
                        
                </div>
                @csrf

                @if (session()->has('success'))
                    <div class="p-4 mb-4 text-green-700 bg-green-100 border border-green-400 rounded">
                        {{ session('success') }}
                    </div>
                @endif

                @if (session()->has('error'))
                    <div class="p-4 mb-4 text-red-700 bg-red-100 border border-red-400 rounded">
                        {{ session('error') }}
                    </div>
                @endif

                
                <table id="materias-table" class="display">
                    <thead>
                        <tr>
                            @can('deleteAny', \App\Models\Materia::class)
                            <th><input type="checkbox" id="select-all" class="form-checkbox h-5 w-5 text-blue-600"></th>
                            @endcan
                            @canany(['create', 'deleteAny'], \App\Models\Materia::class)
                            <th>ID</th>
                            @endcanany
                            <th>Materia</th>
                            @canany(['create', 'deleteAny'], \App\Models\Materia::class)
                            <th>Grado</th>
                            <th>Curso</th>
                            <th>Profesor</th>
                            @endcanany
                            @can('ver notas')
                            <th>Notas</th>
                            @endcan
                            @canany(['create', 'deleteAny'], \App\Models\Materia::class)
                            <th>Intensidad horaria</th>
                            <th>Acciones</th> {{-- Columna opcional para acciones --}}
                            @endcanany
                        </tr>
                    </thead>
                </table>
            </div>
            </div>
        </div>

        <script src="/js/Datatables/datatables.js"></script>

        
        <script type="module">

            import {deleteResource} from '/js/delete-resource.js';
            import {Delete} from '/js/bulk-delete.js';
            

            $(document).ready(function() {
                var table = $('#materias-table').DataTable({
                    processing: true,
                    serverSide: true,
                    scrollX: true,
                    ajax: "{{ route('materias.data') }}",
                    columns: [
                        @can('deleteAny', \App\Models\Materia::class)
                        {data: 'checkbox', name: 'checkbox', orderable: false, searchable: false},
                        @endcan
                        @canany(['create', 'deleteAny'], \App\Models\Materia::class)
                        {data: 'id', name: 'id'},
                        @endcanany
                        {data: 'nombre_materia', name: 'nombre_materia'},
                        @canany(['create', 'deleteAny'], \App\Models\Materia::class)
                        {data: 'grado', name: 'grados.grado'},
                        {data: 'grupo', name: 'grupos.grupo'},
                        {data: 'nombre', name: 'usuarios.nombre'},
                        @endcanany
                        @can('ver notas')
                        {data: 'notas', name: 'notas'},
                        @endcan
                        @canany(['create', 'deleteAny'], \App\Models\Materia::class)
                        {data: 'intensidad_horaria', name: 'intensidad_horaria'},
                        {data: 'action', name: 'action', orderable: false, searchable: false}
                        @endcanany
                    ],
                    drawCallback: function(settings) {
                        // Asegúrate de que el evento de clic se adjunte después de cada redibujo
                        $('#materias-table tbody').off('click', 'tr').on('click', 'tr', function(event) {
                            if ($(event.target).is('input:checkbox') || $(event.target).is('button') || $(event.target).closest('button').length) {
                                return;
                            }
                            var data = table.row(this).data();
                            if (data && data.id) {
                                window.location.href = '/materia/' + data.id;
                            }
                        });
                    }
                });
            });

            @can('deleteAny', \App\Models\Materia::class)
            const bulk = new Delete('materias-table', 'Materia', {
                url: "{{ route('materias.bulk-destroy') }}",
                method: 'POST',
            });

            const materiaDestroyUrlTemplate = "{{ route('materias.destroy', ['materia' => '__ID__']) }}";

            $('#materias-table').on('click', '.delete', function() {
                const materiaId = $(this).data('id');
                deleteResource({
                    url: materiaDestroyUrlTemplate.replace('__ID__', materiaId),
                    method: 'DELETE',
                    onSuccessCallback: () => {
                        $('#materias-table').DataTable().ajax.reload();
                    }
                });
            });
            @endcan

    
        </script>

    
    
</x-app-layout>