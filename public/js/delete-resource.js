export function deleteResource({
    controllerName, 
    functionName = 'delete', 
    resourceId, 
    url = null,
    method = 'POST',
    confirmMessage = '¿Estás seguro de que quieres eliminar este elemento?',
    successMessage = 'Elemento eliminado exitosamente',
    onSuccessCallback, 
    onErrorCallback,
    redirectUrl = null,
    reloadTable = false,
    tableId = null,
    isService = false
}) 
{
    Swal.fire({
        title: '¿Estás seguro?',
        text: confirmMessage,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#3085d6',
        cancelButtonColor: '#d33',
        confirmButtonText: 'Sí, eliminar!',
        cancelButtonText: 'Cancelar'
    })
    .then((result) => {
        if (result.isConfirmed) {
            const endpoint = url || '/generic-delete';
            const httpMethod = url ? method : 'POST';
            const fetchOptions = {
                method: httpMethod,
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                    'Accept': 'application/json'
                },
            };

            if (!url) {
                fetchOptions.headers['Content-Type'] = 'application/json';
                fetchOptions.body = JSON.stringify({
                    controller: controllerName,
                    functionName: functionName,
                    id: resourceId,
                    isService: isService
                });
            }

            fetch(endpoint, fetchOptions)
        .then(response => {
            if (response.ok) {
                return response.json();
            } else {
                return response.json().then(errorData => {
                    throw new Error(errorData.error || errorData.message || 'Error al eliminar el elemento.');
                });
            }
        })
        .then(data => {
            console.log('Respuesta exitosa de eliminación:', data);
            
            // Mostrar mensaje de éxito con SweetAlert2
            Swal.fire({
                title: '¡Eliminado!',
                text: data.success || successMessage,
                icon: 'success',
                confirmButtonText: 'OK'
            }).then((result) => {
                // Manejar redirección si se proporciona URL
                if (redirectUrl) {
                    window.location.href = redirectUrl;
                    return;
                }
                
                // Recargar tabla si se especifica
                if (reloadTable && tableId) {
                    // Recargar la tabla DataTable
                    $(`#${tableId}`).DataTable().ajax.reload();
                }
                
                // Ejecutar callback de éxito
                if (onSuccessCallback) {
                    onSuccessCallback(data);
                }
            });
        })
        .catch(error => {
            console.error('Error en la eliminación:', error);
            
            Swal.fire({
                title: '¡Error!',
                text: error.message || 'Error desconocido al eliminar.',
                icon: 'error',
                confirmButtonText: 'OK'
            });
            
            if (onErrorCallback) {
                onErrorCallback(error);
            }
        });
    }
    })
}

/*
Uso básico
deleteResource({
    controllerName: 'User',
    resourceId: 123,
    isService: true
});

Uso avanzado
deleteResource({
    controllerName: 'Product',
    functionName: 'softDelete',
    resourceId: 456,
    isService: true,
    confirmMessage: '¿Seguro que quieres archivar este producto?',
    successMessage: 'Producto archivado correctamente',
    reloadTable: true,
    tableId: 'products-table',
    onSuccessCallback: (data) => {
        // Actualizar contador en la interfaz
        updateProductCount();
    }
});
*/