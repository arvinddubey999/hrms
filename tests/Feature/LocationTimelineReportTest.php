<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\LocationPing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use ZipArchive;

class LocationTimelineReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_tracking_timeline_export_downloads_valid_xlsx_with_headers_and_map_hyperlinks(): void
    {
        $company = Company::create(['name' => 'TULSI FABRICS INDIA PRIVATE LIMITED']);
        $admin = User::create([
            'first_name' => 'Admin',
            'last_name' => 'User',
            'name' => 'Admin User',
            'phone' => '9999900001',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'status' => 'active',
            'company_id' => $company->id,
        ]);

        $employee = User::create([
            'first_name' => 'Arvind',
            'last_name' => 'Dube',
            'name' => 'Arvind Dube',
            'phone' => '9999900002',
            'password' => Hash::make('secret123'),
            'role' => 'employee',
            'status' => 'active',
            'company_id' => $company->id,
        ]);

        LocationPing::create([
            'user_id' => $employee->id,
            'lat' => 21.187521,
            'lng' => 72.837061,
            'accuracy' => 17.36,
            'address' => '08, Mali ni Wadi 2, New Textile Market, Surat',
            'journey_status' => 'Start',
            'points' => 162,
            'battery' => 40,
            'time_range' => '9:56 AM - 10:02 AM (5m)',
            'pinged_at' => '2026-12-11 09:56:00',
        ]);

        $res = $this->actingAs($admin)
            ->get("/tracking/timeline/export?employee={$employee->id}&date=2026-12-11");

        $res->assertStatus(200);
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $res->headers->get('Content-Type')
        );
        $this->assertStringContainsString('.xlsx', (string) $res->headers->get('Content-Disposition'));

        $tmpFile = tempnam(sys_get_temp_dir(), 'xlsx_test_');
        file_put_contents($tmpFile, $res->getContent());

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmpFile) === true);

        $workbookXml = $zip->getFromName('xl/workbook.xml');
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $sheetRelsXml = $zip->getFromName('xl/worksheets/_rels/sheet1.xml.rels');
        $stylesXml = $zip->getFromName('xl/styles.xml');
        $zip->close();
        @unlink($tmpFile);

        $this->assertNotFalse(simplexml_load_string((string) $workbookXml));
        $this->assertNotFalse(simplexml_load_string((string) $sheetXml));
        $this->assertNotFalse(simplexml_load_string((string) $sheetRelsXml));
        $this->assertNotFalse(simplexml_load_string((string) $stylesXml));

        $this->assertStringContainsString('Location Report', (string) $workbookXml);
        $this->assertStringContainsString('TULSI FABRICS INDIA PRIVATE LIMITED', (string) $sheetXml);
        $this->assertStringContainsString('Location Timeline Report - ARVIND DUBE', (string) $sheetXml);
        $this->assertStringContainsString('Period: From 11 Dec 2026 To 11 Dec 2026', (string) $sheetXml);
        $this->assertStringContainsString('View Map', (string) $sheetXml);
        $this->assertStringContainsString('https://www.google.com/maps/place/21.187521,72.837061', (string) $sheetRelsXml);
    }

    public function test_reports_page_generates_location_timeline_and_standard_report_headers(): void
    {
        $company = Company::create(['name' => 'TULSI IMPEX']);
        $superAdmin = User::create([
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'name' => 'Super Admin',
            'phone' => '9999900010',
            'password' => Hash::make('secret123'),
            'role' => 'super_admin',
            'status' => 'active',
            'company_id' => $company->id,
        ]);

        $employee = User::create([
            'first_name' => 'Gaurishankar',
            'last_name' => 'Nai',
            'name' => 'Gaurishankar Nai',
            'phone' => '9999900011',
            'password' => Hash::make('secret123'),
            'role' => 'employee',
            'status' => 'active',
            'company_id' => $company->id,
        ]);

        LocationPing::create([
            'user_id' => $employee->id,
            'lat' => 21.1702,
            'lng' => 72.8311,
            'accuracy' => 10,
            'address' => 'Kohinoor Textile Market, Surat',
            'journey_status' => 'Transit',
            'points' => 3,
            'battery' => 55,
            'time_range' => '10:02 AM',
            'pinged_at' => '2026-12-11 10:02:00',
        ]);

        // 1. Excel (.xlsx) download from Reports hub
        $xlsxRes = $this->actingAs($superAdmin)->get('/reports/generate?' . http_build_query([
            'type' => 'location_timeline',
            'company_id' => $company->id,
            'range_type' => 'single',
            'date' => '2026-12-11',
            'employee_ids' => [$employee->id],
            'format' => 'excel',
        ]));
        $xlsxRes->assertStatus(200);
        $this->assertStringContainsString('.xlsx', (string) $xlsxRes->headers->get('Content-Disposition'));

        // 2. Printable/PDF view from Reports hub includes Company, Report Name, From..To Period & Map Link
        $pdfRes = $this->actingAs($superAdmin)->get('/reports/generate?' . http_build_query([
            'type' => 'location_timeline',
            'company_id' => $company->id,
            'range_type' => 'custom',
            'from' => '2026-12-10',
            'to' => '2026-12-11',
            'employee_ids' => [$employee->id],
            'format' => 'pdf',
        ]));
        $pdfRes->assertStatus(200)
            ->assertSee('TULSI IMPEX')
            ->assertSee('Location Timeline Report')
            ->assertSee('Period: From 10 Dec 2026 To 11 Dec 2026')
            ->assertSee('https://www.google.com/maps/place/21.1702,72.8311');

        // 3. Detailed Attendance Report includes Company, Report Name & From..To Period
        $detRes = $this->actingAs($superAdmin)->get('/reports/generate?' . http_build_query([
            'type' => 'detailed',
            'company_id' => $company->id,
            'range_type' => 'month',
            'month' => 12,
            'year' => 2026,
            'employee_ids' => [$employee->id],
            'format' => 'excel',
        ]));
        $detRes->assertStatus(200)
            ->assertSee('TULSI IMPEX')
            ->assertSee('Detailed Attendance Report')
            ->assertSee('Period: From 01 Dec 2026 To 31 Dec 2026');

        // 4. Payroll Summary Register includes Company, Report Name & From..To Period
        $payRes = $this->actingAs($superAdmin)->get('/reports/generate?' . http_build_query([
            'type' => 'payroll_summary_register',
            'company_id' => $company->id,
            'range_type' => 'month',
            'month' => 12,
            'year' => 2026,
            'employee_ids' => [$employee->id],
            'format' => 'excel',
        ]));
        $payRes->assertStatus(200)
            ->assertSee('TULSI IMPEX')
            ->assertSee('MONTHLY PAYROLL SUMMARY REGISTER')
            ->assertSee('Period: From 01 Dec 2026 To 31 Dec 2026');
    }
}
