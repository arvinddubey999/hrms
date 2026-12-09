<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FaceEmbedding;
use App\Models\FaceImage;
use App\Models\User;
use App\Services\FaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FaceEmbeddingRecognitionTest extends TestCase
{
    use RefreshDatabase;

    private function makeBasisVector(int $primaryIdx, float $secondaryMix = 0.0, int $secondaryIdx = 1): array
    {
        $vec = array_fill(0, 192, 0.0);
        $vec[$primaryIdx] = 1.0;
        if ($secondaryMix !== 0.0) {
            $vec[$secondaryIdx] = $secondaryMix;
        }
        return FaceService::normalizeEmbedding($vec);
    }

    private function makeUser(array $overrides = []): User
    {
        return User::create(array_merge([
            'first_name' => 'Test',
            'last_name' => 'User',
            'name' => 'Test User',
            'phone' => '99999' . rand(10000, 99999),
            'password' => Hash::make('secret123'),
            'role' => 'employee',
            'status' => 'active',
            'mobile_attendance' => true,
            'ai_selfie' => true,
            'punch_from' => 'anywhere',
            'api_token' => 'tok_' . uniqid(),
        ], $overrides));
    }

    public function test_embedding_normalization_and_model_version_isolation(): void
    {
        $u = $this->makeUser();
        $v = $this->makeBasisVector(0);

        $stored = FaceService::storeEmbedding($u, $v, 'mobilefacenet_192_v1', null, 'mobile', 42.5);
        $this->assertNotNull($stored);

        // Incompatible model version must be rejected
        $badVersion = FaceService::verifyUserEmbedding($u, $v, 'legacy_model_v0');
        $this->assertFalse($badVersion['matched']);

        // Compatible model version matches cleanly
        $good = FaceService::verifyUserEmbedding($u, $v, 'mobilefacenet_192_v1');
        $this->assertTrue($good['matched']);
        $this->assertGreaterThan(99.0, $good['confidence']);
    }

    public function test_self_verification_marks_own_punch_and_rejects_wrong_face_or_unenrolled_legacy_photo(): void
    {
        $empA = $this->makeUser(['first_name' => 'Arvind', 'last_name' => 'Dube', 'name' => 'Arvind Dube']);
        $empB = $this->makeUser(['first_name' => 'Rahul', 'last_name' => 'Sharma', 'name' => 'Rahul Sharma']);

        $vecA = $this->makeBasisVector(10);
        $vecB = $this->makeBasisVector(50);

        FaceService::storeEmbedding($empA, $vecA, 'mobilefacenet_192_v1');
        // Legacy face_images without MobileFaceNet embedding must NOT allow empB to verify
        FaceImage::create(['user_id' => $empB->id, 'path' => 'faces/legacy.jpg']);

        // 1. Un-enrolled empB rejected cleanly
        $resB = $this->withHeaders(['Authorization' => 'Bearer ' . $empB->api_token])
            ->postJson('/api/attendance/punch', [
                'type' => 'in',
                'lat' => 21.1702,
                'lng' => 72.8311,
                'face_embedding' => $vecB,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 2,
            ]);
        $resB->assertStatus(422);

        // 2. Wrong face (empB's face under empA's login) rejected strictly
        $wrongRes = $this->withHeaders(['Authorization' => 'Bearer ' . $empA->api_token])
            ->postJson('/api/attendance/punch', [
                'type' => 'in',
                'lat' => 21.1702,
                'lng' => 72.8311,
                'face_embedding' => $vecB,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 2,
            ]);
        $wrongRes->assertStatus(422);

        // 3. Genuine empA face marks punch IN
        $okRes = $this->withHeaders(['Authorization' => 'Bearer ' . $empA->api_token])
            ->postJson('/api/attendance/punch', [
                'type' => 'in',
                'lat' => 21.1702,
                'lng' => 72.8311,
                'face_embedding' => $vecA,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 2,
            ]);
        $okRes->assertStatus(200)->assertJsonPath('success', true);
        $this->assertEquals($empA->id, $okRes->json('employee.id'));

        // 4. Duplicate immediate punch blocked (20s cooldown)
        $dupRes = $this->withHeaders(['Authorization' => 'Bearer ' . $empA->api_token])
            ->postJson('/api/attendance/punch', [
                'type' => 'in',
                'lat' => 21.1702,
                'lng' => 72.8311,
                'face_embedding' => $vecA,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 2,
            ]);
        $dupRes->assertStatus(422);
    }

    public function test_auto_detect_strict_threshold_margin_and_security(): void
    {
        $company = Company::create(['name' => 'Tulsi Test']);
        $manager = $this->makeUser([
            'role' => 'admin',
            'company_id' => $company->id,
        ]);
        $empA = $this->makeUser(['first_name' => 'EmpA', 'company_id' => $company->id]);
        $empB = $this->makeUser(['first_name' => 'EmpB', 'company_id' => $company->id]);
        $stdEmployee = $this->makeUser(['role' => 'employee', 'company_id' => $company->id]);

        // EmpA & EmpB orthogonal embeddings
        $vecA = $this->makeBasisVector(5);
        $vecB = $this->makeBasisVector(25);
        FaceService::storeEmbedding($empA, $vecA, 'mobilefacenet_192_v1');
        FaceService::storeEmbedding($empB, $vecB, 'mobilefacenet_192_v1');

        // 1. Standard employee without permission cannot use auto_detect
        $this->withHeaders(['Authorization' => 'Bearer ' . $stdEmployee->api_token])
            ->postJson('/api/attendance/recognize-and-punch', [
                'lat' => 21.17,
                'lng' => 72.83,
                'face_embedding' => $vecA,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 2,
            ])->assertStatus(403);

        // 2. Unknown face (orthogonal to both) must be rejected
        $unknownVec = $this->makeBasisVector(120);
        $this->withHeaders(['Authorization' => 'Bearer ' . $manager->api_token])
            ->postJson('/api/attendance/recognize-and-punch', [
                'lat' => 21.17,
                'lng' => 72.83,
                'face_embedding' => $unknownVec,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 2,
            ])->assertStatus(422);

        // 3. Ambiguous face (scores ~0.707 against both EmpA and EmpB -> margin 0.0 < 0.08) must be rejected
        $ambiguousRaw = array_fill(0, 192, 0.0);
        $ambiguousRaw[5] = 1.0;
        $ambiguousRaw[25] = 0.99; // margin ~0.007
        $ambiguousVec = FaceService::normalizeEmbedding($ambiguousRaw);
        $this->withHeaders(['Authorization' => 'Bearer ' . $manager->api_token])
            ->postJson('/api/attendance/recognize-and-punch', [
                'lat' => 21.17,
                'lng' => 72.83,
                'face_embedding' => $ambiguousVec,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 2,
            ])->assertStatus(422);

        // 4. Genuine EmpA vector with spoofed employee_id=EmpB MUST still mark EmpA, NOT trust client employee_id
        $probeA = $this->makeBasisVector(5, 0.25, 40); // cosine ~0.97 with EmpA, 0.0 with EmpB
        $ok = $this->withHeaders(['Authorization' => 'Bearer ' . $manager->api_token])
            ->postJson('/api/attendance/recognize-and-punch', [
                'lat' => 21.17,
                'lng' => 72.83,
                'employee_id' => $empB->id,
                'face_embedding' => $probeA,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 2,
            ]);
        $ok->assertStatus(200);
        $this->assertEquals($empA->id, $ok->json('employee.id'));
    }

    public function test_pending_and_store_embeddings_migration_workflow(): void
    {
        $company = Company::create(['name' => 'Tulsi Test']);
        $admin = $this->makeUser(['role' => 'admin', 'company_id' => $company->id]);
        $emp = $this->makeUser(['first_name' => 'Legacy', 'company_id' => $company->id]);
        $fImg = FaceImage::create(['user_id' => $emp->id, 'path' => 'faces/legacy_photo.jpg']);

        $pendingRes = $this->withHeaders(['Authorization' => 'Bearer ' . $admin->api_token])
            ->getJson('/api/face-embeddings/pending');
        $pendingRes->assertStatus(200)->assertJsonPath('pending_count', 1);

        $vec = $this->makeBasisVector(33);
        $storeRes = $this->withHeaders(['Authorization' => 'Bearer ' . $admin->api_token])
            ->postJson('/api/face-embeddings/store', [
                'user_id' => $emp->id,
                'model_version' => 'mobilefacenet_192_v1',
                'source' => 'admin_sync',
                'items' => [
                    [
                        'face_image_id' => $fImg->id,
                        'embedding' => $vec,
                        'quality_score' => 55.0,
                    ],
                ],
            ]);
        $storeRes->assertStatus(200)->assertJsonPath('stored_count', 1);

        // No longer pending after migration
        $this->withHeaders(['Authorization' => 'Bearer ' . $admin->api_token])
            ->getJson('/api/face-embeddings/pending')
            ->assertStatus(200)
            ->assertJsonPath('pending_count', 0);
    }
}
