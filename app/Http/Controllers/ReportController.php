<?php

namespace App\Http\Controllers;

use App\Models\AttendancePunch;
use App\Models\Category;
use App\Models\Company;
use App\Models\Department;
use App\Models\Expense;
use App\Models\LeaveRequest;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\Task;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\SimpleZipWriter;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function index(Request $request)
    {
        $u = $request->user();
        if (!$u || (!$u->hasPermission('dashboard.reports') && !$u->hasPermission('dashboard.view'))) {
            return back()->with('error', 'You do not have permission to view reports.');
        }

        $companiesQuery = Company::orderBy('name');
        $employeesQuery = User::where('status', 'active')->with(['category', 'company'])->orderBy('first_name');

        if ($u && !$u->isSuperAdmin()) {
            $compIds = $u->accessibleCompanyIds();
            if (!empty($compIds)) {
                $companiesQuery->whereIn('id', $compIds);
                $employeesQuery->whereIn('company_id', $compIds);
            } else {
                $companiesQuery->where('id', 0);
                $employeesQuery->where('company_id', 0);
            }
        }

        return view('reports.index', [
            'companies' => $companiesQuery->get(),
            'departments' => Department::orderBy('name')->get(),
            'categories' => Category::orderBy('name')->get(),
            'employees' => $employeesQuery->get(),
            'setting' => Setting::current(),
        ]);
    }

    public function generate(Request $request, AttendanceService $attendance)
    {
        $u = $request->user();
        if (!$u || (!$u->hasPermission('dashboard.reports') && !$u->hasPermission('dashboard.download'))) {
            return back()->with('error', 'You do not have permission to generate or download reports.');
        }
        $type = $request->get('type', 'daywise');
        $rangeType = $request->get('range_type', 'month');
        $format = $request->get('format', 'excel');
        $companyName = Setting::current()->company_name ?: 'TULSI FABRICS INDIA PRIVATE LIMITED';

        // Parse Date Filter
        if ($rangeType === 'single') {
            $dateStr = $request->get('date', now()->toDateString());
            $from = Carbon::parse($dateStr)->startOfDay();
            $to = Carbon::parse($dateStr)->endOfDay();
        } elseif ($rangeType === 'month') {
            $month = (int)$request->get('month', now()->month);
            $year = (int)$request->get('year', now()->year);
            $from = Carbon::create($year, $month, 1)->startOfDay();
            $to = $from->copy()->endOfMonth()->endOfDay();
        } else {
            $from = Carbon::parse($request->get('from', now()->startOfMonth()))->startOfDay();
            $to = Carbon::parse($request->get('to', now()))->endOfDay();
        }

        // Employee & Category Filtering
        $query = User::query()->where('status', 'active')->with(['company', 'category', 'shift']);

        if ($u && !$u->isSuperAdmin()) {
            $compIds = $u->accessibleCompanyIds();
            if (!empty($compIds)) {
                $query->whereIn('company_id', $compIds);
            } else {
                $query->where('company_id', 0);
            }
        }
        
        $empIds = $request->get('employee_ids');
        $hasSpecificEmps = false;
        if (!empty($empIds) && !in_array('all', (array)$empIds)) {
            $filteredEmps = array_values(array_filter((array)$empIds, fn($val) => $val !== '' && $val !== null));
            if (!empty($filteredEmps)) {
                $query->whereIn('id', $filteredEmps);
                $hasSpecificEmps = true;
            }
        }

        $catIds = $request->get('category_ids');
        // Only restrict by category if specific employees were NOT individually supplied and categories are not 'all'
        if (!$hasSpecificEmps && !empty($catIds) && !in_array('all', (array)$catIds)) {
            $filteredCats = array_values(array_filter((array)$catIds, fn($val) => $val !== '' && $val !== null));
            if (!empty($filteredCats)) {
                $query->whereIn('category_id', $filteredCats);
            }
        }

        if ($request->filled('company_id')) {
            $query->where('company_id', $request->get('company_id'));
        }
        if ($request->filled('department_id')) {
            $deptId = $request->get('department_id');
            $deptObj = Department::find($deptId);
            $query->where(function($q) use ($deptId, $deptObj) {
                $q->where('department_id', $deptId);
                if ($deptObj) {
                    $q->orWhere('department', $deptObj->name);
                }
            });
        }

        $employees = $query->orderBy('first_name')->get();

        $selectedCompanyObj = null;
        if ($request->filled('company_id')) {
            $selectedCompanyObj = Company::find($request->get('company_id'));
            if ($selectedCompanyObj) {
                $companyName = $selectedCompanyObj->name;
            }
        } elseif ($employees->count() === 1 && $employees->first()?->company) {
            $selectedCompanyObj = $employees->first()->company;
            $companyName = $selectedCompanyObj->name;
        }

        // 0. Location Timeline Report (.xlsx with clickable Google Map pin links)
        if ($type === 'location_timeline') {
            if ($employees->isEmpty()) {
                return back()->with('error', 'Please select at least one employee to generate Location Timeline Report.');
            }
            if ($format === 'pdf') {
                $sections = $employees->map(fn ($emp) => [
                    'employee' => $emp,
                    'pings' => TrackingController::fetchResolvedPings($emp, $from, $to),
                ]);

                return view('reports.location_timeline_pdf', [
                    'companyName' => $companyName,
                    'from' => $from,
                    'to' => $to,
                    'sections' => $sections,
                ]);
            }

            return TrackingController::downloadLocationTimelineXlsx(
                $employees,
                $from,
                $to,
                $selectedCompanyObj ? $selectedCompanyObj->name : null
            );
        }

        // 1. Monthly Summary Sheet Zip Download
        if ($type === 'monthly_zip') {
            $files = [];
            foreach ($employees as $emp) {
                $safeName = preg_replace('/[^A-Za-z0-9_]/', '_', $emp->displayName());
                $fileName = "{$safeName}_Attendance_" . $from->format('F_Y') . ($format === 'pdf' ? '.html' : '.xls');
                
                $empSummary = $attendance->monthSummary($emp, $from->year, $from->month);
                
                if ($format === 'pdf') {
                    $html = view('reports.pdf_single_employee', [
                        'companyName' => $companyName,
                        'emp' => $emp,
                        'from' => $from,
                        'to' => $to,
                        'summary' => $empSummary,
                    ])->render();
                    $files[$fileName] = $html;
                } else {
                    $excelHtml = view('reports.excel_single_employee', [
                        'companyName' => $companyName,
                        'emp' => $emp,
                        'from' => $from,
                        'to' => $to,
                        'summary' => $empSummary,
                    ])->render();
                    $files[$fileName] = $excelHtml;
                }
            }

            $zipBinary = SimpleZipWriter::createZip($files);
            $zipName = "monthly-attendance-sheets-" . $from->format('F-Y') . ".zip";

            return response($zipBinary, 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => "attachment; filename=\"{$zipName}\"",
            ]);
        }

        // Detailed Attendance Matrix Report
        if ($type === 'detailed') {
            return view('reports.detailed_attendance_report', [
                'companyName' => $companyName,
                'from' => $from,
                'to' => $to,
                'employees' => $employees,
                'attendance' => $attendance,
            ]);
        }

        // 1.5 Monthly Payroll Summary Register (Matches client screenshot format)
        if ($type === 'payroll_summary_register') {
            $month = $from->month;
            $year = $from->year;
            $payrollService = app(\App\Services\PayrollService::class);

            // Group employees by department
            $groupedEmployees = $employees->groupBy(function ($emp) {
                return $emp->department ?: ($emp->department_id ? \App\Models\Department::find($emp->department_id)?->name : 'Unassigned');
            });

            $departmentsData = [];
            $grandGross = 0;
            $grandIncentive = 0;
            $grandNet = 0;

            foreach ($groupedEmployees as $deptName => $deptEmployees) {
                $rows = [];
                $deptGross = 0;
                $deptIncentive = 0;
                $deptNet = 0;

                foreach ($deptEmployees as $emp) {
                    $pay = $payrollService->compute($emp, $year, $month);
                    $sum = $pay['summary'];

                    $cntP = $sum['present'] ?? 0;
                    $cntA = $sum['absent'] ?? 0;
                    $cntWO = $sum['weekOff'] ?? 0;
                    $cntWOP = $sum['wop'] ?? 0;
                    $cntH = $sum['holiday'] ?? 0;
                    $cntHOP = $sum['hop'] ?? ($sum['holidayPresent'] ?? 0);
                    // Total Present Days is the employee's payable days computed strictly as per WOP / HOP rules
                    $totPrDays = $pay['payable_days'];

                    $salaryRate = (float) $emp->salary;
                    $gross = round($pay['gross'], 1);
                    $incentive = round($pay['incentive_total'], 1);
                    $net = round($pay['net'], 1);

                    $deptGross += $gross;
                    $deptIncentive += $incentive;
                    $deptNet += $net;

                    $rows[] = [
                        'user' => $emp,
                        'name' => $emp->displayName(),
                        'p' => $cntP,
                        'a' => $cntA,
                        'wo' => $cntWO,
                        'wop' => $cntWOP,
                        'h' => $cntH,
                        'hop' => $cntHOP,
                        'total_pr_days' => $totPrDays,
                        'salary_rate' => $salaryRate,
                        'gross' => $gross,
                        'incentive' => $incentive,
                        'net' => $net,
                    ];
                }

                $grandGross += $deptGross;
                $grandIncentive += $deptIncentive;
                $grandNet += $deptNet;

                $departmentsData[] = [
                    'department' => $deptName,
                    'rows' => $rows,
                    'dept_gross' => $deptGross,
                    'dept_incentive' => $deptIncentive,
                    'dept_net' => $deptNet,
                ];
            }

            $setting = Setting::current();
            $companyAddress = $setting->office_address ?? ($setting->company_address ?? 'Surat, Gujarat');
            if ($request->filled('company_id')) {
                $selCompany = Company::find($request->get('company_id'));
                if ($selCompany) {
                    $companyName = $selCompany->name;
                    if (!empty($selCompany->address)) {
                        $companyAddress = $selCompany->address;
                    }
                }
            }

            $viewData = [
                'companyName' => $companyName,
                'companyAddress' => $companyAddress,
                'from' => $from,
                'to' => $to,
                'month' => $month,
                'year' => $year,
                'departmentsData' => $departmentsData,
                'grandGross' => $grandGross,
                'grandIncentive' => $grandIncentive,
                'grandNet' => $grandNet,
                'isExcel' => ($format === 'excel'),
            ];

            if ($format === 'pdf' || $format === 'html') {
                return view('reports.excel_payroll_summary_register', $viewData);
            }

            $filename = "Monthly_Payroll_Summary_Register_" . $from->format('F_Y') . ".xls";
            return response(view('reports.excel_payroll_summary_register', $viewData)->render(), 200, [
                'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ]);
        }

        // 2. PDF Format Generation
        if ($format === 'pdf') {
            $tasks = Task::with(['assignee', 'department'])->whereBetween('created_at', [$from, $to])->get();
            $expenses = Expense::with('user')->whereBetween('expense_date', [$from, $to])->get();
            $departments = Department::all();
            $companies = Company::all();

            return view('reports.pdf', compact(
                'companyName', 'type', 'from', 'to', 'employees', 'attendance', 'tasks', 'expenses', 'departments', 'companies'
            ));
        }

        // 3. Task Report
        if ($type === 'tasks') {
            $statusFilter = $request->get('status');
            $taskQuery = Task::with(['assignee', 'department'])->whereBetween('created_at', [$from, $to]);
            if ($statusFilter && $statusFilter !== 'all') {
                $taskQuery->where('status', $statusFilter);
            }
            $tasks = $taskQuery->latest()->get();

            $filename = "Task_Report_" . $from->format('F_Y') . ".xls";
            return response(view('reports.excel_tasks', compact('companyName', 'tasks', 'from', 'to'))->render(), 200, [
                'Content-Type' => 'application/vnd.ms-excel',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ]);
        }

        // 4. HR & Master Data (Employee Master, Department List, Company List)
        if (str_starts_with($type, 'master_')) {
            $filename = "{$companyName}_Master_Report.xls";
            $departments = Department::all();
            $companies = Company::all();
            $shifts = Shift::all();

            return response(view('reports.excel_master', compact('companyName', 'employees', 'departments', 'companies', 'shifts', 'type', 'from', 'to'))->render(), 200, [
                'Content-Type' => 'application/vnd.ms-excel',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ]);
        }

        if ($type === 'detailed') {
            return view('reports.detailed_attendance_report', [
                'companyName' => $companyName,
                'from' => $from,
                'to' => $to,
                'employees' => $employees,
                'attendance' => $attendance,
            ]);
        }

        // 5. Default Attendance & Hours Excel Generation
        $filename = "{$companyName}_{$type}_Report_" . $from->format('Y-m') . ".xls";

        return response(view('reports.excel_attendance', [
            'companyName' => $companyName,
            'type' => $type,
            'from' => $from,
            'to' => $to,
            'employees' => $employees,
            'attendance' => $attendance,
        ])->render(), 200, [
            'Content-Type' => 'application/vnd.ms-excel',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public function tracker(Request $request, AttendanceService $attendance)
    {
        $from = Carbon::parse($request->get('from', now()->startOfMonth()));
        $employees = User::query()->where('status', 'active')->with('category')->orderBy('department')->orderBy('first_name')->get();

        return view('reports.tracker', compact('employees', 'from', 'attendance'));
    }
}
