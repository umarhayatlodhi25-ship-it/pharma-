<?php

namespace Tests\Feature;

use App\Livewire\Pos\PosCounter;
use App\Models\Category;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\User;
use App\Services\Firebase\CloudBackupService;
use App\Services\Firebase\FirebaseConnectivityService;
use App\Services\Firebase\FirebaseHealthService;
use App\Services\Firebase\FirebaseStorageService;
use App\Services\Firebase\FirestoreService;
use App\Services\FirebaseIdentityService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class Phase2FirebaseFoundationTest extends TestCase
{
    use RefreshDatabase;

    private function makeSignedJwt(array $claims, string &$certPem): string
    {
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
        $this->assertNotFalse($keyPair);
        openssl_pkey_export($keyPair, $privateKey, null, $sslConfig);
        $csr = openssl_csr_new(['CN' => 'test-firebase'], $keyPair, $sslConfig);
        $x509 = openssl_csr_sign($csr, null, $keyPair, 1, $sslConfig);
        openssl_x509_export($x509, $certPem);

        $b64 = fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $header = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'phase2-kid']));
        $payload = $b64(json_encode($claims));
        openssl_sign("{$header}.{$payload}", $sig, $privateKey, OPENSSL_ALGO_SHA256);

        return "{$header}.{$payload}." . $b64($sig);
    }

    public function test_firebase_services_fail_gracefully_when_unavailable(): void
    {
        config([
            'firebase.project_id' => '',
            'firebase.credentials_path' => storage_path('app/private/nonexistent-sa.json'),
            'firebase.storage_bucket' => '',
        ]);

        $health = app(FirebaseConnectivityService::class)->status();
        $this->assertFalse($health['credentials_present']);
        $this->assertFalse($health['reachable']);

        config(['firebase.firestore_enabled' => false, 'firebase.storage_enabled' => false]);

        $docRes = app(FirestoreService::class)->getDocument('pharmacies/p1');
        $this->assertFalse($docRes['ok']);
        $this->assertNotNull($docRes['error']);

        $storeRes = app(FirebaseStorageService::class)->uploadObject('backups/test.enc', 'data');
        $this->assertFalse($storeRes['ok']);
        $this->assertNotEmpty($storeRes['sha256']);
    }

    public function test_wrong_project_firebase_token_is_rejected(): void
    {
        config([
            'firebase.auth_enabled' => true,
            'services.firebase.project_id' => 'expected-pharma-prod',
        ]);

        $certPem = '';
        $wrongProjectJwt = $this->makeSignedJwt([
            'iss' => 'https://securetoken.google.com/other-rogue-project',
            'aud' => 'other-rogue-project',
            'sub' => 'uid-rogue-1',
            'email' => 'admin@pharma.test',
            'email_verified' => true,
            'iat' => time(),
            'exp' => time() + 3600,
        ], $certPem);

        Cache::put('firebase_google_x509_certs', ['phase2-kid' => $certPem], 300);

        $this->postJson('/login/firebase', ['id_token' => $wrongProjectJwt])->assertStatus(401);
    }

    public function test_expired_and_invalid_firebase_tokens_are_rejected(): void
    {
        $projectId = 'test-pharma-project';
        config([
            'firebase.auth_enabled' => true,
            'services.firebase.project_id' => $projectId,
        ]);

        $certPem = '';
        $expiredJwt = $this->makeSignedJwt([
            'iss' => "https://securetoken.google.com/{$projectId}",
            'aud' => $projectId,
            'sub' => 'uid-expired-1',
            'email' => 'admin@pharma.test',
            'email_verified' => true,
            'iat' => time() - 7200,
            'exp' => time() - 3600,
        ], $certPem);

        Cache::put('firebase_google_x509_certs', ['phase2-kid' => $certPem], 300);

        $this->postJson('/login/firebase', ['id_token' => $expiredJwt])->assertStatus(401);
        $this->postJson('/login/firebase', ['id_token' => 'not.a.valid.jwt'])->assertStatus(401);
    }

    public function test_duplicate_firebase_identity_mapping_is_prevented(): void
    {
        $user1 = User::factory()->create(['email' => 'u1@pharma.test', 'role' => 'pharmacist']);
        $user2 = User::factory()->create(['email' => 'u2@pharma.test', 'role' => 'cashier']);

        $this->assertNotEmpty($user1->uuid);
        $this->assertNotEmpty($user2->uuid);
        $this->assertNotSame($user1->uuid, $user2->uuid);

        $identityService = app(FirebaseIdentityService::class);
        $identityService->linkUid($user1, 'fb-uid-unique-100');
        $this->assertNotNull($user1->fresh()->firebase_linked_at);

        // Mapping the same Firebase UID to a second local user must fail
        $this->expectException(DomainException::class);
        $identityService->linkUid($user2, 'fb-uid-unique-100');
    }

    public function test_conflicting_firebase_uid_on_existing_user_returns_409(): void
    {
        $user = User::factory()->create([
            'email' => 'bound@pharma.test',
            'role' => 'pharmacist',
            'firebase_uid' => 'original-uid-1',
        ]);

        $res = app(FirebaseIdentityService::class)->resolveOrBindUser([
            'sub' => 'different-uid-2',
            'email' => $user->email,
            'email_verified' => true,
        ]);

        $this->assertFalse($res['ok']);
        $this->assertSame(409, $res['status']);
    }

    public function test_firestore_and_cloud_storage_rules_enforce_tenant_isolation_and_deny_by_default(): void
    {
        $firestoreRules = (string) file_get_contents(base_path('firestore.rules'));
        $storageRules = (string) file_get_contents(base_path('storage.rules'));

        $this->assertStringContainsString('belongsToPharmacy(pharmacyId)', $firestoreRules);
        $this->assertStringContainsString('belongsToBranch(pharmacyId, branchId)', $firestoreRules);
        $this->assertStringContainsString('allow read, write: if false;', $firestoreRules);

        $this->assertStringNotContainsString('allow read, write: if true', $storageRules);
        $this->assertStringNotContainsString('|| hasRole([\'admin\'])', $storageRules);
        $this->assertStringContainsString('(belongsToPharmacy(pharmacyId) && hasRole([\'admin\']))', $storageRules);
        $this->assertStringContainsString('allow read, write: if false;', $storageRules);
        $this->assertStringContainsString('belongsToPharmacy(pharmacyId)', $storageRules);
        $this->assertStringContainsString('belongsToBranch(pharmacyId, branchId)', $storageRules);
        $this->assertStringContainsString('/pharmacies/{pharmacyId}/documents/{fileName}', $storageRules);
        $this->assertStringContainsString('/pharmacies/{pharmacyId}/branches/{branchId}/products/{fileName}', $storageRules);
        $this->assertStringContainsString('/pharmacies/{pharmacyId}/branches/{branchId}/reports/{fileName}', $storageRules);
        $this->assertStringContainsString('/pharmacies/{pharmacyId}/branches/{branchId}/attachments/{fileName}', $storageRules);
        $this->assertStringContainsString('/backups/{pharmacyId}/{branchId}/{fileName}', $storageRules);
        $this->assertStringContainsString('image/(png|jpeg|jpg|webp)', $storageRules);
    }

    public function test_encrypted_cloud_backup_strips_secrets_and_verifies_integrity_offline(): void
    {
        Storage::fake('local');
        config([
            'firebase.credentials_path' => storage_path('app/private/nonexistent-sa.json'),
            'firebase.backup_encryption_key' => 'base64:' . base64_encode(random_bytes(32)),
            'firebase.pharmacy_id' => 'pharma-uuid-01',
            'firebase.branch_id' => 'branch-uuid-01',
        ]);

        $backupService = app(CloudBackupService::class);
        $result = $backupService->createEncryptedBackup([
            'sales_count' => 42,
            'password' => 'SHOULD_BE_STRIPPED',
            'api_key' => 'SHOULD_BE_STRIPPED',
        ], true);

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['cloud_uploaded']); // Offline graceful fallback
        Storage::disk('local')->assertExists($result['local_archive_path']);
        Storage::disk('local')->assertExists($result['local_manifest_path']);

        $encrypted = Storage::disk('local')->get($result['local_archive_path']);
        $this->assertSame($result['sha256'], hash('sha256', $encrypted));

        $decryptedGzip = $backupService->decryptBytes($encrypted);
        $this->assertNotFalse($decryptedGzip);
        $decoded = json_decode(gzdecode($decryptedGzip), true);
        $this->assertSame(42, $decoded['sales_count']);
        $this->assertArrayNotHasKey('password', $decoded);
        $this->assertArrayNotHasKey('api_key', $decoded);
    }

    public function test_local_login_and_pos_work_without_internet(): void
    {
        config(['firebase.project_id' => '', 'firebase.credentials_path' => '']);

        $cashier = User::factory()->create([
            'email' => 'offline.pos@pharma.test',
            'password' => Hash::make('OfflinePass123!'),
            'role' => 'cashier',
            'status' => 'active',
        ]);

        $this->post('/login', [
            'email' => 'offline.pos@pharma.test',
            'password' => 'OfflinePass123!',
        ])->assertRedirect('/pos');

        $category = Category::create(['name' => 'Syrups', 'slug' => 'syrups', 'product_type' => 'medicine']);
        $med = Medicine::create([
            'category_id' => $category->id,
            'name' => 'Brufen Syrup',
            'product_type' => 'medicine',
            'unit_price' => 120.00,
            'base_unit' => 'Bottle',
        ]);
        MedicineBatch::create([
            'medicine_id' => $med->id,
            'batch_number' => 'SYR-01',
            'quantity' => 10,
            'purchase_price' => 90.00,
            'selling_price' => 120.00,
            'expiry_date' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);

        Livewire::actingAs($cashier)
            ->test(PosCounter::class)
            ->call('addToCart', $med->id)
            ->call('checkout')
            ->assertSet('showInvoiceModal', true);

        $this->assertDatabaseHas('sales', ['total_amount' => 120.00]);
    }

    public function test_firebase_auth_disabled_returns_503_and_never_links_user(): void
    {
        $projectId = 'test-pharma-project';
        config([
            'firebase.auth_enabled' => false,
            'services.firebase.project_id' => $projectId,
        ]);

        $user = User::factory()->create([
            'email' => 'disabled.fb@pharma.test',
            'role' => 'pharmacist',
            'firebase_uid' => null,
        ]);

        $certPem = '';
        $validJwt = $this->makeSignedJwt([
            'iss' => "https://securetoken.google.com/{$projectId}",
            'aud' => $projectId,
            'sub' => 'uid-should-not-link',
            'email' => $user->email,
            'email_verified' => true,
            'iat' => time(),
            'exp' => time() + 3600,
        ], $certPem);
        Cache::put('firebase_google_x509_certs', ['phase2-kid' => $certPem], 300);

        $this->postJson('/login/firebase', ['id_token' => $validJwt])
            ->assertStatus(503);

        $this->assertGuest();
        $this->assertNull($user->fresh()->firebase_uid);
        $this->assertNull($user->fresh()->firebase_linked_at);
    }

    public function test_firestore_and_storage_services_enforce_server_side_tenant_path_validation(): void
    {
        config([
            'firebase.pharmacy_id' => 'pharma-a',
            'firebase.firestore_enabled' => false,
            'firebase.storage_enabled' => false,
        ]);

        $firestore = app(FirestoreService::class);
        $storage = app(FirebaseStorageService::class);

        // Background job without explicit tenant context fails closed (even if config is set)
        $noContext = $firestore->getDocument('pharmacies/pharma-a/branches/br-1/sales/s1');
        $this->assertFalse($noContext['ok']);
        $this->assertStringContainsString('Missing or invalid pharmacy tenant context', $noContext['error']);

        // Background job with explicit validated context: cross-pharmacy read/write rejected
        $crossRead = $firestore->getDocument('pharmacies/pharma-b/branches/br-1/sales/s1', 'pharma-a');
        $this->assertFalse($crossRead['ok']);
        $this->assertStringContainsString('Cross-pharmacy', $crossRead['error']);

        $crossWrite = $firestore->setDocument('pharmacies/pharma-b/branches/br-1/sales/s1', ['total' => 10], 'pharma-a');
        $this->assertFalse($crossWrite['ok']);
        $this->assertStringContainsString('Cross-pharmacy', $crossWrite['error']);

        // Path traversal rejected
        $traversal = $firestore->getDocument('pharmacies/pharma-a/../pharma-b/branches/br-1/sales/s1', 'pharma-a');
        $this->assertFalse($traversal['ok']);
        $this->assertStringContainsString('unsafe path', $traversal['error']);

        // Global medicine master read allowed (reaches disabled check, not path rejection)
        $globalRead = $firestore->getDocument('global/medicine_master/med-001');
        $this->assertFalse($globalRead['ok']);
        $this->assertSame('Firestore integration is disabled.', $globalRead['error']);

        // Global medicine master write rejected
        $globalWrite = $firestore->setDocument('global/medicine_master/med-001', ['name' => 'Tampered'], 'pharma-a');
        $this->assertFalse($globalWrite['ok']);
        $this->assertStringContainsString('read-only', $globalWrite['error']);

        // Storage cross-pharmacy & background context checks
        $crossStorage = $storage->uploadObject('pharmacies/pharma-b/branches/br-1/documents/a.pdf', 'pdf', 'application/pdf', 'pharma-a');
        $this->assertFalse($crossStorage['ok']);
        $this->assertStringContainsString('Cross-pharmacy', $crossStorage['error']);

        $validStorage = $storage->uploadObject('pharmacies/pharma-a/branches/br-1/documents/a.pdf', 'pdf', 'application/pdf', 'pharma-a');
        $this->assertFalse($validStorage['ok']);
        $this->assertSame('Firebase Cloud Storage integration is disabled.', $validStorage['error']);
    }

    public function test_authenticated_user_tenant_isolation_never_falls_back_to_config(): void
    {
        config([
            'firebase.pharmacy_id' => 'default-config-pharma',
            'firebase.firestore_enabled' => false,
            'firebase.storage_enabled' => false,
        ]);

        $firestore = app(FirestoreService::class);
        $storage = app(FirebaseStorageService::class);

        // 1. Authenticated user with null pharmacy_id is denied (even though config is set)
        $nullTenantUser = User::factory()->create(['pharmacy_id' => null, 'role' => 'admin']);
        $this->actingAs($nullTenantUser);
        $resNull = $firestore->getDocument('pharmacies/default-config-pharma/branches/br-1/sales/s1');
        $this->assertFalse($resNull['ok']);
        $this->assertStringContainsString('Missing or invalid pharmacy tenant context', $resNull['error']);

        // 2. Authenticated user with empty pharmacy_id is denied
        $emptyTenantUser = User::factory()->create(['pharmacy_id' => '', 'role' => 'admin']);
        $this->actingAs($emptyTenantUser);
        $resEmpty = $storage->uploadObject('pharmacies/default-config-pharma/branches/br-1/documents/a.pdf', 'pdf');
        $this->assertFalse($resEmpty['ok']);
        $this->assertStringContainsString('Missing or invalid pharmacy tenant context', $resEmpty['error']);

        // 3. Authenticated user from Pharmacy A: allowed in Pharmacy A, denied in Pharmacy B & default-config-pharma
        $pharmaAUser = User::factory()->create(['pharmacy_id' => 'pharma-alpha', 'role' => 'pharmacist']);
        $this->actingAs($pharmaAUser);

        $ownRes = $firestore->getDocument('pharmacies/pharma-alpha/branches/br-1/medicines/m1');
        $this->assertSame('Firestore integration is disabled.', $ownRes['error']);

        // Cannot access Pharmacy B even if caller attempts to pass 'pharma-beta' override
        $crossRes = $firestore->getDocument('pharmacies/pharma-beta/branches/br-1/medicines/m1', 'pharma-beta');
        $this->assertStringContainsString('Cross-pharmacy', $crossRes['error']);

        // Cannot access config default pharmacy either
        $configRes = $firestore->getDocument('pharmacies/default-config-pharma/branches/br-1/medicines/m1');
        $this->assertStringContainsString('Cross-pharmacy', $configRes['error']);

        // Global medicine master read remains allowed for authenticated user
        $globalRes = $firestore->getDocument('global/medicine_master/med-001');
        $this->assertSame('Firestore integration is disabled.', $globalRes['error']);
    }

    public function test_user_firebase_linked_at_is_cast_to_datetime(): void
    {
        $user = User::factory()->create(['role' => 'pharmacist']);
        app(FirebaseIdentityService::class)->linkUid($user, 'fb-cast-test-1');

        $fresh = $user->fresh();
        $this->assertInstanceOf(\Illuminate\Support\Carbon::class, $fresh->firebase_linked_at);
    }
}

