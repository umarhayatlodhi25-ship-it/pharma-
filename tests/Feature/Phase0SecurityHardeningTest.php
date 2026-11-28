<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase0SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_destructive_routes_are_removed(): void
    {
        $routes = [
            '/admin/setup',
            '/run-migrations-live',
            '/run-clear-medicines-live',
            '/create-roles-tables',
            '/cleanup-dummy',
            '/seed-medicines',
            '/seed-master-medicines',
            '/test-gemini',
            '/api/setup',
        ];

        foreach ($routes as $route) {
            $this->get($route)->assertStatus(404);
        }
    }

    public function test_public_registration_cannot_create_admin_user(): void
    {
        $response = $this->post('/register', [
            'name' => 'Attacker Admin',
            'email' => 'attacker@pharmacy.test',
            'password' => 'StrongPass123!',
            'role' => 'admin',
        ]);

        $response->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', ['email' => 'attacker@pharmacy.test']);
    }

    public function test_public_registration_creates_cashier_only(): void
    {
        $response = $this->post('/register', [
            'name' => 'Valid Cashier',
            'email' => 'cashier.new@pharmacy.test',
            'password' => 'StrongPass123!',
            'role' => 'cashier',
        ]);

        $response->assertRedirect('/pos');
        $this->assertDatabaseHas('users', [
            'email' => 'cashier.new@pharmacy.test',
            'role' => 'cashier',
        ]);
    }

    public function test_firebase_login_rejects_raw_email_without_id_token(): void
    {
        config(['firebase.auth_enabled' => true]);

        $response = $this->postJson('/login/firebase', [
            'email' => 'attacker@pharmacy.test',
            'name' => 'Attacker',
            'uid' => 'fake-uid',
        ]);

        $response->assertStatus(422);
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'attacker@pharmacy.test']);
    }

    public function test_firebase_login_rejects_forged_id_token(): void
    {
        config(['firebase.auth_enabled' => true]);

        $response = $this->postJson('/login/firebase', [
            'id_token' => 'invalid.jwt.token',
        ]);

        $response->assertStatus(401);
        $this->assertGuest();
    }

    public function test_firebase_login_verifies_signed_jwt_and_denies_unregistered_users(): void
    {
        config(['firebase.auth_enabled' => true]);

        $sslConfig = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        if (file_exists('C:/xampp/php/extras/ssl/openssl.cnf')) {
            $sslConfig['config'] = 'C:/xampp/php/extras/ssl/openssl.cnf';
        } elseif (file_exists('C:/php/extras/ssl/openssl.cnf')) {
            $sslConfig['config'] = 'C:/php/extras/ssl/openssl.cnf';
        }

        $keyPair = openssl_pkey_new($sslConfig);
        $this->assertNotFalse($keyPair, 'OpenSSL keypair generation failed.');
        openssl_pkey_export($keyPair, $privateKey, null, $sslConfig);

        $csr = openssl_csr_new(['CN' => 'test-firebase'], $keyPair, $sslConfig);
        $x509 = openssl_csr_sign($csr, null, $keyPair, 1, $sslConfig);
        openssl_x509_export($x509, $certPem);

        $projectId = 'pharmacymanagesystem';
        config(['services.firebase.project_id' => $projectId]);
        Cache::put('firebase_google_x509_certs', ['test-kid-1' => $certPem], 300);

        $makeJwt = function (array $claims) use ($privateKey): string {
            $b64 = fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
            $header = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'test-kid-1']));
            $payload = $b64(json_encode($claims));
            openssl_sign("{$header}.{$payload}", $sig, $privateKey, OPENSSL_ALGO_SHA256);
            return "{$header}.{$payload}." . $b64($sig);
        };

        $now = time();

        // 1. Unregistered email must NOT auto-provision an admin
        $unregisteredJwt = $makeJwt([
            'iss' => "https://securetoken.google.com/{$projectId}",
            'aud' => $projectId,
            'sub' => 'google-uid-999',
            'email' => 'stranger@pharmacy.test',
            'email_verified' => true,
            'iat' => $now,
            'exp' => $now + 3600,
        ]);

        $this->postJson('/login/firebase', ['id_token' => $unregisteredJwt])
            ->assertStatus(403);
        $this->assertDatabaseMissing('users', ['email' => 'stranger@pharmacy.test']);

        // 2. Registered active user can log in with verified token
        $user = User::factory()->create([
            'email' => 'pharmacist@pharmacy.test',
            'role' => 'pharmacist',
            'status' => 'active',
        ]);

        $validJwt = $makeJwt([
            'iss' => "https://securetoken.google.com/{$projectId}",
            'aud' => $projectId,
            'sub' => 'google-uid-123',
            'email' => 'pharmacist@pharmacy.test',
            'email_verified' => true,
            'iat' => $now,
            'exp' => $now + 3600,
        ]);

        $this->postJson('/login/firebase', ['id_token' => $validJwt])
            ->assertStatus(200)
            ->assertJson(['success' => true, 'redirect' => '/dashboard']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_local_login_works_offline_without_firebase(): void
    {
        config(['services.firebase.database_url' => 'http://127.0.0.1:59999']);

        $admin = User::factory()->create([
            'email' => 'offline.admin@pharmacy.test',
            'password' => Hash::make('SecretPass123!'),
            'role' => 'admin',
            'status' => 'active',
        ]);

        $response = $this->post('/login', [
            'email' => 'offline.admin@pharmacy.test',
            'password' => 'SecretPass123!',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin);
    }

    public function test_password_reset_requires_valid_unexpired_token(): void
    {
        $user = User::factory()->create([
            'email' => 'reset.user@pharmacy.test',
            'password' => Hash::make('OldPassword123!'),
            'role' => 'pharmacist',
        ]);

        // Forgot password must NOT redirect directly to reset form
        $forgotResp = $this->post('/forgot-password', ['email' => $user->email]);
        $forgotResp->assertRedirect();
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

        // Reset with invalid token must fail
        $this->post('/reset-password', [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertSessionHasErrors('token');

        $this->assertTrue(Hash::check('OldPassword123!', $user->fresh()->password));

        // Reset with valid token succeeds and deletes token
        $plainToken = 'valid-secure-reset-token-64-chars';
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => Hash::make($plainToken), 'created_at' => now()]
        );

        $this->post('/reset-password', [
            'token' => $plainToken,
            'email' => $user->email,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('NewPassword123!', $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_svg_logo_upload_is_rejected_and_png_is_accepted(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);

        $svgFile = UploadedFile::fake()->createWithContent(
            'evil.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
        );

        $this->actingAs($admin)
            ->put(route('settings.profile.update'), [
                'account_name' => 'Test Pharmacy',
                'currency' => 'PKR',
                'timezone' => 'Asia/Karachi',
                'logo' => $svgFile,
            ])
            ->assertSessionHasErrors('logo');

        $pngFile = UploadedFile::fake()->image('logo.png', 200, 200);

        $this->actingAs($admin)
            ->put(route('settings.profile.update'), [
                'account_name' => 'Test Pharmacy',
                'currency' => 'PKR',
                'timezone' => 'Asia/Karachi',
                'logo' => $pngFile,
            ])
            ->assertRedirect(route('settings.index', ['tab' => 'profile']));
    }

    public function test_role_authorization_blocks_non_admin_from_settings_and_migration(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($cashier)->get('/settings')->assertRedirect('/pos');
        $this->actingAs($cashier)->get('/admin/migration')->assertRedirect('/pos');
    }

    public function test_firestore_rules_are_deny_by_default_and_not_public(): void
    {
        $rules = file_get_contents(base_path('firestore.rules'));
        $this->assertIsString($rules);
        $this->assertStringNotContainsString('allow read, write: if true', $rules);
        $this->assertStringNotContainsString('allow read: if true', $rules);
        $this->assertStringNotContainsString('allow write: if true', $rules);
        $this->assertStringContainsString('allow read, write: if false', $rules);
        $this->assertStringContainsString('belongsToPharmacy', $rules);
        $this->assertStringContainsString('belongsToBranch', $rules);
    }

    public function test_offline_assets_are_bundled_without_cdn_dependencies(): void
    {
        $this->assertFileExists(public_path('build/manifest.json'));

        $appLayout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $adminLayout = file_get_contents(resource_path('views/layouts/admin.blade.php'));

        $this->assertStringNotContainsString('cdn.tailwindcss.com', $appLayout);
        $this->assertStringNotContainsString('cdnjs.cloudflare.com', $appLayout);
        $this->assertStringNotContainsString('ui-avatars.com', $appLayout);
        $this->assertStringNotContainsString('partials.firebase', $appLayout);

        $this->assertStringNotContainsString('cdn.tailwindcss.com', $adminLayout);
        $this->assertStringNotContainsString('cdnjs.cloudflare.com', $adminLayout);
        $this->assertStringNotContainsString('partials.firebase', $adminLayout);
    }
}
