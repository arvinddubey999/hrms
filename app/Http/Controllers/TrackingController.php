<?php

namespace App\Http\Controllers;

use App\Models\CompanyGeofence;
use App\Models\LocationPing;
use App\Models\Setting;
use App\Models\User;
use App\Services\GeoService;
use App\Services\SimpleXlsxWriter;
use Carbon\Carbon;
use Illuminate\Http\Request;

class TrackingController extends Controller
{
    public function timeline(Request $request)
    {
        $authUser = auth()->user();
        if ($authUser && !$authUser->hasPermission('tracking.view') && !$authUser->hasPermission('geofence.tracking') && !$authUser->isAdmin()) {
            return back()->with('error', 'You do not have permission to access Live Tracking.');
        }

        $date = $request->get('date', now()->toDateString());
        $userId = $request->get('employee');

        $empQuery = User::query()->where('status', 'active');
        if ($authUser && !$authUser->isAdmin()) {
            $accessible = $authUser->accessibleCompanyIds();
            if (!empty($accessible)) {
                $empQuery->whereIn('company_id', $accessible);
            }
        }
        $employees = $empQuery->orderBy('first_name')->get();
        $employee = $userId ? User::find($userId) : $employees->first();

        $pings = collect();
        if ($employee) {
            $pings = LocationPing::query()
                ->where('user_id', $employee->id)
                ->whereDate('pinged_at', $date)
                ->orderBy('pinged_at', 'asc')
                ->get();

            self::resolvePingAddresses($pings, 40);
        }

        $totalLocations = $pings->count();
        $totalPoints = $pings->sum(function ($p) {
            return $p->points ?: 1;
        });

        return view('tracking.timeline', compact('employees', 'employee', 'date', 'pings', 'totalLocations', 'totalPoints'));
    }

    /**
     * Download Timeline Report as genuine Excel (.xlsx) with clickable Google Maps Place links.
     */
    public function exportTimeline(Request $request)
    {
        $authUser = auth()->user();
        if (!$authUser) {
            $token = $request->query('token') ?: $request->bearerToken();
            if ($token) {
                $u = User::where('api_token', $token)->where('status', 'active')->first();
                if ($u) {
                    $authUser = $u;
                    auth()->login($u);
                }
            }
        }

        $userId = $request->get('employee');
        $employee = $userId ? User::with('company')->find($userId) : null;
        if (!$employee) {
            return back()->with('error', 'Please select an employee to export timeline.');
        }

        // Allow Super Admin, Admin, Manager, users with tracking permissions, or the employee themselves
        if ($authUser) {
            $hasAccess = $authUser->isSuperAdmin()
                || $authUser->isAdmin()
                || $authUser->isManager()
                || $authUser->hasPermission('tracking.view')
                || $authUser->hasPermission('geofence.tracking')
                || $authUser->hasPermission('dashboard.reports')
                || $authUser->hasPermission('dashboard.download')
                || ((int)$authUser->id === (int)$employee->id);

            if (!$hasAccess) {
                abort(403, 'Unauthorized access to live tracking report.');
            }
        }

        if ($request->filled('from') && $request->filled('to')) {
            $from = Carbon::parse($request->get('from'))->startOfDay();
            $to = Carbon::parse($request->get('to'))->endOfDay();
        } else {
            $date = $request->get('date', now()->toDateString());
            $from = Carbon::parse($date)->startOfDay();
            $to = Carbon::parse($date)->endOfDay();
        }

        return self::downloadLocationTimelineXlsx(collect([$employee]), $from, $to);
    }

    /**
     * Fetch ordered location pings for a staff member within a From-To range and resolve missing addresses.
     */
    public static function fetchResolvedPings(User $employee, Carbon $from, Carbon $to)
    {
        $pings = LocationPing::query()
            ->where('user_id', $employee->id)
            ->whereBetween('pinged_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->orderBy('pinged_at', 'asc')
            ->get();

        self::resolvePingAddresses($pings, 25);

        return $pings;
    }

    /**
     * Resolve missing or generic geofence-name addresses on live tracking pings using exact reverse geocoding.
     */
    private static function resolvePingAddresses($pings, int $budget = 25): void
    {
        $genericLabels = CompanyGeofence::pluck('name')
            ->map(fn ($name) => strtolower(trim((string) $name)))
            ->filter()
            ->values()
            ->all();
        $genericLabels[] = 'unknown location';
        $officeAddr = strtolower(trim((string) (Setting::current()->office_address ?? '')));
        if ($officeAddr !== '') {
            $genericLabels[] = $officeAddr;
        }
        $genericLabels[] = 'tulsi group office';

        $resolvedCoords = [];
        foreach ($pings as $p) {
            $addrNorm = strtolower(trim((string) ($p->address ?? '')));
            $needsResolve = ($addrNorm === '' || in_array($addrNorm, $genericLabels, true));
            if (!$needsResolve || empty($p->lat) || empty($p->lng)) {
                continue;
            }
            $coordKey = round((float) $p->lat, 5) . '_' . round((float) $p->lng, 5);
            if (!array_key_exists($coordKey, $resolvedCoords)) {
                if ($budget <= 0) {
                    continue;
                }
                $budget--;
                try {
                    $resolvedCoords[$coordKey] = GeoService::reverseGeocode((float) $p->lat, (float) $p->lng, true);
                } catch (\Throwable $e) {
                    $resolvedCoords[$coordKey] = null;
                }
            }
            $resolved = $resolvedCoords[$coordKey] ?? null;
            if ($resolved && strtolower(trim($resolved)) !== $addrNorm) {
                $p->address = $resolved;
                $p->save();
            }
        }
    }

    /**
     * Build downloadable .xlsx response for one or more employees using SimpleXlsxWriter.
     */
    public static function downloadLocationTimelineXlsx($employees, Carbon $from, Carbon $to, ?string $overrideCompanyName = null)
    {
        $employees = collect($employees);
        $defaultCompany = Setting::current()->company_name ?: 'TULSI FABRICS INDIA PRIVATE LIMITED';
        $isMultiDay = $from->toDateString() !== $to->toDateString();
        $periodLine = 'Period: From ' . $from->format('d M Y') . ' To ' . $to->format('d M Y');
        $sheets = [];

        foreach ($employees as $emp) {
            $empCompany = strtoupper($overrideCompanyName ?: ($emp->company?->name ?: $defaultCompany));
            $empName = $emp->displayName();
            $pings = self::fetchResolvedPings($emp, $from, $to);

            $rows = [];
            foreach ($pings as $ping) {
                $accuracyVal = $ping->accuracy;
                if ($accuracyVal !== null && is_numeric($accuracyVal)) {
                    $accuracyVal = round((float) $accuracyVal, 2);
                } else {
                    $accuracyVal = 5;
                }

                $batteryVal = ($ping->battery !== null) ? $ping->battery . '%' : '--';
                $statusVal = $ping->journey_status ?: 'Transit';
                $timeText = ($isMultiDay && $ping->pinged_at)
                    ? $ping->pinged_at->format('d M Y') . ' ' . $ping->formatted_time
                    : $ping->formatted_time;
                $mapUrl = "https://www.google.com/maps/place/{$ping->lat},{$ping->lng}";

                $rows[] = [
                    ['value' => $ping->address ?: 'Unknown Location', 'align' => 'left'],
                    ['value' => $timeText, 'align' => 'center'],
                    ['value' => $statusVal, 'align' => 'center'],
                    ['value' => (int) ($ping->points ?: 1), 'type' => 'number', 'align' => 'center'],
                    ['value' => $accuracyVal, 'type' => 'number', 'align' => 'center'],
                    ['value' => $batteryVal, 'align' => 'center'],
                    ['value' => 'View Map', 'url' => $mapUrl, 'align' => 'center'],
                ];
            }

            $sheets[] = [
                'name' => $employees->count() === 1 ? 'Location Report' : $empName,
                'company' => $empCompany,
                'title' => "Location Timeline Report - " . strtoupper($empName),
                'period' => $periodLine,
                'headers' => ['Address', 'Time', 'Journey Status', 'Points', 'Accuracy', 'Battery', 'View Map'],
                'widths' => [52, 26, 16, 10, 12, 11, 14],
                'rows' => $rows,
                'empty_message' => "No location records found for {$empName} ({$from->format('d M Y')} to {$to->format('d M Y')}).",
            ];
        }

        $xlsxBinary = SimpleXlsxWriter::createWorkbook($sheets);

        if ($employees->count() === 1) {
            $emp = $employees->first();
            $cleanEmpName = trim(preg_replace('/[^A-Za-z0-9 _.-]/', '_', $emp->displayName()), '_ ') ?: 'Employee';
            $dateSlug = $isMultiDay ? ($from->format('d M Y') . '_to_' . $to->format('d M Y')) : $from->format('d M Y');
            $filename = "Location_Timeline_Report_{$cleanEmpName}_{$dateSlug}.xlsx";
        } else {
            $cleanCompany = trim(preg_replace('/[^A-Za-z0-9 _.-]/', '_', $overrideCompanyName ?: $defaultCompany), '_ ') ?: 'Company';
            $dateSlug = $isMultiDay ? ($from->format('d M Y') . '_to_' . $to->format('d M Y')) : $from->format('d M Y');
            $filename = "Location_Timeline_Report_{$cleanCompany}_{$dateSlug}.xlsx";
        }

        return response($xlsxBinary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'max-age=0, no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }


    public function realtime(Request $request)
    {
        $authUser = auth()->user();
        if ($authUser && !$authUser->hasPermission('tracking.view') && !$authUser->hasPermission('geofence.tracking') && !$authUser->isSuperAdmin()) {
            return back()->with('error', 'You do not have permission to access Live Tracking.');
        }

        $allActiveStaffQuery = User::query()->where('status', 'active');
        if ($authUser && !$authUser->isSuperAdmin()) {
            $accessible = $authUser->accessibleCompanyIds();
            if (!empty($accessible)) {
                $allActiveStaffQuery->whereIn('company_id', $accessible);
            }
        }

        $allActiveStaff = $allActiveStaffQuery->with(['company', 'department', 'faceImages'])->orderBy('first_name')->get();
        $totalActiveCount = $allActiveStaff->count();

        // Check who is punched in today
        $todayDate = now('Asia/Kolkata')->toDateString();
        $punchedInUserIds = \App\Models\AttendancePunch::whereDate('work_date', $todayDate)
            ->where('type', 'in')
            ->pluck('user_id')
            ->unique()
            ->all();

        // Staff who have coordinates
        $staffWithLocation = $allActiveStaff->filter(function($u) {
            return !empty($u->last_lat) && !empty($u->last_lng);
        })->values();

        $punchInCount = count(array_intersect($allActiveStaff->pluck('id')->all(), $punchedInUserIds));
        $visibleCount = $staffWithLocation->count();
        if ($visibleCount === 0 && $punchInCount > 0) {
            $visibleCount = $punchInCount;
        }

        // Live ON vs Live OFF cutoff (within last 30 minutes)
        $cutoff = now()->subMinutes(30);
        $liveOnCount = 0;
        $liveOffCount = 0;

        $staffData = $allActiveStaff->map(function($u) use ($punchedInUserIds, $cutoff, &$liveOnCount, &$liveOffCount) {
            $isLive = !empty($u->last_location_at) && $u->last_location_at >= $cutoff;
            if ($isLive) {
                $liveOnCount++;
            } else {
                $liveOffCount++;
            }

            $isPunchedIn = in_array($u->id, $punchedInUserIds, true);
            $lastPing = $u->locationPings()->latest('pinged_at')->first();
            $address = $lastPing?->address ?: ($u->address ?: 'Surat, Gujarat, India');
            $lastSeen = $u->last_location_at ? $u->last_location_at->diffForHumans() : 'Never';

            return [
                'id' => $u->id,
                'name' => $u->displayName(),
                'first_name' => $u->first_name,
                'last_name' => $u->last_name,
                'code' => $u->employee_code,
                'phone' => $u->phone,
                'role' => $u->role,
                'department_id' => $u->department_id,
                'department_name' => $u->department?->name ?? 'General',
                'company_id' => $u->company_id,
                'company_name' => $u->company?->name ?? 'Tulsi Fabrics',
                'avatar_url' => $u->avatarUrl(),
                'initials' => $u->initials(),
                'lat' => $u->last_lat ? (float)$u->last_lat : null,
                'lng' => $u->last_lng ? (float)$u->last_lng : null,
                'last_seen' => $lastSeen,
                'address' => $address,
                'is_live' => $isLive,
                'is_punched_in' => $isPunchedIn,
                'profile_url' => route('employees.show', $u->id),
            ];
        });

        $departments = \App\Models\Department::orderBy('name')->get();
        $companies = \App\Models\Company::orderBy('name')->get();
        $categories = \App\Models\Category::orderBy('name')->get();

        return view('tracking.realtime', compact(
            'allActiveStaff',
            'staffData',
            'totalActiveCount',
            'visibleCount',
            'liveOnCount',
            'liveOffCount',
            'departments',
            'companies',
            'categories'
        ));
    }

    /**
     * Manage Geo-fences list and map screen matching Screenshot 3
     */
    public function geofences(Request $request)
    {
        $authUser = auth()->user();
        if ($authUser && !$authUser->hasPermission('geofence.view') && !$authUser->hasPermission('geofence.tracking') && !$authUser->isSuperAdmin()) {
            return back()->with('error', 'You do not have permission to view Geofences.');
        }

        $compQuery = \App\Models\CompanyGeofence::with('company');
        if ($authUser && !$authUser->isSuperAdmin()) {
            $accessible = $authUser->accessibleCompanyIds();
            if (!empty($accessible)) {
                $compQuery->where(function($q) use ($accessible) {
                    $q->whereIn('company_id', $accessible)
                      ->orWhereNull('company_id');
                    foreach ($accessible as $cid) {
                        $q->orWhereJsonContains('assigned_companies', (string)$cid)
                          ->orWhereJsonContains('assigned_companies', (int)$cid);
                    }
                });
            }
        }
        $geofences = $compQuery->orderByDesc('id')->get();

        $companies = \App\Models\Company::orderBy('name')->get();
        $departments = \App\Models\Department::orderBy('name')->get();
        $categories = \App\Models\Category::orderBy('name')->get();
        $employees = User::where('status', 'active')->with(['category', 'department', 'company'])->orderBy('first_name')->get();

        return view('tracking.geofences', compact('geofences', 'companies', 'departments', 'categories', 'employees'));
    }

    public function storeGeofence(Request $request)
    {
        $authUser = auth()->user();
        if ($authUser && !$authUser->hasPermission('settings.manage') && !$authUser->isSuperAdmin() && !$authUser->isAdmin()) {
            return back()->with('error', 'You do not have permission to add Geofences.');
        }

        $data = $request->validate([
            'company_id' => 'nullable|exists:companies,id',
            'assigned_companies' => 'nullable|array',
            'name' => 'nullable|string',
            'address' => 'nullable|string',
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
            'radius' => 'required|integer|min:5',
            'category' => 'nullable|string',
            'assigned_categories' => 'nullable|array',
            'assigned_departments' => 'nullable|array',
            'assigned_employees' => 'nullable|array',
            'status' => 'nullable|string',
        ]);

        if (empty($data['name'])) {
            $rawTitle = !empty($data['address']) ? trim(\Illuminate\Support\Str::before($data['address'], ' — ')) : '';
            $data['name'] = !empty($rawTitle) ? \Illuminate\Support\Str::limit($rawTitle, 60) : 'Geofence ' . date('Y-m-d H:i');
        }

        $data['assigned_companies'] = array_values($request->input('assigned_companies', []));
        $data['assigned_categories'] = array_values($request->input('assigned_categories', []));
        $data['assigned_departments'] = array_values($request->input('assigned_departments', []));
        $data['assigned_employees'] = array_values($request->input('assigned_employees', []));

        if (empty($data['company_id']) && !empty($data['assigned_companies'])) {
            $data['company_id'] = (int) $data['assigned_companies'][0];
        }

        $data['status'] = $data['status'] ?? 'active';

        \App\Models\CompanyGeofence::create($data);

        return redirect()->route('tracking.geofences')->with('ok', 'New Geo-fence location configured successfully.');
    }

    public function updateGeofence(Request $request, \App\Models\CompanyGeofence $geofence)
    {
        $authUser = auth()->user();
        if ($authUser && !$authUser->hasPermission('settings.manage') && !$authUser->isSuperAdmin() && !$authUser->isAdmin()) {
            return back()->with('error', 'You do not have permission to edit Geofences.');
        }

        $data = $request->validate([
            'company_id' => 'nullable|exists:companies,id',
            'assigned_companies' => 'nullable|array',
            'name' => 'nullable|string',
            'address' => 'nullable|string',
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
            'radius' => 'required|integer|min:5',
            'category' => 'nullable|string',
            'assigned_categories' => 'nullable|array',
            'assigned_departments' => 'nullable|array',
            'assigned_employees' => 'nullable|array',
            'status' => 'nullable|string',
        ]);

        if (empty($data['name'])) {
            $rawTitle = !empty($data['address']) ? trim(\Illuminate\Support\Str::before($data['address'], ' — ')) : '';
            $data['name'] = !empty($rawTitle) ? \Illuminate\Support\Str::limit($rawTitle, 60) : $geofence->name;
        }

        $data['assigned_companies'] = array_values($request->input('assigned_companies', []));
        $data['assigned_categories'] = array_values($request->input('assigned_categories', []));
        $data['assigned_departments'] = array_values($request->input('assigned_departments', []));
        $data['assigned_employees'] = array_values($request->input('assigned_employees', []));

        if (!empty($data['assigned_companies'])) {
            $data['company_id'] = (int) $data['assigned_companies'][0];
        } else {
            $data['company_id'] = null;
        }

        $geofence->update($data);

        return redirect()->route('tracking.geofences')->with('ok', 'Geo-fence updated successfully.');
    }


    public function destroyGeofence(\App\Models\CompanyGeofence $geofence)
    {
        $authUser = auth()->user();
        if ($authUser && !$authUser->hasPermission('settings.manage') && !$authUser->isSuperAdmin() && !$authUser->isAdmin()) {
            return back()->with('error', 'You do not have permission to delete Geofences.');
        }

        $geofence->delete();

        return redirect()->route('tracking.geofences')->with('ok', 'Geo-fence deleted successfully.');
    }

    public function searchLocations(Request $request)
    {
        $q = trim((string) $request->get('q', ''));
        if (strlen($q) < 2) {
            return response()->json(['results' => []]);
        }

        $results = \App\Services\GeoService::searchPlaces($q);
        return response()->json(['results' => $results]);
    }
}

