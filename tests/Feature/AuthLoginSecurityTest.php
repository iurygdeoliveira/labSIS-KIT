<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\Register;
use App\Filament\Pages\Auth\RequestPasswordReset;
use App\Filament\Pages\Auth\ResetPassword;
use App\Filament\Pages\Auth\VerificationPending;
use App\Http\Responses\RegistrationResponse;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\Auth\ResetPasswordNotification;
use App\Tenancy\SpatieTeamResolver;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PragmaRX\Google2FAQRCode\Google2FA;
use Tests\TestCase;

beforeEach(function (): void {
    Mail::fake();
    Filament::setTenant(null, isQuiet: true);
    resolve(SpatieTeamResolver::class)->setPermissionsTeamId(null);
});

afterEach(function (): void {
    Filament::setTenant(null, isQuiet: true);
    resolve(SpatieTeamResolver::class)->setPermissionsTeamId(null);
});

/**
 * @return array{user: User, organization: Organization|null, secret: string|null}
 */
function criarContaLoginLabSisKit(
    bool $approved = false,
    bool $suspended = false,
    bool $verified = true,
    bool $admin = false,
    bool $withOrganization = false,
    bool $with2fa = false,
    ?array $recoveryCodes = null,
): array {
    $secret = $with2fa ? resolve(Google2FA::class)->generateSecretKey() : null;

    $user = User::factory()->create([
        'is_approved' => $approved,
        'is_suspended' => $suspended,
        'email_verified_at' => $verified ? now() : null,
        'app_authentication_secret' => $secret,
        'app_authentication_recovery_codes' => $recoveryCodes !== null
            ? array_map(fn (string $code): string => Hash::make($code), $recoveryCodes)
            : null,
    ]);

    if ($admin) {
        resolve(SpatieTeamResolver::class)->setPermissionsTeamId(0);
        OrganizationRole::ensureGlobalRoles('web');
        $user->syncRoles([OrganizationRole::Admin->value]);
        resolve(SpatieTeamResolver::class)->setPermissionsTeamId(null);
    }

    $organization = null;

    if ($withOrganization) {
        $organization = Organization::create([
            'name' => 'Organizacao '.Str::random(6),
            'slug' => 'org-'.Str::lower(Str::random(6)),
        ])->refresh();

        $organization->users()->attach($user->id, [
            'role' => 'owner',
        ]);
    }

    return [
        'user' => $user,
        'organization' => $organization,
        'secret' => $secret,
    ];
}

describe('Login e bloqueio de conta não aprovada ou suspensa', function (): void {
    it('recusa login com senha errada para qualquer conta sem autenticar nem redirecionar para tela de aviso', function (?array $config): void {
        /** @var TestCase $this */
        $email = 'inexistente@example.com';

        if ($config !== null) {
            ['user' => $user] = criarContaLoginLabSisKit(...$config);
            $email = $user->email;
        }

        Filament::setCurrentPanel('auth');

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $email,
                'password' => 'senha-incorreta',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email'])
            ->assertNoRedirect()
            ->assertSet('userUndertakingMultiFactorAuthentication', null);

        $this->assertGuest();
    })->with([
        'conta inexistente' => [null],
        'usuário aprovado' => [['approved' => true, 'suspended' => false, 'verified' => true, 'admin' => false, 'withOrganization' => true]],
        'admin aprovado' => [['approved' => true, 'suspended' => false, 'verified' => true, 'admin' => true]],
        'conta pendente sem papel admin' => [['approved' => false, 'suspended' => false, 'verified' => true, 'admin' => false, 'withOrganization' => true]],
        'admin pendente' => [['approved' => false, 'suspended' => false, 'verified' => true, 'admin' => true]],
        'conta suspensa sem papel admin' => [['approved' => true, 'suspended' => true, 'verified' => true, 'admin' => false, 'withOrganization' => true]],
        'admin suspenso' => [['approved' => true, 'suspended' => true, 'verified' => true, 'admin' => true]],
        'recém-cadastrada (pendente e suspensa)' => [['approved' => false, 'suspended' => true, 'verified' => false, 'admin' => false, 'withOrganization' => true]],
        'conta pendente com 2FA' => [['approved' => false, 'suspended' => false, 'verified' => true, 'admin' => false, 'with2fa' => true]],
        'admin suspenso com 2FA' => [['approved' => true, 'suspended' => true, 'verified' => true, 'admin' => true, 'with2fa' => true]],
    ]);

    it('direciona conta pendente com senha certa apenas para verificação pendente, inclusive admin e recém-cadastrada, sem loop nem 500', function (bool $suspended, bool $admin): void {
        /** @var TestCase $this */
        ['user' => $user, 'organization' => $organization] = criarContaLoginLabSisKit(
            approved: false,
            suspended: $suspended,
            verified: ! $suspended,
            admin: $admin,
            withOrganization: ! $admin,
        );

        Filament::setCurrentPanel('auth');

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.auth.verification-pending'));

        $this->assertAuthenticatedAs($user);

        $this->get(route('filament.auth.verification-pending'))
            ->assertOk()
            ->assertSee('Sua conta está aguardando aprovação');

        foreach ([
            '/login',
            '/register',
            '/account-suspended',
            '/mail-templates',
            '/preview-template',
            '/tenant-settings/general-settings',
            '/tenant-settings/members',
        ] as $uri) {
            $this->get($uri)
                ->assertRedirect(route('filament.auth.verification-pending'));
        }

        $this->get('/admin')->assertForbidden();
        $this->get('/admin/users')->assertForbidden();

        if ($organization instanceof Organization) {
            $this->get("/user/{$organization->slug}")->assertForbidden();
        }
    })->with([
        'usuário comum pendente' => [false, false],
        'admin pendente' => [false, true],
        'recém-cadastrada (pendente e suspensa)' => [true, false],
        'admin recém-cadastrado (pendente e suspenso)' => [true, true],
    ]);

    it('direciona conta aprovada e suspensa com senha certa apenas para conta suspensa, inclusive admin, sem loop nem 500', function (bool $admin): void {
        /** @var TestCase $this */
        ['user' => $user, 'organization' => $organization] = criarContaLoginLabSisKit(
            approved: true,
            suspended: true,
            verified: true,
            admin: $admin,
            withOrganization: ! $admin,
        );

        Filament::setCurrentPanel('auth');

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.auth.account-suspended'));

        $this->assertAuthenticatedAs($user);

        $this->get(route('filament.auth.account-suspended'))
            ->assertOk()
            ->assertSee('Sua conta foi suspensa');

        foreach ([
            '/login',
            '/register',
            '/verification-pending',
            '/mail-templates',
            '/preview-template',
            '/tenant-settings/general-settings',
            '/tenant-settings/members',
        ] as $uri) {
            $this->get($uri)
                ->assertRedirect(route('filament.auth.account-suspended'));
        }

        $this->get('/admin')->assertForbidden();
        $this->get('/admin/users')->assertForbidden();

        if ($organization instanceof Organization) {
            $this->get("/user/{$organization->slug}")->assertForbidden();
        }
    })->with([
        'usuário aprovado e suspenso' => [false],
        'admin aprovado e suspenso' => [true],
    ]);

    it('exige 2FA antes de autenticar conta pendente ou suspensa que possui 2FA ativo', function (bool $approved, bool $suspended, string $expectedRoute): void {
        /** @var TestCase $this */
        ['user' => $user, 'secret' => $secret] = criarContaLoginLabSisKit(
            approved: $approved,
            suspended: $suspended,
            verified: true,
            admin: true,
            with2fa: true,
        );

        Filament::setCurrentPanel('auth');

        $component = Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNoRedirect()
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null);

        $this->assertGuest();

        $component
            ->set('data.multiFactor.app.code', '000000')
            ->call('authenticate')
            ->assertHasErrors(['data.multiFactor.app.code'])
            ->assertNoRedirect();

        $this->assertGuest();

        $otp = resolve(Google2FA::class)->getCurrentOtp((string) $secret);

        $component
            ->set('data.multiFactor.app.code', $otp)
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(route($expectedRoute));

        $this->assertAuthenticatedAs($user);
        $this->get('/admin')->assertForbidden();
    })->with([
        'admin pendente com 2FA' => [false, false, 'filament.auth.verification-pending'],
        'admin recém-cadastrado (pendente e suspenso) com 2FA' => [false, true, 'filament.auth.verification-pending'],
        'admin suspenso com 2FA' => [true, true, 'filament.auth.account-suspended'],
    ]);
});

describe('Login de conta aprovada com e sem 2FA', function (): void {
    it('autentica admin aprovado sem 2FA e libera acesso ao painel admin', function (): void {
        /** @var TestCase $this */
        ['user' => $admin] = criarContaLoginLabSisKit(
            approved: true,
            suspended: false,
            verified: true,
            admin: true,
        );

        $this->get('/login')->assertOk();

        Filament::setCurrentPanel('auth');

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $admin->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($admin);
        $this->get('/admin')->assertOk();
    });

    it('autentica usuário aprovado com organização sem 2FA e redireciona para o painel user', function (): void {
        /** @var TestCase $this */
        ['user' => $user, 'organization' => $organization] = criarContaLoginLabSisKit(
            approved: true,
            suspended: false,
            verified: true,
            admin: false,
            withOrganization: true,
        );

        Filament::setCurrentPanel('auth');

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertRedirect("/user/{$organization->slug}");

        $this->assertAuthenticatedAs($user);
        expect($user->canAccessPanel(Filament::getPanel('user')))->toBeTrue();
        expect($user->canAccessTenant($organization))->toBeTrue();
        $this->get('/login')->assertRedirect("/user/{$organization->slug}");
    });

    it('exige e valida 2FA por aplicativo para conta aprovada antes de liberar o painel', function (bool $admin): void {
        /** @var TestCase $this */
        ['user' => $user, 'organization' => $organization, 'secret' => $secret] = criarContaLoginLabSisKit(
            approved: true,
            suspended: false,
            verified: true,
            admin: $admin,
            withOrganization: ! $admin,
            with2fa: true,
        );

        $targetUrl = $admin ? '/admin' : "/user/{$organization->slug}";

        Filament::setCurrentPanel('auth');

        $component = Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNoRedirect()
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null);

        $this->assertGuest();

        $component
            ->set('data.multiFactor.app.code', '000000')
            ->call('authenticate')
            ->assertHasErrors(['data.multiFactor.app.code'])
            ->assertNoRedirect();

        $this->assertGuest();

        $otp = resolve(Google2FA::class)->getCurrentOtp((string) $secret);

        $component
            ->set('data.multiFactor.app.code', $otp)
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect($targetUrl);

        $this->assertAuthenticatedAs($user);

        if ($admin) {
            $this->get($targetUrl)->assertOk();
        } else {
            expect($user->canAccessPanel(Filament::getPanel('user')))->toBeTrue();
            expect($user->canAccessTenant($organization))->toBeTrue();
            $this->get('/login')->assertRedirect($targetUrl);
        }
    })->with([
        'admin aprovado com 2FA' => [true],
        'usuário aprovado com 2FA' => [false],
    ]);

    it('permite autenticar conta aprovada com código de recuperação do 2FA e consome o código usado', function (): void {
        /** @var TestCase $this */
        ['user' => $admin] = criarContaLoginLabSisKit(
            approved: true,
            suspended: false,
            verified: true,
            admin: true,
            with2fa: true,
            recoveryCodes: ['RECOVER-1234'],
        );

        Filament::setCurrentPanel('auth');

        $component = Livewire::test(Login::class)
            ->fillForm([
                'email' => $admin->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNoRedirect()
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null);

        $this->assertGuest();

        $component
            ->set('data.multiFactor.app.useRecoveryCode', true)
            ->set('data.multiFactor.app.recoveryCode', 'RECOVER-1234')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($admin);
        expect($admin->fresh()->getAppAuthenticationRecoveryCodes())->toBeEmpty();
    });
});

describe('Não regressão de cadastro, recuperação de senha e logout', function (): void {
    it('página de cadastro responde 200, valida formulário e RegistrationResponse direciona conta recém-cadastrada para verificação pendente', function (): void {
        /** @var TestCase $this */
        $this->get('/register')->assertOk();

        ['user' => $existente] = criarContaLoginLabSisKit(
            approved: true,
            suspended: false,
            verified: true,
            admin: false,
            withOrganization: true,
        );

        Filament::setCurrentPanel('auth');

        Livewire::test(Register::class)
            ->fillForm([
                'name' => 'Email Duplicado',
                'email' => $existente->email,
                'password' => 'SenhaForte123!',
                'password_confirmation' => 'SenhaForte123!',
                'tenant_name' => 'Org Duplicada',
            ])
            ->call('register')
            ->assertHasFormErrors(['email' => 'unique']);

        ['user' => $recemCadastrada, 'organization' => $organization] = criarContaLoginLabSisKit(
            approved: false,
            suspended: true,
            verified: false,
            admin: false,
            withOrganization: true,
        );

        $this->actingAs($recemCadastrada);

        $response = resolve(RegistrationResponse::class)->toResponse(Request::create('/register', 'POST'));

        expect($response->getTargetUrl())->toBe(VerificationPending::getUrl(panel: 'auth'));

        $this->get(VerificationPending::getUrl(panel: 'auth'))
            ->assertOk()
            ->assertSee('Sua conta está aguardando aprovação');

        $this->get(route('filament.auth.account-suspended'))
            ->assertRedirect(route('filament.auth.verification-pending'));

        $this->get("/user/{$organization->slug}")->assertForbidden();
    });

    it('recuperação de senha envia notificação e redefine a senha do usuário aprovado', function (): void {
        /** @var TestCase $this */
        Notification::fake();

        ['user' => $user] = criarContaLoginLabSisKit(
            approved: true,
            suspended: false,
            verified: true,
            admin: false,
            withOrganization: true,
        );

        $this->get('/password-reset/request')->assertOk();

        Filament::setCurrentPanel('auth');

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertHasNoFormErrors();

        $token = null;

        Notification::assertSentTo($user, ResetPasswordNotification::class, function (ResetPasswordNotification $notification) use (&$token): bool {
            $token = $notification->token;

            return filled($token);
        });

        expect($token)->toBeString()->not->toBeEmpty();

        Livewire::test(ResetPassword::class, [
            'email' => $user->email,
            'token' => $token,
        ])
            ->fillForm([
                'password' => 'NovaSenhaForte123!',
                'passwordConfirmation' => 'NovaSenhaForte123!',
            ])
            ->call('resetPassword')
            ->assertHasNoFormErrors();

        expect(Hash::check('NovaSenhaForte123!', $user->fresh()->password))->toBeTrue();
    });

    it('logout encerra a sessão para conta aprovada, pendente ou suspensa e redireciona para home', function (bool $approved, bool $suspended, bool $admin, string $logoutUri): void {
        /** @var TestCase $this */
        ['user' => $user] = criarContaLoginLabSisKit(
            approved: $approved,
            suspended: $suspended,
            verified: true,
            admin: $admin,
            withOrganization: ! $admin,
        );

        $this->actingAs($user)
            ->post($logoutUri)
            ->assertRedirect(route('home'));

        $this->assertGuest();
    })->with([
        'admin aprovado em /admin/logout' => [true, false, true, '/admin/logout'],
        'usuário aprovado em /user/logout' => [true, false, false, '/user/logout'],
        'conta pendente em /logout' => [false, false, false, '/logout'],
        'conta suspensa em /logout' => [true, true, false, '/logout'],
    ]);
});
