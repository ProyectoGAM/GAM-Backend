<?php

namespace Tests\Feature\IdentityAndAccess;

use App\Models\IdentityAndAccess\Role;
use App\Models\User;
use Database\Seeders\IdentityPermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use LazilyRefreshDatabase;

    // Flujo: consulta el perfil sin token y verifica la respuesta 401 en español.
    public function test_returns_401_when_no_token_is_provided_for_the_profile(): void
    {
        // Acción: solicita el perfil sin autenticación.
        $this->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'No estás autenticado.');
    }

    // Flujo: usa un método no permitido y verifica el mensaje HTTP localizado.
    public function test_api_method_not_allowed_message_is_in_spanish(): void
    {
        // Acción: envía GET a un endpoint que requiere otro método.
        $this->getJson('/api/v1/auth/login')
            ->assertMethodNotAllowed()
            ->assertJsonPath('message', 'El método HTTP no está permitido.');
    }

    // Flujo: confirma que el autorregistro público fue retirado.
    public function test_public_registration_is_not_available(): void
    {
        $this->postJson('/api/v1/auth/register', [])->assertNotFound();
        $this->assertDatabaseMissing('users', ['email' => 'new.user@example.test']);
    }

    // Flujo: crea credenciales válidas, inicia sesión y verifica el token emitido.
    public function test_login_returns_a_token_for_valid_credentials(): void
    {
        // Preparación: crea un usuario con contraseña conocida.
        $user = User::factory()->create([
            'email' => 'login@example.test',
            'password' => 'correct-password',
        ]);
        $user->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_login_native', 'web'));

        // Acción: inicia sesión con las credenciales válidas.
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'login@example.test',
            'password' => 'correct-password',
            'device_name' => 'browser',
        ]);

        // Verificación: confirma identidad de respuesta y token persistido.
        $response
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('token_type', 'Bearer');

        $this->assertNotEmpty($response->json('access_token'));
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'browser',
        ]);
    }

    public function test_web_login_uses_a_cookie_session_without_emitting_a_token(): void
    {
        config(['sanctum.stateful' => ['localhost:4200']]);
        // Preparación: crea una cuenta con permiso de login web.
        $user = User::factory()->create([
            'email' => 'web-login@example.test',
            'password' => 'correct-password',
        ]);
        $user->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_login_web', 'web'));

        // Acción: inicia la sesión stateful desde el origen permitido.
        $login = $this->withHeader('Origin', 'http://localhost:4200')
            ->postJson('/api/v1/auth/web/login', [
                'email' => 'web-login@example.test',
                'password' => 'correct-password',
            ])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonMissingPath('access_token');

        // Verificación: la cookie conserva la sesión al consultar el perfil.
        $cookie = $login->getCookie(config('session.cookie'), false);
        $this->assertNotNull($cookie);
        $this->app['auth']->forgetGuards();
        $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('session.kind', 'personal');
    }

    public function test_failed_web_login_creates_no_session_and_api_logout_invalidates_a_valid_cookie(): void
    {
        config(['sanctum.stateful' => ['localhost:4200']]);
        $user = User::factory()->create(['password' => 'correct-password']);
        $user->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_login_web', 'web'));
        $this->withHeader('Origin', 'http://localhost:4200')->withCredentials();
        $url = '/api/v1/auth/web/login';
        $this->postJson($url, ['email' => $user->email, 'password' => 'incorrect'])
            ->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS')->assertJsonMissingPath('access_token');
        $this->assertSame(0, $user->authSessions()->count());

        $login = $this->postJson($url, ['email' => $user->email, 'password' => 'correct-password'])->assertOk();
        $cookie = $login->getCookie(config('session.cookie'), false);
        $this->assertNotNull($cookie);
        $this->app['auth']->forgetGuards();
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertNotNull($user->authSessions()->sole()->revoked_at);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_delivery_role_can_use_web_login_with_a_personal_account(): void
    {
        $this->seed(IdentityPermissionSeeder::class);
        $user = User::factory()->create([
            'email' => 'delivery-web-login@example.test',
            'password' => 'correct-password',
        ]);
        $user->syncRoles([Role::findByName('delivery', 'web')]);

        $this->withHeader('Origin', 'http://localhost:4200')
            ->postJson('/api/v1/auth/web/login', [
                'email' => 'delivery-web-login@example.test',
                'password' => 'correct-password',
            ])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonMissingPath('access_token');
    }

    // Flujo: intenta iniciar sesión con contraseña incorrecta y verifica que no se emite token.
    public function test_login_returns_401_for_invalid_credentials(): void
    {
        // Preparación: crea un usuario con una contraseña diferente.
        User::factory()->create([
            'email' => 'login@example.test',
            'password' => 'correct-password',
        ]);

        // Acción: intenta iniciar sesión con credenciales inválidas.
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'login@example.test',
            'password' => 'wrong-password',
        ]);

        // Verificación: confirma rechazo y ausencia de tokens.
        $response
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Las credenciales proporcionadas no son correctas.');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    // Flujo: elimina lógicamente un usuario e intenta autenticarlo sin éxito.
    public function test_soft_deleted_usuarios_cannot_login(): void
    {
        // Preparación: crea y desactiva lógicamente al usuario.
        $user = User::factory()->create([
            'email' => 'inactive@example.test',
            'password' => 'correct-password',
        ]);
        $user->delete();

        // Acción: intenta iniciar sesión con el usuario eliminado.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'inactive@example.test',
            'password' => 'correct-password',
        ])->assertUnauthorized();

        // Verificación: confirma que no se crea ningún token.
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    // Flujo: elimina un usuario con el reloj congelado y verifica la marca de tiempo.
    public function test_soft_delete_records_when_the_user_was_disabled(): void
    {
        // Preparación: crea el usuario y congela el tiempo de la prueba.
        $user = User::factory()->create();
        $this->freezeTime();

        // Acción: elimina lógicamente al usuario y recupera su registro histórico.
        $user->delete();
        $storedUser = User::withTrashed()->findOrFail($user->id);

        // Verificación: confirma estado eliminado y timestamp esperado.
        $this->assertTrue($storedUser->trashed());
        $this->assertNotNull($storedUser->deleted_at);
        $this->assertSame(now()->toDateTimeString(), $storedUser->deleted_at->toDateTimeString());
    }

    // Flujo: confirma que un registro inválido tampoco reactiva el endpoint retirado.
    public function test_public_registration_does_not_validate_or_create(): void
    {
        $this->postJson('/api/v1/auth/register', [])->assertNotFound();
    }

    // Flujo: confirma que el registro duplicado sigue cerrado.
    public function test_public_registration_duplicate_email_is_not_available(): void
    {
        // Preparación: crea el usuario que ya posee el correo.
        User::factory()->create(['email' => 'existing@example.test']);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Another User',
            'email' => 'existing@example.test',
            'password' => 'correct-password',
            'password_confirmation' => 'correct-password',
        ])->assertNotFound();
    }

    // Flujo: crea un usuario autenticado y verifica que puede leer su perfil completo.
    public function test_authenticated_user_can_read_their_profile(): void
    {
        // Preparación: crea el usuario y su token de acceso.
        $user = User::factory()->create([
            'email' => 'profile@example.test',
        ]);
        $token = $user->createToken('profile-test', ['api:access']);

        // Acción: consulta el perfil usando el token.
        $this->withToken($token->plainTextToken)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.email', 'profile@example.test')
            ->assertJsonPath('data.deleted_at', null)
            ->assertJsonPath('data.rol.id', $user->roles()->firstOrFail()->id)
            ->assertJsonPath('data.permissions', []);
    }

    // Flujo: cierra la sesión y verifica que el token deja de ser utilizable.
    public function test_logout_revokes_the_current_token(): void
    {
        // Preparación: crea el usuario y el token que será revocado.
        $user = User::factory()->create();
        $token = $user->createToken('logout-test', ['api:access']);

        // Acción 1: cierra la sesión con el token actual.
        $this->withToken($token->plainTextToken)
            ->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('message', 'La sesión se cerró correctamente.');

        // Verificación intermedia: confirma que el token fue eliminado.
        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $token->accessToken->getKey(),
        ]);

        Auth::forgetGuards();

        // Acción 2: intenta reutilizar el token revocado.
        $this->withToken($token->plainTextToken)
            ->getJson('/api/v1/me')
            ->assertUnauthorized();
    }

    // Flujo: crea un token expirado y verifica que no permite leer el perfil.
    public function test_expired_token_returns_401(): void
    {
        // Preparación: crea un usuario y un token con fecha vencida.
        $user = User::factory()->create();
        $token = $user->createToken('expired-test', ['api:access'], now()->subMinute());

        // Acción: solicita el perfil utilizando el token expirado.
        $this->withToken($token->plainTextToken)
            ->getJson('/api/v1/me')
            ->assertUnauthorized();

        // Verificación: confirma que el token vencido permanece registrado.
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $token->accessToken->getKey(),
        ]);
    }
}
