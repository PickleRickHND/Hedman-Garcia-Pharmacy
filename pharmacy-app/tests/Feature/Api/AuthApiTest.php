<?php

use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\PersonalAccessToken;

// ------------------------------------------------------------------
// Login, sesión y logout de la API (token Bearer de Sanctum)
// ------------------------------------------------------------------

it('emite un token con credenciales válidas y ese token autentica /api/me', function () {
    $user = createUserWithRole('Cajero', ['password' => bcrypt('Secreta123!')]);

    $response = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'Secreta123!',
    ]);

    $response->assertOk()
        ->assertJsonStructure(['token', 'user' => ['id', 'email']])
        ->assertJsonPath('user.id', $user->id);

    $this->withToken($response->json('token'))
        ->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('data.email', $user->email);
});

it('rechaza una contraseña incorrecta (422) sin emitir token', function () {
    $user = createUserWithRole('Cajero', ['password' => bcrypt('Secreta123!')]);

    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'otra-cosa'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email')
        ->assertJsonMissingPath('token');

    expect(PersonalAccessToken::count())->toBe(0);
});

it('rechaza un correo inexistente con la misma respuesta que una contraseña incorrecta', function () {
    $this->postJson('/api/login', ['email' => 'nadie@pharmacy.hn', 'password' => 'Secreta123!'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email')
        ->assertJsonMissingPath('token');
});

it('valida que correo y contraseña sean obligatorios', function () {
    $this->postJson('/api/login', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password']);
});

it('rechaza /api/me sin token (401)', function () {
    $this->getJson('/api/me')->assertUnauthorized();
});

it('rechaza un token inválido (401)', function () {
    $this->withToken('1|token-que-no-existe')->getJson('/api/me')->assertUnauthorized();
});

it('logout revoca el token usado y deja de autenticar', function () {
    $user = createUserWithRole('Administrador');
    $token = $user->createToken('angular-spa')->plainTextToken;

    $this->withToken($token)->postJson('/api/logout')->assertOk();

    expect($user->tokens()->count())->toBe(0);

    // Limpia el usuario resuelto en memoria para que la siguiente petición vuelva a validar el token.
    $this->app['auth']->forgetGuards();

    $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
});

// ------------------------------------------------------------------
// Rate limiting del login: 5 intentos fallidos por correo + IP
// ------------------------------------------------------------------

it('bloquea el login tras 5 intentos fallidos aunque el sexto traiga la contraseña correcta', function () {
    Event::fake([Lockout::class]);
    $user = createUserWithRole('Cajero', ['password' => bcrypt('Secreta123!')]);

    foreach (range(1, 5) as $intento) {
        $this->postJson('/api/login', ['email' => $user->email, 'password' => "mala-{$intento}"])
            ->assertUnprocessable();
    }

    Event::assertNotDispatched(Lockout::class);

    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'Secreta123!'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email')
        ->assertJsonMissingPath('token');

    Event::assertDispatched(Lockout::class);
    expect(PersonalAccessToken::count())->toBe(0);
});

it('el bloqueo es por correo: otra cuenta desde la misma IP puede iniciar sesión', function () {
    $victima = createUserWithRole('Cajero', ['password' => bcrypt('Secreta123!')]);
    $otro = createUserWithRole('Cajero', ['password' => bcrypt('Secreta123!')]);

    foreach (range(1, 5) as $intento) {
        $this->postJson('/api/login', ['email' => $victima->email, 'password' => "mala-{$intento}"]);
    }

    $this->postJson('/api/login', ['email' => $otro->email, 'password' => 'Secreta123!'])
        ->assertOk()
        ->assertJsonStructure(['token']);
});

it('un login exitoso reinicia el contador de intentos fallidos', function () {
    $user = createUserWithRole('Cajero', ['password' => bcrypt('Secreta123!')]);

    foreach (range(1, 4) as $intento) {
        $this->postJson('/api/login', ['email' => $user->email, 'password' => "mala-{$intento}"]);
    }
    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'Secreta123!'])->assertOk();

    // Tras el reinicio, otros 4 fallos no alcanzan el límite y el siguiente login válido entra.
    foreach (range(1, 4) as $intento) {
        $this->postJson('/api/login', ['email' => $user->email, 'password' => "mala-{$intento}"]);
    }
    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'Secreta123!'])->assertOk();
});
