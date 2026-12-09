<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class TwoFactorAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_totp_service_genera_y_verifica_codigos_y_qr(): void
    {
        $service = app(TwoFactorService::class);
        $user = User::factory()->create(['email' => 'admin2fa@restomaster.com']);

        $secret = $service->generarSecreto();
        $this->assertSame(32, strlen($secret));

        $code = $service->obtenerCodigoActual($secret);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertTrue($service->verificarCodigo($secret, $code));
        $this->assertFalse($service->verificarCodigo($secret, '000000'));

        $qr = $service->generarQrSvg($user, $secret);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $qr);
    }

    public function test_usuario_puede_activar_confirmar_y_desactivar_2fa_en_perfil(): void
    {
        $role = Role::firstOrCreate(['slug' => 'admin'], ['nombre' => 'Admin']);
        $user = User::factory()->create([
            'role_id' => $role->id,
            'password' => bcrypt('Secret123!'),
            'activo' => true,
        ]);

        $this->actingAs($user);
        $service = app(TwoFactorService::class);

        $component = Volt::test('profile.two-factor-authentication-form')
            ->call('iniciarActivacion');

        $secreto = $component->get('secretoTemporal');
        $this->assertNotEmpty($secreto);

        $codigoValido = $service->obtenerCodigoActual($secreto);

        $component
            ->set('codigoConfirmacion', $codigoValido)
            ->call('confirmarActivacion')
            ->assertHasNoErrors()
            ->assertSet('habilitado', true);

        $user->refresh();
        $this->assertTrue($user->hasTwoFactorEnabled());
        $this->assertCount(8, $user->two_factor_recovery_codes);
        $this->assertArrayNotHasKey('two_factor_secret', $user->toArray());

        // Desactivar con contraseña válida
        $component
            ->set('passwordConfirmacion', 'Secret123!')
            ->call('desactivar')
            ->assertHasNoErrors()
            ->assertSet('habilitado', false);

        $user->refresh();
        $this->assertFalse($user->hasTwoFactorEnabled());
    }

    public function test_login_con_2fa_activo_redirige_a_challenge_y_valida_totp(): void
    {
        $role = Role::firstOrCreate(['slug' => 'gerente'], ['nombre' => 'Gerente']);
        $service = app(TwoFactorService::class);
        $secret = $service->generarSecreto();

        $user = User::factory()->create([
            'role_id' => $role->id,
            'email' => 'gerente2fa@restomaster.com',
            'password' => bcrypt('ClaveSegura2026!'),
            'activo' => true,
        ]);
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => ['AAAA-1111', 'BBBB-2222'],
            'two_factor_confirmed_at' => now(),
        ])->save();

        // 1. Login intercepta y redirige a two-factor-challenge sin dejar autenticado
        Volt::test('pages.auth.login')
            ->set('form.email', 'gerente2fa@restomaster.com')
            ->set('form.password', 'ClaveSegura2026!')
            ->call('login')
            ->assertRedirect(route('two-factor.login', absolute: false));

        $this->assertGuest();

        // 2. Código inválido es rechazado
        $this->post(route('two-factor.verify'), ['code' => '123456'])
            ->assertSessionHasErrors('code');
        $this->assertGuest();

        // 3. Código TOTP válido autentica y redirige al dashboard
        $code = $service->obtenerCodigoActual($secret);
        $this->post(route('two-factor.verify'), ['code' => $code])
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    }

    public function test_codigo_de_recuperacion_es_de_un_solo_uso(): void
    {
        $role = Role::firstOrCreate(['slug' => 'admin'], ['nombre' => 'Admin']);
        $service = app(TwoFactorService::class);
        $secret = $service->generarSecreto();

        $user = User::factory()->create([
            'role_id' => $role->id,
            'activo' => true,
        ]);
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => ['REC1-9999'],
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->assertTrue($service->consumirCodigoRecuperacion($user, 'rec1-9999'));
        $user->refresh();
        $this->assertFalse($service->consumirCodigoRecuperacion($user, 'REC1-9999'));
    }
}
