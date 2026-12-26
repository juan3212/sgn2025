<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between">
            <div class="flex justify-between">
                <nav class="flex items-center space-x-6 border-b border-gray-200">
                    <a href="{{ route('gestion-roles') }}" class="px-3 py-2 text-gray-500 hover:text-gray-800 hover:border-b hover:border-gray-300">Roles</a>
                    <a href="{{ route('gestion-permisos') }}" class="px-3 py-2 text-gray-800 border-b border-gray-300 hover:text-gray-600 hover:border-b hover:border-gray-300">Permisos</a>
                </nav>
            </div>
            @can('create', \Spatie\Permission\Models\Permission::class)
            <button 
            id="open-modal"
            class="bg-blue-500 hover:bg-blue-700 text-white font-bold py-2 px-4 rounded">
                Agregar
            </button>
            @endcan
        </div>
    </x-slot>

    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 py-8 ">
        <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
            <div class="p-6 bg-white border-b border-gray-200">
                <table class="display" id="permissionsTable">
                    <thead>
                        <tr>
                            <th>Nombre</th>
                            <th>Eliminar</th>
                        </tr>
                    </thead>
                    <tbody>
                        
                    </tbody>
                </table>    
            </div>
        </div>
    </div>
    <script type="module">

        import {deleteResource} from "/js/delete-resource.js";


        
        $(document).ready(function() {
            $('#permissionsTable').DataTable({
                processing: true,
                serverSide: true,
                ajax: {
                    url: "{{ route('gestion-permisos.data') }}",
                    type: 'GET'
                },
                columns: [
                    { data: 'name', name: 'name' },
                    { data: 'delete', name: 'delete', orderable: false, searchable: false }
                ]    
            });

            $('#open-modal').click(function() {
                Livewire.dispatch('open-modal');
            });

            Livewire.on('alert', function (data) {
                Swal.fire({
                    icon: data.type,
                    title: data.type,
                    text: data.message,
                });
                $('#permissionsTable').DataTable().ajax.reload();
            });

          
        });

        @can('deleteAny', \Spatie\Permission\Models\Permission::class)
        const permissionDestroyUrlTemplate = "{{ route('gestion-permisos.destroy', ['permission' => '__ID__']) }}";

        $('#permissionsTable').on('click', '.delete', function() {
            var id = $(this).data('id');
            deleteResource({
                url: permissionDestroyUrlTemplate.replace('__ID__', id),
                method: 'DELETE',
                reloadTable: true,
                tableId: 'permissionsTable',
            });
        });
        @endcan
    </script>

    @livewire('forms.administrador.permisos-form')
</x-app-layout>

