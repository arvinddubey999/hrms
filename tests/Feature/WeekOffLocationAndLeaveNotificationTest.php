<?php

namespace Tests\Feature;

use App\Models\AttendancePunch;
use App\Models\Company;
use App\Models\CompanyGeofence;
use App\Models\LeaveRequest;
use App\Models\LocationPing;
use App\Models\Setting;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\FirebaseNotificationService;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WeekOffLocationAndLeaveNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_zero_present_employee_gets_zero_week_offs_and_zero_salary(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 18, 12, 0, 0, 'Asia/Kolkata'));

        $company = Company::create([
            'name' => 'Tulsi Fabrics India Private Limited',
            'salary_calculation_days' => '30',
        ]);

        $admin = User::create([
            'first_name' => 'Admin',
            'last_name' => 'User',
            'name' => 'Admin User',
            'phone' => '9999900020',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'status' => 'active',
            'company_id' => $company->id,
            'api_token' => 'test-token-admin-1',
        ]);

        $absentEmp = User::create([
            'first_name' => 'AMIR',
            'last_name' => 'RAMTAIL',
            'name' => 'AMIR RAMTAIL',
            'phone' => '7698376559',
            'password' => Hash::make('secret123'),
            'role' => 'employee',
            'status' => 'active',
            'company_id' => $company->id,
            'pay_type' => 'monthly',
            'salary' => 31360.00,
            'week_off_day' => 'Sunday',
        ]);

        $summary = app(AttendanceService::class)->monthSummary($absentEmp, 2026, 12);
        $this->assertEquals(0, $summary['present']);
        $this->assertEquals(0, $summary['weekOff']);
        $this->assertEquals(0, $summary['payable']);

        $pay = app(PayrollService::class)->compute($absentEmp, 2026, 12);
        $this->assertEquals(0, $pay['payable_days']);
        $this->assertEquals(0.00, $pay['net']);

        $webRes = $this->actingAs($admin)->get(route('employees.show', [
            'employee' => $absentEmp->id,
            'tab' => 'salary',
            'month' => 12,
            'year' => 2026,
        ]));
        $webRes->assertOk();
        $webRes->assertSee('Week Offs: <b>0</b>', false);
        $webRes->assertSee('Net Payable: ₹0.00');

        $apiRes = $this->withHeaders(['Authorization' => 'Bearer ' . $admin->api_token])
            ->getJson("/api/attendance/history?user_id={$absentEmp->id}&month=12&year=2026");
        $apiRes->assertOk();
        $apiRes->assertJsonPath('week_off', 0);
        $apiRes->assertJsonPath('payable_days', 0);
    }

    public function test_present_employee_does_not_receive_future_week_offs_mid_month(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 16, 14, 0, 0, 'Asia/Kolkata'));

        $company = Company::create([
            'name' => 'Tulsi Fabrics India Private Limited',
            'salary_calculation_days' => '30',
        ]);

        $staff = User::create([
            'first_name' => 'GAURISHANKAR',
            'last_name' => 'NAI',
            'name' => 'GAURISHANKAR NAI',
            'phone' => '7359621000',
            'password' => Hash::make('secret123'),
            'role' => 'employee',
            'status' => 'active',
            'company_id' => $company->id,
            'pay_type' => 'monthly',
            'salary' => 31000.00,
            'week_off_day' => 'Sunday',
            'api_token' => 'test-token-staff-2',
        ]);

        // Present on Dec 5 (Sat), Dec 12 (Sat), Dec 16 (Wed) => qualifies Dec 6 & Dec 13 Sundays only (NOT Dec 20 & Dec 27)
        foreach (['2026-12-05', '2026-12-12', '2026-12-16'] as $d) {
            AttendancePunch::create([
                'user_id' => $staff->id,
                'work_date' => $d,
                'type' => 'in',
                'source' => 'mobile',
                'punched_at' => Carbon::parse("{$d} 09:30:00", 'Asia/Kolkata'),
            ]);
        }

        $summary = app(AttendanceService::class)->monthSummary($staff, 2026, 12);
        $this->assertEquals(3, $summary['present']);
        $this->assertEquals(2, $summary['weekOff']);
        $this->assertEquals(5, $summary['payable']);

        $rowsByDate = collect($summary['rows'])->keyBy('date');
        $this->assertEquals('week_off', $rowsByDate['2026-12-06']['status']);
        $this->assertEquals('week_off', $rowsByDate['2026-12-13']['status']);
        $this->assertEquals('not_marked', $rowsByDate['2026-12-20']['status']);
        $this->assertEquals('not_marked', $rowsByDate['2026-12-27']['status']);

        $pay = app(PayrollService::class)->compute($staff, 2026, 12);
        $this->assertEquals(5, $pay['payable_days']);

        $apiRes = $this->withHeaders(['Authorization' => 'Bearer ' . $staff->api_token])
            ->getJson("/api/attendance/history?user_id={$staff->id}&month=12&year=2026");
        $apiRes->assertOk();
        $apiRes->assertJsonPath('week_off', 2);
    }

    public function test_anywhere_employee_and_timeline_skip_dmart_geofence_override(): void
    {
        $company = Company::create(['name' => 'Tulsi Fabrics India Private Limited']);

        CompanyGeofence::create([
            'name' => 'DMart',
            'address' => 'DMart - Bamroli Road, Udhna, Surat',
            'latitude' => 21.148771,
            'longitude' => 72.815135,
            'radius' => 200,
            'status' => 'active',
            'assigned_companies' => [$company->id],
        ]);

        // Pre-populate rev_geo_v3 cache for the exact coordinate so no external network call happens
        $lat = 21.148200;
        $lng = 72.815500;
        Cache::put('rev_geo_v3_' . round($lat, 5) . '_' . round($lng, 5), 'Shrungal Palace, Bamroli Road, Udhna, Surat', 3600);

        $anywhereEmp = User::create([
            'first_name' => 'RAJIV',
            'last_name' => 'RAKHECHA',
            'name' => 'RAJIV RAKHECHA',
            'phone' => '7820051000',
            'password' => Hash::make('secret123'),
            'role' => 'employee',
            'status' => 'active',
            'company_id' => $company->id,
            'punch_from' => 'anywhere',
        ]);

        $geofenceEmp = User::create([
            'first_name' => 'GURU',
            'last_name' => 'BHAI',
            'name' => 'GURU BHAI',
            'phone' => '9377741054',
            'password' => Hash::make('secret123'),
            'role' => 'employee',
            'status' => 'active',
            'company_id' => $company->id,
            'punch_from' => 'geofence',
            'api_token' => 'test-token-geo-1',
        ]);

        $attendanceService = app(AttendanceService::class);

        // Anywhere user within 200m of DMart must resolve exact physical address, NOT 'DMart'
        $anywhereLoc = $attendanceService->fallbackLocation($lat, $lng, null, $anywhereEmp);
        $this->assertEquals('Shrungal Palace, Bamroli Road, Udhna, Surat', $anywhereLoc);

        // Geofence user assigned to DMart resolves 'DMart'
        $geofenceLoc = $attendanceService->fallbackLocation($lat, $lng, null, $geofenceEmp);
        $this->assertEquals('DMart', $geofenceLoc);

        // Timeline store API skips DMart override even when coordinate is inside 200m DMart fence
        $pingRes = $this->withHeaders(['Authorization' => 'Bearer ' . $geofenceEmp->api_token])
            ->postJson('/api/tracking/store', [
            'lat' => $lat,
            'lng' => $lng,
            'accuracy' => 5,
            'battery' => 65,
        ]);
        $pingRes->assertOk();
        $pingRes->assertJsonPath('success', true);

        $savedPing = LocationPing::where('user_id', $geofenceEmp->id)->latest('id')->first();
        $this->assertNotNull($savedPing);
        $this->assertEquals('Shrungal Palace, Bamroli Road, Udhna, Surat', $savedPing->address);
    }

    public function test_login_page_displays_tulsi_group_and_logo(): void
    {
        Setting::current()->update(['company_name' => 'Tulsi Group']);

        $res = $this->get('/login');
        $res->assertOk();
        $res->assertSee('Tulsi Group');
        $res->assertSee('tulsi_logo.png');
    }

    public function test_mobile_leave_request_targets_scoped_admin_tokens_and_triggers_fcm(): void
    {
        $companyA = Company::create(['name' => 'Tulsi Fabrics']);
        $companyB = Company::create(['name' => 'Other Company']);

        $superAdmin = User::create([
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'name' => 'Super Admin',
            'phone' => '9999900033',
            'password' => Hash::make('secret123'),
            'role' => 'super_admin',
            'status' => 'active',
            'company_id' => $companyB->id,
            'fcm_token' => 'token-super-admin',
        ]);

        // Seed past hardcoded SuperAdmin IDs (1 and 2) so $adminA/$adminB behave as regular scoped admins
        $adminA = User::create([
            'first_name' => 'Company',
            'last_name' => 'AdminA',
            'name' => 'Company AdminA',
            'phone' => '9999900031',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'status' => 'active',
            'company_id' => $companyA->id,
            'fcm_token' => 'token-admin-a',
        ]);

        User::create([
            'first_name' => 'Company',
            'last_name' => 'AdminB',
            'name' => 'Company AdminB',
            'phone' => '9999900032',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'status' => 'active',
            'company_id' => $companyB->id,
            'fcm_token' => 'token-admin-b',
        ]);

        $staff = User::create([
            'first_name' => 'Leave',
            'last_name' => 'Applicant',
            'name' => 'Leave Applicant',
            'phone' => '9999900034',
            'password' => Hash::make('secret123'),
            'role' => 'employee',
            'status' => 'active',
            'company_id' => $companyA->id,
            'fcm_token' => 'token-staff',
            'api_token' => 'test-token-leave-staff',
        ]);

        $tokens = FirebaseNotificationService::adminTokensForEmployee($staff);
        $this->assertContains('token-admin-a', $tokens);
        $this->assertContains('token-super-admin', $tokens);
        $this->assertNotContains('token-admin-b', $tokens);
        $this->assertNotContains('token-staff', $tokens);

        Cache::put('firebase_oauth_access_token', 'fake-oauth-token', 300);
        Http::fake([
            'https://fcm.googleapis.com/*' => Http::response(['name' => 'projects/hrms-2563e/messages/1'], 200),
        ]);

        $res = $this->withHeaders(['Authorization' => 'Bearer ' . $staff->api_token])
            ->postJson('/api/requests/leave', [
            'leave_type' => 'Casual Leave',
            'from_date' => '2026-12-19',
            'to_date' => '2026-12-20',
            'reason' => 'Family function out of town',
        ]);

        $res->assertCreated();
        $this->assertDatabaseHas('leave_requests', [
            'user_id' => $staff->id,
            'leave_type' => 'Casual Leave',
            'status' => 'pending',
        ]);

        Http::assertSentCount(2);
        Http::assertSent(fn ($req) => ($req->data()['message']['data']['type'] ?? null) === 'leave_request'
            && str_contains($req->data()['message']['notification']['title'] ?? '', 'Leave Applicant'));
    }
}
