<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Gestión de Pagos') }}
        </h2>
    </x-slot>

    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 py-8">
        <div class="bg-white shadow-sm sm:rounded-lg">
            <div class="container p-12">
                <table class="display" id="estudiantesTable">
                    <thead>
                        <tr>
                            <th>Nombre</th>
                            <th>Apellido</th>
                            <th>Documento</th>
                            <th>Pension</th>
                            <th>Matricula</th>
                        </tr>
                    </thead>
                    <tbody>
                        
                    </tbody>
                </table>    
            </div>
        </div>
    </div>
<script>
    $(document).ready(function() {
        $('#estudiantesTable').DataTable({
            processing: true,
            serverSide: true,
            ajax: {
                url: '/gestion-pagos/data',
                type: 'GET'
            },
            columns: [
                { data: 'nombre', name: 'nombre' },
                { data: 'apellido', name: 'apellido' },
                { data: 'nuip', name: 'nuip' },
                { data: 'pension', name: 'pension', searchable: false},
                { data: 'matricula', name: 'matricula', searchable: false}
            ]    
        });

        function changeState(id, tipo) {
            fetch(`/gestion-pagos/change-state/${id}/${tipo}`, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '',
                    'Accept': 'application/json',
                },
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error(`HTTP error! status: ${response.status}`);
                }
                return response.json();
            })
            .then(data => {
                if(data.success) {
                    Swal.fire({
                        title: '¡Cambiado!',
                        text: 'Estado de pago cambiado correctamente',
                        icon: 'success',
                        confirmButtonText: 'OK'
                    });
                    $('#estudiantesTable').DataTable().ajax.reload();
                } else {
                    throw new Error(data.message || 'Error');
                }
            })
            .catch(() => {
                Swal.fire({
                    title: 'Error',
                    text: 'No se pudo cambiar el estado de pago',
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
            });
        }

        $('#estudiantesTable').on('click', '.change-state', function () {
            const id = $(this).data('id');
            const tipo = $(this).data('tipo');
            changeState(id, tipo);
        });

    });
    
</script>

</x-app-layout>

