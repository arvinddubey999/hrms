<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyGeofence;
use App\Models\FaceEmbedding;
use App\Models\FaceImage;
use App\Models\Task;
use App\Models\User;
use App\Services\FaceService;
use App\Services\GeoService;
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
                'liveness_frames' => 3,
                'liveness_verified' => true,
            ]);
        $resB->assertStatus(422);

        // 1b. Static photo / unverified liveness rejected strictly
        $spoofRes = $this->withHeaders(['Authorization' => 'Bearer ' . $empA->api_token])
            ->postJson('/api/attendance/punch', [
                'type' => 'in',
                'lat' => 21.1702,
                'lng' => 72.8311,
                'face_embedding' => $vecA,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 2,
                'liveness_verified' => false,
            ]);
        $spoofRes->assertStatus(422);

        // 2. Wrong face (empB's face under empA's login) rejected strictly
        $wrongRes = $this->withHeaders(['Authorization' => 'Bearer ' . $empA->api_token])
            ->postJson('/api/attendance/punch', [
                'type' => 'in',
                'lat' => 21.1702,
                'lng' => 72.8311,
                'face_embedding' => $vecB,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 3,
                'liveness_verified' => true,
            ]);
        $wrongRes->assertStatus(422);

        // 3. Genuine empA face with verified liveness marks punch IN
        $okRes = $this->withHeaders(['Authorization' => 'Bearer ' . $empA->api_token])
            ->postJson('/api/attendance/punch', [
                'type' => 'in',
                'lat' => 21.1702,
                'lng' => 72.8311,
                'face_embedding' => $vecA,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 3,
                'liveness_verified' => true,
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
                'liveness_frames' => 3,
                'liveness_verified' => true,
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
                'liveness_frames' => 3,
                'liveness_verified' => true,
            ])->assertStatus(403);

        // 2. Unknown face (orthogonal to both) must be rejected
        $unknownVec = $this->makeBasisVector(120);
        $this->withHeaders(['Authorization' => 'Bearer ' . $manager->api_token])
            ->postJson('/api/attendance/recognize-and-punch', [
                'lat' => 21.17,
                'lng' => 72.83,
                'face_embedding' => $unknownVec,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 3,
                'liveness_verified' => true,
            ])->assertStatus(422);

        // 3. Ambiguous face (scores ~0.707 against both EmpA and EmpB -> below 0.74 threshold and 0 margin) must be rejected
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
                'liveness_frames' => 3,
                'liveness_verified' => true,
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
                'liveness_frames' => 3,
                'liveness_verified' => true,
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

    public function test_strict_company_geofence_radius_and_task_reply_status_update(): void
    {
        $companyA = Company::create(['name' => 'Company A']);
        $companyB = Company::create(['name' => 'Company B']);

        // Create IDs 1 & 2 first since User::isSuperAdmin treats IDs 1 & 2 as Super Admin
        $this->makeUser(['role' => 'super_admin', 'company_id' => $companyA->id]);
        $this->makeUser(['role' => 'admin', 'company_id' => $companyA->id]);

        $empA = $this->makeUser([
            'company_id' => $companyA->id,
            'punch_from' => 'geofence',
            'ai_selfie' => false,
        ]);

        CompanyGeofence::create([
            'company_id' => $companyA->id,
            'assigned_companies' => [$companyA->id],
            'name' => 'Company A Plant',
            'address' => 'Plant Address',
            'latitude' => 21.170000,
            'longitude' => 72.830000,
            'radius' => 100,
            'status' => 'active',
        ]);

        CompanyGeofence::create([
            'company_id' => $companyB->id,
            'assigned_companies' => [$companyB->id],
            'name' => 'Company B Plant',
            'address' => 'Other Company Plant',
            'latitude' => 21.250000,
            'longitude' => 72.900000,
            'radius' => 100,
            'status' => 'active',
        ]);

        // Inside 100m of Company A -> allowed
        $this->assertTrue(GeoService::insideOffice(21.170300, 72.830000, null, $empA));
        // ~220m away from Company A (would have passed with old +150m/300m buffer) -> strictly rejected
        $this->assertFalse(GeoService::insideOffice(21.172000, 72.830000, null, $empA));
        // At Company B geofence -> rejected because empA belongs to Company A
        $this->assertFalse(GeoService::insideOffice(21.250000, 72.900000, null, $empA));

        // API task reply + status update together
        $task = Task::create([
            'title' => 'Verify Combined Reply & Status',
            'status' => 'pending',
            'priority' => 'medium',
            'assigned_to' => $empA->id,
            'created_by' => $empA->id,
        ]);

        $replyRes = $this->withHeaders(['Authorization' => 'Bearer ' . $empA->api_token])
            ->postJson("/api/tasks/{$task->id}/reply", [
                'message' => 'Started work on this task',
                'status' => 'in_progress',
            ]);
        $replyRes->assertStatus(200)->assertJsonPath('ok', true);
        $this->assertEquals('in_progress', $task->fresh()->status);
    }

    public function test_geofence_status_endpoint_and_auto_detect_geofence_enforcement(): void
    {
        $company = Company::create(['name' => 'Geo Co']);
        $manager = $this->makeUser(['role' => 'admin', 'company_id' => $company->id]);
        $empGeo = $this->makeUser([
            'first_name' => 'Office',
            'last_name' => 'Worker',
            'name' => 'Office Worker',
            'company_id' => $company->id,
            'punch_from' => 'geofence',
        ]);

        $vec = $this->makeBasisVector(15);
        FaceService::storeEmbedding($empGeo, $vec, 'mobilefacenet_192_v1');

        CompanyGeofence::create([
            'company_id' => $company->id,
            'assigned_companies' => [$company->id],
            'name' => 'HQ Office',
            'address' => 'Surat HQ',
            'latitude' => 21.170000,
            'longitude' => 72.830000,
            'radius' => 100,
            'status' => 'active',
        ]);

        // 1. /api/attendance/geofence-status outside radius returns inside=false + exact message
        $outGeo = $this->withHeaders(['Authorization' => 'Bearer ' . $empGeo->api_token])
            ->getJson('/api/attendance/geofence-status?lat=21.190000&lng=72.850000');
        $outGeo->assertStatus(200)
            ->assertJsonPath('geofence_required', true)
            ->assertJsonPath('inside', false)
            ->assertJsonPath('message', 'You are not within the allowed location radius');

        // 2. /api/attendance/geofence-status inside radius returns inside=true
        $inGeo = $this->withHeaders(['Authorization' => 'Bearer ' . $empGeo->api_token])
            ->getJson('/api/attendance/geofence-status?lat=21.170100&lng=72.830000');
        $inGeo->assertStatus(200)
            ->assertJsonPath('geofence_required', true)
            ->assertJsonPath('inside', true);

        // 3. AI Auto-Detect Staff outside geofence must fail validation BEFORE marking IN/OUT
        $autoOut = $this->withHeaders(['Authorization' => 'Bearer ' . $manager->api_token])
            ->postJson('/api/attendance/recognize-and-punch', [
                'lat' => 21.190000,
                'lng' => 72.850000,
                'face_embedding' => $vec,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 3,
                'liveness_verified' => true,
            ]);
        $autoOut->assertStatus(422)->assertJsonPath('outside_geofence', true);
        $this->assertDatabaseCount('attendance_punches', 0);

        // 4. AI Auto-Detect Staff inside geofence succeeds cleanly
        $autoIn = $this->withHeaders(['Authorization' => 'Bearer ' . $manager->api_token])
            ->postJson('/api/attendance/recognize-and-punch', [
                'lat' => 21.170100,
                'lng' => 72.830000,
                'face_embedding' => $vec,
                'face_model_version' => 'mobilefacenet_192_v1',
                'liveness_frames' => 3,
                'liveness_verified' => true,
            ]);
        $autoIn->assertStatus(200)->assertJsonPath('success', true);
        $this->assertDatabaseCount('attendance_punches', 1);
    }

    public function test_history_returns_recent_months_starting_with_current_month(): void
    {
        $emp = $this->makeUser(['first_name' => 'Month', 'last_name' => 'Staff', 'name' => 'Month Staff']);
        $res = $this->withHeaders(['Authorization' => 'Bearer ' . $emp->api_token])
            ->getJson('/api/attendance/history');

        $res->assertStatus(200);
        $recent = $res->json('recent_months');
        $this->assertIsArray($recent);
        $this->assertNotEmpty($recent);

        $nowIst = now('Asia/Kolkata');
        $this->assertEquals($nowIst->month, $recent[0]['month']);
        $this->assertEquals($nowIst->year, $recent[0]['year']);
    }

    public function test_branch_geofence_employee_exclusivity_admin_office_and_stat_modal_scoping(): void
    {
        $compA = Company::create(['name' => 'Tulsi Fabrics India Private Limited']);
        $compB = Company::create(['name' => 'Other Company']);

        // Create IDs 1 & 2 (Super Admin & user #2)
        $this->makeUser(['role' => 'super_admin', 'company_id' => $compA->id]);
        $this->makeUser(['role' => 'super_admin', 'company_id' => $compB->id]);

        // Company-scoped Admin (ID > 2, role = admin, only compA access) with punch_from = geofence
        $compAdmin = $this->makeUser([
            'first_name' => 'Comp',
            'last_name' => 'Admin',
            'name' => 'Comp Admin',
            'role' => 'admin',
            'company_id' => $compA->id,
            'accessible_company_ids' => [$compA->id],
            'punch_from' => 'geofence',
            'permissions' => ['employee.view', 'attendance.view', 'attendance.mark', 'attendance.edit'],
        ]);

        // Ankit explicitly assigned ONLY to TULSI HOUSE; General staff in compA; Other staff in compB
        $empAnkit = $this->makeUser([
            'first_name' => 'Ankit',
            'last_name' => 'Kumar',
            'name' => 'Ankit Kumar',
            'company_id' => $compA->id,
            'punch_from' => 'geofence',
        ]);
        $empGeneral = $this->makeUser([
            'first_name' => 'General',
            'last_name' => 'Staff',
            'name' => 'General Staff',
            'company_id' => $compA->id,
            'punch_from' => 'geofence',
        ]);
        $empOtherCo = $this->makeUser([
            'first_name' => 'OutsideCo',
            'last_name' => 'Staff',
            'name' => 'OutsideCo Staff',
            'company_id' => $compB->id,
            'punch_from' => 'geofence',
        ]);

        // Broad company-wide Kohinoor Market (150m radius) & specific Tulsi House (10m radius, >500m away)
        CompanyGeofence::create([
            'company_id' => $compA->id,
            'assigned_companies' => [$compA->id],
            'name' => 'Kohinoor Market',
            'address' => 'Kohinoor Market',
            'latitude' => 21.188536,
            'longitude' => 72.837354,
            'radius' => 150,
            'status' => 'active',
        ]);
        CompanyGeofence::create([
            'company_id' => $compA->id,
            'assigned_companies' => [$compA->id],
            'assigned_employees' => [(string) $empAnkit->id],
            'name' => 'TULSI HOUSE',
            'address' => 'TULSI HOUSE',
            'latitude' => 21.180000,
            'longitude' => 72.830000,
            'radius' => 10,
            'status' => 'active',
        ]);

        // Main Web Settings Office Location
        \App\Models\Setting::current()->update([
            'company_name' => 'Tulsi Group',
            'office_lat' => 21.150000,
            'office_lng' => 72.810000,
            'geofence_radius_m' => 100,
        ]);

        // 1. Ankit at Kohinoor Market -> MUST be rejected (he is explicitly assigned to TULSI HOUSE only!)
        $this->assertFalse(GeoService::insideOffice(21.188536, 72.837354, null, $empAnkit));
        // 2. Ankit at TULSI HOUSE -> allowed
        $this->assertTrue(GeoService::insideOffice(21.180000, 72.830000, null, $empAnkit));
        // 3. General Staff of CompA (not explicitly bound to TULSI HOUSE) can punch at Kohinoor Market
        $this->assertTrue(GeoService::insideOffice(21.188536, 72.837354, null, $empGeneral));

        // 4. Company Admin (even though not in TULSI HOUSE assigned_employees) can punch at Web Settings Office & CompA geofences
        $this->assertTrue(GeoService::insideOffice(21.150000, 72.810000, null, $compAdmin));
        $this->assertTrue(GeoService::insideOffice(21.180000, 72.830000, null, $compAdmin));

        // 5. Stat Modal for Company Admin must ONLY return CompA users, NEVER CompB users
        $statRes = $this->actingAs($compAdmin)->getJson('/attendances/stat-modal?type=not_marked');
        $statRes->assertStatus(200);
        $names = collect($statRes->json('employees'))->pluck('user_name')->all();
        $this->assertContains('Ankit Kumar', $names);
        $this->assertNotContains('OutsideCo Staff', $names);

        // 6. Regular employee cannot manually add punches & gets can_add_attendance=false, can_edit_attendance=false
        $this->withHeaders(['Authorization' => 'Bearer ' . $empAnkit->api_token])
            ->getJson('/api/me')
            ->assertStatus(200)
            ->assertJsonPath('user.can_add_attendance', false)
            ->assertJsonPath('user.can_edit_attendance', false);

        $this->withHeaders(['Authorization' => 'Bearer ' . $empAnkit->api_token])
            ->postJson('/api/attendance/manual-store', [
                'user_id' => $empAnkit->id,
                'status' => 'in',
                'work_date' => now('Asia/Kolkata')->toDateString(),
            ])->assertStatus(403);

        // 7. Login & Payslip no longer contain ADCodeNexus branding
        $loginRes = $this->get('/login');
        $loginRes->assertStatus(200)->assertDontSee('ADCodeNexus');
    }

    public function test_daily_pay_type_includes_holidays_and_week_offs_while_monthly_stays_intact(): void
    {
        $company = Company::create(['name' => 'Tulsi Fabrics Daily Test']);
        $dailyEmp = $this->makeUser([
            'first_name' => 'Asha',
            'last_name' => 'Patil',
            'name' => 'Asha Patil',
            'company_id' => $company->id,
            'pay_type' => 'daily',
            'salary' => 400,
            'wop_applicable' => true,
            'hop_applicable' => false,
            'week_off_day' => 'Sunday',
        ]);

        // Mock exact Nov 2026 summary from SS1/SS2: P=17, WO=4 (incl. 1 WO-P), WOP=1, H=5, Absent=4
        $mockAttendance = \Mockery::mock(\App\Services\AttendanceService::class);
        $mockAttendance->shouldReceive('monthSummary')->with($dailyEmp, 2026, 11)->andReturn([
            'present' => 17,
            'absent' => 4,
            'leave' => 0,
            'weekOff' => 4,
            'rawWeekOff' => 3,
            'holiday' => 5,
            'rawHoliday' => 5,
            'half' => 0,
            'doubleDuty' => 0,
            'wop' => 1,
            'hop' => 0,
            'holidayPresent' => 0,
            'payable' => 27,
            'rows' => [],
        ]);
        $this->app->instance(\App\Services\AttendanceService::class, $mockAttendance);

        $pay = app(\App\Services\PayrollService::class)->compute($dailyEmp, 2026, 11);
        $this->assertEquals(400.0, (float) $pay['daily']);
        $this->assertEquals(27, $pay['payable_days']);
        $this->assertEquals(10800.0, (float) $pay['basic']);
        $this->assertEquals(10800.0, (float) $pay['net']);

        // Monthly employee with 30-day rule computes dailyRate = salary/30 * payableDays (unchanged)
        $monthlyEmp = $this->makeUser([
            'first_name' => 'Monthly',
            'last_name' => 'Staff',
            'name' => 'Monthly Staff',
            'company_id' => $company->id,
            'pay_type' => 'monthly',
            'salary' => 15000,
            'wop_applicable' => true,
            'hop_applicable' => false,
            'week_off_day' => 'Sunday',
        ]);
        $mockAttendance->shouldReceive('monthSummary')->with($monthlyEmp, 2026, 11)->andReturn([
            'present' => 17,
            'absent' => 4,
            'leave' => 0,
            'weekOff' => 4,
            'rawWeekOff' => 3,
            'holiday' => 5,
            'rawHoliday' => 5,
            'half' => 0,
            'doubleDuty' => 0,
            'wop' => 1,
            'hop' => 0,
            'holidayPresent' => 0,
            'payable' => 27,
            'rows' => [],
        ]);

        $monthlyPay = app(\App\Services\PayrollService::class)->compute($monthlyEmp, 2026, 11);
        $this->assertEquals(500.0, (float) $monthlyPay['daily']);
        $this->assertEquals(27, $monthlyPay['payable_days']);
        $this->assertEquals(13500.0, (float) $monthlyPay['net']);
    }

    public function test_web_task_list_shows_current_month_deadlines_on_top_with_highlighted_divider(): void
    {
        $admin = $this->makeUser(['role' => 'super_admin']);
        $nowIst = now('Asia/Kolkata');

        Task::create([
            'title' => 'Future Month Task Item',
            'status' => 'pending',
            'priority' => 'medium',
            'assigned_to' => $admin->id,
            'created_by' => $admin->id,
            'due_date' => $nowIst->copy()->addMonths(2)->startOfMonth()->toDateString(),
        ]);

        Task::create([
            'title' => 'Past Month Overdue Task',
            'status' => 'pending',
            'priority' => 'low',
            'assigned_to' => $admin->id,
            'created_by' => $admin->id,
            'due_date' => $nowIst->copy()->subMonths(1)->startOfMonth()->toDateString(),
        ]);

        Task::create([
            'title' => 'Current Month Priority Task',
            'status' => 'pending',
            'priority' => 'high',
            'assigned_to' => $admin->id,
            'created_by' => $admin->id,
            'due_date' => $nowIst->copy()->endOfMonth()->toDateString(),
        ]);

        $res = $this->actingAs($admin)->get('/tasks?status=pending');
        $res->assertStatus(200);
        $html = $res->getContent();

        $curPos = strpos($html, 'Current Month Priority Task');
        $divPos = strpos($html, 'current-month-divider-row');
        $pastPos = strpos($html, 'Past Month Overdue Task');
        $futurePos = strpos($html, 'Future Month Task Item');

        $this->assertNotFalse($curPos);
        $this->assertNotFalse($divPos);
        $this->assertNotFalse($pastPos);
        $this->assertNotFalse($futurePos);

        // Current month deadline appears ABOVE divider bar; other/future tasks appear BELOW divider bar
        $this->assertLessThan($divPos, $curPos);
        $this->assertGreaterThan($divPos, $pastPos);
        $this->assertGreaterThan($divPos, $futurePos);
    }
}
