<?php

use App\Models\Usuario;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role;

uses(Tests\TestCase::class, DatabaseTransactions::class);

function loginCrearUsuario(?string $password = 'password', ?string $rol = null): Usuario
{
    static $seq = 1;
    $nuip = 970000000000 + ($seq++) * 1000 + random_int(1, 999);

    $usuario = Usuario::create([
        'nombre' => 'Test',
        'apellido' => 'Login',
        'nuip' => $nuip,
        'correo' => "login_test_{$nuip}@example.test",
        'password_hash' => $password,
    ]);

    if ($rol !== null) {
        $role = Role::firstOrCreate([
            'name' => $rol,
            'guard_name' => 'web',
        ]);
        $usuario->assignRole($role);
    }

    return $usuario;
}

test('la pantalla de login se renderiza correctamente', function () {
    $response = $this->get('/login');

    $response
        ->assertOk()
        ->assertSeeVolt('pages.auth.login');
});

test('un usuario con rol puede autenticarse mediante el formulario de login', function () {
    $rol = '__test_rol_login_'.bin2hex(random_bytes(4));
    $usuario = loginCrearUsuario('secret-password', $rol);

    $component = Volt::test('pages.auth.login')
        ->set('form.nuip', (string) $usuario->nuip)
        ->set('form.password', 'secret-password');

    $component->call('login');

    $component
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($usuario);
    expect(session('school_year'))->toBe(date('Y'));
});

test('un usuario con rol no puede autenticarse con contrasena invalida', function () {
    $rol = '__test_rol_login_'.bin2hex(random_bytes(4));
    $usuario = loginCrearUsuario('secret-password', $rol);

    $component = Volt::test('pages.auth.login')
        ->set('form.nuip', (string) $usuario->nuip)
        ->set('form.password', 'wrong-password');

    $component->call('login');

    $component
        ->assertHasErrors(['form.nuip'])
        ->assertNoRedirect();

    $this->assertGuest();
});

test('un usuario sin rol ya no provoca error al iniciar sesion (corregido en A6)', function () {
    $usuario = loginCrearUsuario('secret-password', null);

    expect($usuario->roles()->count())->toBe(0);

    $component = Volt::test('pages.auth.login')
        ->set('form.nuip', (string) $usuario->nuip)
        ->set('form.password', 'secret-password');

    // Antes de A6 lanzaba ErrorException ("Attempt to read property id on null").
    $component->call('login')->assertHasNoErrors();

    $this->assertAuthenticatedAs($usuario);
});

test('un usuario autenticado puede cerrar sesion mediante el componente de navegacion', function () {
    $rol = '__test_rol_logout_'.bin2hex(random_bytes(4));
    $usuario = loginCrearUsuario('secret-password', $rol);

    $this->actingAs($usuario);

    Volt::test('layout.navigation')
        ->call('logout')
        ->assertRedirect('/');

    $this->assertGuest();
});

test('invitados son redirigidos al login al intentar acceder a /profile', function () {
    $this->get('/profile')->assertRedirect(route('login'));
});
