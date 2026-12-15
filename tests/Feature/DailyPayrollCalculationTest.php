<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

class DailyPayrollCalculationTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_pay_type_includes_holidays_week_offs_and_extra_wop(): void
    {
        $company = Company::create([
            'name' => 'Tulsi Fabrics India Private Limited',
            'salary_calculation_days' => '30',
        ]);

        $admin = User::create([
            'first_name' => 'Admin',
            'last_name' => 'User',
            'name' => 'Admin User',
            'phone' => '9999900010',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'status' => 'active',
            'company_id' => $company->id,
        ]);

        $staff = User::create([
            'first_name' => 'ASHA',
            'last_name' => 'PATIL',
            'name' => 'ASHA PATIL',
            'phone' => '8347045640',
            'password' => Hash::make('secret123'),
            'role' => 'employee',
            'status' => 'active',
            'company_id' => $company->id,
            'pay_type' => 'daily',
            'salary' => 400.00,
            'wop_applicable' => true,
            'hop_applicable' => true,
        ]);

        $mockSummary = [
            'present' => 17,
            'absent' => 4,
            'leave' => 0,
            'weekOff' => 4,
            'rawWeekOff' => 3,
            'late' => 0,
            'holiday' => 5,
            'rawHoliday' => 5,
            'half' => 0,
            'doubleDuty' => 0,
            'wop' => 1,
            'hop' => 0,
            'holidayPresent' => 0,
            'days' => 30,
            'rows' => [],
            'payable' => 27,
            'totalOtMinutes' => 0,
            'totalShortMinutes' => 0,
            'totalOtHoursFormatted' => '00:00',
            'totalShortHoursFormatted' => '00:00',
        ];

        $attendanceMock = Mockery::mock(AttendanceService::class);
        $attendanceMock->shouldReceive('monthSummary')
            ->with(Mockery::on(fn ($u) => $u->id === $staff->id), 2026, 11)
            ->andReturn($mockSummary);
        $this->app->instance(AttendanceService::class, $attendanceMock);

        $pay = app(PayrollService::class)->compute($staff, 2026, 11);

        $this->assertEquals(400.0, $pay['daily']);
        $this->assertEquals(27, $pay['payable_days']);
        $this->assertEquals(10800.00, $pay['basic']);
        $this->assertEquals(10800.00, $pay['net']);

        $response = $this->actingAs($admin)->get(route('employees.show', [
            'employee' => $staff->id,
            'tab' => 'salary',
            'month' => 11,
            'year' => 2026,
        ]));

        $response->assertOk();
        $response->assertSee('Total Payable Days:');
        $response->assertSee('27');
        $response->assertSee('Net Payable: ₹10,800.00');
    }

    public function test_daily_and_monthly_pay_types_respect_wop_hop_and_26_day_rule_without_double_counting(): void
    {
        $company = Company::create([
            'name' => 'Tulsi Group',
            'salary_calculation_days' => '26',
        ]);

        $dailyStaff = User::create([
            'first_name' => 'Daily',
            'last_name' => 'Worker',
            'name' => 'Daily Worker',
            'phone' => '9999900011',
            'password' => Hash::make('secret123'),
            'role' => 'employee',
            'status' => 'active',
            'company_id' => $company->id,
            'pay_type' => 'daily',
            'salary' => 500.00,
            'wop_applicable' => false,
            'hop_applicable' => true,
        ]);

        $monthlyStaff = User::create([
            'first_name' => 'Monthly',
            'last_name' => 'Worker',
            'name' => 'Monthly Worker',
            'phone' => '9999900012',
            'password' => Hash::make('secret123'),
            'role' => 'employee',
            'status' => 'active',
            'company_id' => $company->id,
            'pay_type' => 'monthly',
            'salary' => 26000.00,
            'wop_applicable' => true,
            'hop_applicable' => false,
        ]);

        $mockSummary = [
            'present' => 18,
            'absent' => 2,
            'leave' => 0,
            'weekOff' => 4,
            'rawWeekOff' => 3,
            'late' => 0,
            'holiday' => 2,
            'rawHoliday' => 1,
            'half' => 0,
            'doubleDuty' => 0,
            'wop' => 1,
            'hop' => 1,
            'holidayPresent' => 1,
            'days' => 30,
            'rows' => [],
        ];

        $attendanceMock = Mockery::mock(AttendanceService::class);
        $attendanceMock->shouldReceive('monthSummary')->andReturn($mockSummary);
        $this->app->instance(AttendanceService::class, $attendanceMock);

        $payrollService = app(PayrollService::class);

        // Daily staff: 18 Present + 4 WeekOff + 2 Holiday + 0 extraWop + 1 extraHop = 25 days * 500 = 12,500
        $dailyPay = $payrollService->compute($dailyStaff, 2026, 11);
        $this->assertEquals(25, $dailyPay['payable_days']);
        $this->assertEquals(12500.00, $dailyPay['net']);

        // Monthly (26-day rule): unchanged (18 Present + 1 extraWop + 0 extraHop = 19 days * 1,000 = 19,000)
        $monthlyPay = $payrollService->compute($monthlyStaff, 2026, 11);
        $this->assertEquals(19, $monthlyPay['payable_days']);
        $this->assertEquals(19000.00, $monthlyPay['net']);
    }
}
