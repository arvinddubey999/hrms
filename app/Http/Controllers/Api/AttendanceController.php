<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendancePunch;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\FaceService;
use App\Services\GeoService;
use Illuminate\Http\Request;

class AttendanceController extends Controller
{
    public function punch(Request $request, AttendanceService $attendance)
    {
        $data = $request->validate([
            'type' => 'nullable|in:in,out',
            'lat' => 'required|numeric',
            'lng' => 'required|numeric',
            'location_text' => 'nullable|string',
            'face_detected' => 'nullable|boolean',
            'photo' => 'nullable|file|max:12288',
            'employee_id' => 'nullable|exists:users,id',
            'auto_detect' => 'nullable|boolean',
            'battery' => 'nullable',
            'face_embedding' => 'nullable',
            'face_model_version' => 'nullable|string|max:64',
            'liveness_frames' => 'nullable|integer|min:1|max:20',
            'liveness_verified' => 'nullable|boolean',
            'liveness_type' => 'nullable|string|max:32',
        ]);

        $actor = $request->user();
        $target = $actor;
        $source = 'mobile';
        $skip = false;
        $alreadyFaceVerified = false;

        $canMarkOthers = $actor->isSuperAdmin()
            || $actor->isManager()
            || $actor->hasPermission('attendance.mark')
            || $actor->hasPermission('attendance.bulk')
            || $actor->hasPermission('employee.edit')
            || $actor->hasPermission('employees.edit');

        $rawEmbedding = $request->input('face_embedding');
        $modelVersion = (string) ($request->input('face_model_version') ?: config('face.model_version', 'mobilefacenet_192_v1'));
        $livenessFrames = (int) ($request->input('liveness_frames') ?? 0);
        $minFrames = (int) config('face.min_consistent_frames', 3);
        $requireLiveness = (bool) config('face.require_liveness', true);
        $livenessVerified = $request->boolean('liveness_verified');

        // 1. Auto-Detect Mode: strictly identify employee using on-device MobileFaceNet embedding
        // Security: never trust any employee_id sent by client during auto_detect mode.
        if ($request->boolean('auto_detect')) {
            if (!$canMarkOthers) {
                return response()->json(['message' => 'You do not have permission to mark attendance for other staff.'], 403);
            }
            if (empty($rawEmbedding)) {
                return response()->json([
                    'success' => false,
                    'message' => 'On-device AI face embedding is required for Auto-Detect Staff. Please update the mobile app and scan directly.',
                ], 422);
            }
            if ($requireLiveness && (!$livenessVerified || $livenessFrames < $minFrames)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Live face check failed! Please blink your eyes clearly inside the circle (photos/screens are not allowed).',
                ], 422);
            }

            $recog = FaceService::recognizeStaffFromEmbedding($rawEmbedding, $modelVersion, $actor);
            if (!$recog['recognized']) {
                return response()->json([
                    'success' => false,
                    'message' => $recog['reason'] ?? 'Unknown face! No registered employee matched cleanly.',
                ], 422);
            }

            $target = $recog['user'];
            $source = 'manager';
            $skip = false;
            $alreadyFaceVerified = true;

            // Enforce geofence strictly if recognized employee is set to Geofence (Company Office)
            if (!$target->isAnywherePunchValid() && !GeoService::insideOffice((float) $data['lat'], (float) $data['lng'], null, $target)) {
                return response()->json([
                    'success' => false,
                    'outside_geofence' => true,
                    'message' => "{$target->displayName()} is outside the allowed company office location. Attendance can be marked only at workplace.",
                ], 422);
            }
        } elseif (!empty($data['employee_id']) && (int) $data['employee_id'] !== $actor->id) {
            // Authorized staff manually selected employee
            if (!$canMarkOthers) {
                return response()->json(['message' => 'You do not have permission to mark attendance for other staff.'], 403);
            }
            $target = User::findOrFail($data['employee_id']);
            $source = 'manager';
            $skip = true;
        }

        if (!$target->mobile_attendance && $source === 'mobile') {
            return response()->json(['message' => 'Mobile attendance is disabled for this user.'], 422);
        }

        // 2. Self / Target Verification using on-device 192-d embedding (strictly no legacy pixel fallback)
        if (!$alreadyFaceVerified && ($target->ai_selfie || !empty($rawEmbedding))) {
            if (empty($rawEmbedding)) {
                return response()->json([
                    'success' => false,
                    'message' => "AI Face Verification is required for {$target->displayName()}. Please update the mobile app and scan your face.",
                ], 422);
            }
            if ($requireLiveness && (!$livenessVerified || $livenessFrames < $minFrames)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Live face check failed! Please blink your eyes clearly inside the circle (photos/screens are not allowed).',
                ], 422);
            }

            $ver = FaceService::verifyUserEmbedding($target, $rawEmbedding, $modelVersion);
            if (!$ver['matched']) {
                return response()->json([
                    'success' => false,
                    'needs_enrollment' => $ver['needs_enrollment'] ?? false,
                    'message' => $ver['reason'] ?? 'Face verification failed! Captured face does not match registered employee profile.',
                ], 422);
            }
        }

        // Prevent duplicate punch submissions within 20 seconds (accidental double tap / replay protection)
        $recentDuplicate = AttendancePunch::query()
            ->where('user_id', $target->id)
            ->where('punched_at', '>=', now('Asia/Kolkata')->subSeconds(20))
            ->exists();
        if ($recentDuplicate) {
            return response()->json([
                'success' => false,
                'message' => "Attendance punch was already recorded for {$target->displayName()} just now. Please wait a moment.",
            ], 422);
        }

        $type = strtolower($data['type'] ?? 'in');
        $todayStr = now('Asia/Kolkata')->toDateString();
        $lastPunch = AttendancePunch::query()
            ->where('user_id', $target->id)
            ->whereDate('work_date', $todayStr)
            ->orderByDesc('punched_at')
            ->first();

        // Auto-toggle punch: If last punch was IN -> punch OUT; if OUT or no punch -> punch IN
        if ($lastPunch && strtolower($lastPunch->type) === 'in') {
            $type = 'out';
        } elseif (!$lastPunch || strtolower($lastPunch->type) === 'out') {
            $type = 'in';
        }

        $punch = $attendance->punch(
            $target,
            $type,
            (float) $data['lat'],
            (float) $data['lng'],
            $data['location_text'] ?? null,
            $request->file('photo'),
            true, // face is verified
            $source,
            $actor,
            $skip,
        );

        $nextAction = strtolower($punch->type) === 'in' ? 'out' : 'in';

        // Update battery if passed
        if ($request->filled('battery')) {
            $cleanBat = preg_replace('/[^0-9]/', '', (string)$request->input('battery'));
            if (is_numeric($cleanBat)) {
                $lastPing = $target->locationPings()->latest('pinged_at')->first();
                if ($lastPing) {
                    $lastPing->update(['battery' => (int)$cleanBat]);
                }
            }
        }

        return response()->json([
            'success' => true,
            'punch' => $this->serialize($punch),
            'employee' => [
                'id' => $target->id,
                'name' => $target->displayName(),
                'employee_code' => $target->employee_code,
                'department' => $target->department?->name ?? (string)$target->department,
                'avatar' => $target->avatarUrl(),
            ],
            'greeting' => $punch->greeting,
            'speak' => $punch->greeting . ", " . strtoupper($type) . " PUNCH MARKED",
            'next_action' => $nextAction,
            'inside' => GeoService::insideOffice((float) $data['lat'], (float) $data['lng'], null, $target),
        ]);
    }

    public function recognizeAndPunch(Request $request, AttendanceService $attendance)
    {
        $request->merge(['auto_detect' => true, 'type' => 'in']);
        return $this->punch($request, $attendance);
    }

    public function today(Request $request)
    {
        $user = $request->user();
        $userId = $user->id;
        $todayStr = now('Asia/Kolkata')->toDateString();

        $punches = AttendancePunch::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $todayStr)
            ->orderBy('punched_at')
            ->get();

        $last = $punches->last();
        $lat = $request->filled('lat') ? (float) $request->query('lat') : null;
        $lng = $request->filled('lng') ? (float) $request->query('lng') : null;

        return response()->json([
            'punches' => $punches->map(fn ($p) => $this->serialize($p)),
            'next_action' => ($last && strtolower($last->type) === 'in') ? 'out' : 'in',
            'geofence' => $this->buildGeofenceStatus($user, $lat, $lng),
        ]);
    }

    public function geofenceStatus(Request $request)
    {
        $user = $request->user();
        $lat = $request->filled('lat') ? (float) $request->query('lat') : null;
        $lng = $request->filled('lng') ? (float) $request->query('lng') : null;

        return response()->json($this->buildGeofenceStatus($user, $lat, $lng));
    }

    private function buildGeofenceStatus(User $user, ?float $lat = null, ?float $lng = null): array
    {
        $requiresGeofence = !$user->isAnywherePunchValid();

        $setting = \App\Models\Setting::current();
        $geofences = \App\Models\CompanyGeofence::where('status', 'active')->get();
        $applicableFences = GeoService::applicableGeofencesForUser($user, $geofences);

        $fenceAddress = null;
        $fenceRadius = null;
        if ($applicableFences->isNotEmpty()) {
            $first = $applicableFences->first();
            $fenceAddress = $first->address ?: $first->name;
            $fenceRadius = (int) ($first->radius ?: 100);
        } elseif ($setting && $setting->office_lat && $setting->office_lng) {
            $fenceAddress = $setting->company_address ?: $setting->company_name;
            $fenceRadius = (int) ($setting->geofence_radius_m ?: 100);
        }

        $hasConfiguredGeofence = $applicableFences->isNotEmpty()
            || ($setting && $setting->office_lat && $setting->office_lng)
            || $geofences->isNotEmpty();

        if (!$requiresGeofence || !$hasConfiguredGeofence) {
            return [
                'geofence_required' => false,
                'inside' => true,
                'location_missing' => false,
                'message' => null,
                'geofence_address' => $fenceAddress ?: '',
                'radius' => $fenceRadius,
            ];
        }

        if ($lat === null || $lng === null || ($lat == 0.0 && $lng == 0.0)) {
            return [
                'geofence_required' => true,
                'inside' => false,
                'location_missing' => true,
                'message' => 'You are not within the allowed location radius',
                'geofence_address' => $fenceAddress ?: '',
                'radius' => $fenceRadius,
            ];
        }

        $inside = GeoService::insideOffice($lat, $lng, $setting, $user);

        return [
            'geofence_required' => true,
            'inside' => $inside,
            'location_missing' => false,
            'message' => $inside ? null : 'You are not within the allowed location radius',
            'geofence_address' => $fenceAddress ?: '',
            'radius' => $fenceRadius,
        ];
    }

    public function statistics(Request $request)
    {
        $user = $request->user();
        $targetDate = $request->get('date') ? \Carbon\Carbon::parse($request->get('date'))->setTimezone('Asia/Kolkata') : now('Asia/Kolkata');
        $targetDateStr = $targetDate->toDateString();

        if ($user->isSuperAdmin()) {
            $usersQuery = User::query();
        } else {
            $compIds = $user->accessibleCompanyIds();
            if ($user->isAdmin() || $user->isManager() || $user->hasPermission('employee.view') || $user->hasPermission('attendance.view')) {
                $usersQuery = User::query();
                if (!empty($compIds)) {
                    $usersQuery->whereIn('company_id', $compIds);
                } elseif ($user->company_id) {
                    $usersQuery->where('company_id', $user->company_id);
                } else {
                    $usersQuery->where('id', $user->id);
                }
            } else {
                $usersQuery = User::query()->where('id', $user->id);
            }
        }

        $allUsers = $usersQuery->get();
        $activeUsers = $allUsers->where('status', 'active');
        $archivedUsers = $allUsers->where('status', '!=', 'active');

        $punchesToday = AttendancePunch::query()
            ->whereDate('work_date', $targetDateStr)
            ->orderBy('punched_at')
            ->get()
            ->groupBy('user_id');

        $presentUserIds = [];
        $notMarkedUserIds = [];
        $lateUserIds = [];
        $earlyUserIds = [];
        $absentUserIds = [];
        $leaveUserIds = [];

        $employeesList = [];

        foreach ($activeUsers as $u) {
            $uPunches = $punchesToday->get($u->id, collect());
            $firstIn = $uPunches->firstWhere('type', 'in');
            $lastOut = $uPunches->where('type', 'out')->last();

            $isPresent = $uPunches->where('type', 'in')->count() > 0;
            $isNotMarked = !$isPresent;
            $isLate = false;
            $isEarly = false;
            $isAbsent = false;
            $isLeave = false;

            $isHalfDay = false;
            $otMins = 0;
            if ($isPresent) {
                $presentUserIds[] = $u->id;
                $shiftStart = $u->shift?->start_time;
                if ($shiftStart && $firstIn && $firstIn->punched_at->format('H:i:s') > $shiftStart) {
                    $isLate = true;
                    $lateUserIds[] = $u->id;
                }
                $shiftEnd = $u->shift?->end_time;
                if ($shiftEnd && $lastOut && $lastOut->punched_at->format('H:i:s') < $shiftEnd) {
                    $isEarly = true;
                    $earlyUserIds[] = $u->id;
                }

                // Check half day & OT
                if ($firstIn && $lastOut) {
                    $workedMins = $firstIn->punched_at->diffInMinutes($lastOut->punched_at);
                    if ($workedMins > 0 && $workedMins < 420) {
                        $isHalfDay = true;
                    }
                    if ($workedMins > 480) {
                        $otMins = $workedMins - 480;
                    }
                }
            } else {
                $notMarkedUserIds[] = $u->id;
            }

            $todayStatus = $isPresent ? ($isHalfDay ? 'half_day' : ($isLate ? 'late' : 'present')) : 'not_marked';

            $durationFormatted = null;
            if ($firstIn && $lastOut) {
                $mins = $firstIn->punched_at->diffInMinutes($lastOut->punched_at);
                $durationFormatted = number_format($mins / 60, 2) . ' hrs';
            } elseif ($firstIn && $targetDateStr === now('Asia/Kolkata')->toDateString()) {
                $mins = $firstIn->punched_at->diffInMinutes(now('Asia/Kolkata'));
                $durationFormatted = number_format(max(0, $mins) / 60, 2) . ' hrs';
            }

            $employeesList[] = [
                'id' => $u->id,
                'name' => $u->displayName(),
                'first_name' => $u->first_name,
                'last_name' => $u->last_name,
                'phone' => $u->phone,
                'email' => $u->email,
                'role' => $u->role,
                'company_id' => $u->company_id,
                'company_name' => $u->company?->name ?? 'Default Company',
                'department' => $u->department ?: 'General',
                'designation' => $u->designation ?: 'Employee',
                'photo' => $u->profile_photo ? url('storage/'.$u->profile_photo) : null,
                'status' => $u->status,
                'today_status' => $todayStatus,
                'is_present' => $isPresent,
                'is_half_day' => $isHalfDay,
                'is_not_marked' => $isNotMarked,
                'is_late' => $isLate,
                'is_early' => $isEarly,
                'is_absent' => $isAbsent,
                'is_leave' => $isLeave,
                'ot_minutes' => $otMins,
                'ot_hours' => sprintf('%02d:%02d', intdiv($otMins, 60), $otMins % 60),
                'in_time' => $firstIn ? $firstIn->punched_at->format('h:i A') : null,
                'out_time' => $lastOut ? $lastOut->punched_at->format('h:i A') : null,
                'duration' => $durationFormatted,
                'in_photo' => $firstIn && $firstIn->photo ? url('storage/'.$firstIn->photo) : null,
                'out_photo' => $lastOut && $lastOut->photo ? url('storage/'.$lastOut->photo) : null,
            ];
        }

        $todayObj = now('Asia/Kolkata')->startOfDay();
        $bdayQuery = User::whereNotNull('birthday')->where('status', 'active');
        if (!$user->isSuperAdmin()) {
            $compIds = $user->accessibleCompanyIds();
            if (!empty($compIds)) {
                $bdayQuery->whereIn('company_id', $compIds);
            } elseif ($user->company_id) {
                $bdayQuery->where('company_id', $user->company_id);
            } else {
                $bdayQuery->where('id', $user->id);
            }
        }
        $todayBirthdays = $bdayQuery->get()
            ->filter(function ($b) use ($todayObj) {
                if (!$b->birthday) return false;
                $bdayThisYear = \Carbon\Carbon::createFromDate($todayObj->year, $b->birthday->month, $b->birthday->day)->startOfDay();
                if ($bdayThisYear->lt($todayObj)) {
                    $bdayThisYear->addYear();
                }
                $diffDays = $todayObj->diffInDays($bdayThisYear, false);
                return $diffDays >= 0 && $diffDays <= 7;
            })
            ->map(function ($b) use ($todayObj) {
                $bdayThisYear = \Carbon\Carbon::createFromDate($todayObj->year, $b->birthday->month, $b->birthday->day)->startOfDay();
                if ($bdayThisYear->lt($todayObj)) {
                    $bdayThisYear->addYear();
                }
                $diffDays = (int) $todayObj->diffInDays($bdayThisYear, false);
                return [
                    'id' => $b->id,
                    'name' => $b->displayName(),
                    'photo' => $b->profile_photo ? url('storage/'.$b->profile_photo) : null,
                    'age' => \Carbon\Carbon::parse($b->birthday)->age,
                    'department' => $b->department ?: ($b->company?->name ?? 'Staff'),
                    'days_until' => $diffDays,
                    'date_formatted' => \Carbon\Carbon::parse($b->birthday)->format('d-m-Y'),
                    'is_today' => $diffDays === 0,
                ];
            })
            ->values();

        $counts = [
            'not_marked' => count($notMarkedUserIds),
            'present' => count($presentUserIds),
            'absence' => count($absentUserIds),
            'late' => count($lateUserIds),
            'leave' => count($leaveUserIds),
            'early' => count($earlyUserIds),
            'heads' => $activeUsers->count(),
            'archived' => $archivedUsers->count(),
            'admin' => $activeUsers->filter(fn($u) => in_array(strtolower(trim($u->role ?? '')), ['admin', 'super admin', 'superadmin'], true))->count(),
            'manager' => $activeUsers->filter(fn($u) => strtolower(trim($u->role ?? '')) === 'manager')->count(),
            'employee' => $activeUsers->filter(fn($u) => !in_array(strtolower(trim($u->role ?? '')), ['admin', 'super admin', 'superadmin', 'manager'], true))->count(),
        ];

        $accessibleCompanies = $user->isSuperAdmin()
            ? \App\Models\Company::select('id', 'name')->get()
            : \App\Models\Company::whereIn('id', $user->accessibleCompanyIds())->select('id', 'name')->get();

        return response()->json([
            'date' => $targetDate->format('M d, Y'),
            'raw_date' => $targetDateStr,
            'is_super_admin' => $user->isSuperAdmin(),
            'accessible_companies' => $accessibleCompanies,
            'counts' => $counts,
            'employees' => $employeesList,
            'birthdays' => $todayBirthdays,
        ]);
    }

    public function history(Request $request, AttendanceService $attendance)
    {
        $userId = $request->get('user_id') ?: $request->user()->id;
        $targetUser = User::find($userId) ?: $request->user();

        $year = (int) $request->get('year', now('Asia/Kolkata')->year);
        $month = (int) $request->get('month', now('Asia/Kolkata')->month);
        $summary = $attendance->monthSummary($targetUser, $year, $month);

        // Recent months for Previous Reports: Current month first + any of previous 3 months with attendance records
        $nowIst = now('Asia/Kolkata');
        $recentMonths = [];
        for ($offset = 0; $offset <= 3; $offset++) {
            $mDate = $nowIst->copy()->startOfMonth()->subMonths($offset);
            $hasPunches = AttendancePunch::query()
                ->where('user_id', $targetUser->id)
                ->whereYear('work_date', $mDate->year)
                ->whereMonth('work_date', $mDate->month)
                ->exists();
            if ($offset === 0 || $hasPunches) {
                $recentMonths[] = [
                    'month' => (int) $mDate->month,
                    'year' => (int) $mDate->year,
                    'month_name' => $mDate->format('F'),
                    'has_report' => $hasPunches,
                ];
            }
        }

        return response()->json([
            'employee' => [
                'id' => $targetUser->id,
                'name' => $targetUser->displayName(),
                'phone' => $targetUser->phone ?: '+918169426418',
                'email' => $targetUser->email ?: 'arvinddubey999@gmail.com',
                'designation' => $targetUser->designation ?: 'Staff Member',
                'photo' => $targetUser->photo ? url('storage/'.$targetUser->photo) : '',
            ],
            'recent_months' => $recentMonths,
            'payable_days' => $summary['payable'],
            'present' => $summary['present'],
            'absent' => $summary['absent'],
            'leave' => $summary['leave'],
            'week_off' => $summary['weekOff'],
            'holiday' => $summary['holiday'],
            'wop' => $summary['wop'],
            'hop' => $summary['hop'],
            'late' => $summary['late'],
            'early' => $summary['early'] ?? 0,
            'half' => $summary['half'],
            'double_duty' => $summary['doubleDuty'] ?? 0,
            'days' => collect($summary['rows'])->map(fn ($row) => [
                'date' => $row['date'],
                'status' => $row['status'],
                'has_in_no_out' => $row['has_in_no_out'] ?? false,
                'hours' => $row['hours'],
                'in' => optional($row['ins']->first())->punched_at?->format('h:i A'),
                'out' => optional($row['outs']->last())->punched_at?->format('h:i A'),
                'ins_list' => $row['ins']->map(fn ($p) => $this->serialize($p)),
                'outs_list' => $row['outs']->map(fn ($p) => $this->serialize($p)),
            ]),
        ]);
    }

    public function monthlyReport(Request $request, AttendanceService $attendance)
    {
        $userId = $request->get('user_id') ?: $request->user()->id;
        $targetUser = User::findOrFail($userId);

        $year = (int) $request->get('year', now('Asia/Kolkata')->year);
        $month = (int) $request->get('month', now('Asia/Kolkata')->month);

        return view('employees.monthly-print', [
            'staff' => $targetUser,
            'summary' => $attendance->monthSummary($targetUser, $year, $month),
            'year' => $year,
            'month' => $month,
        ]);
    }

    public function registerFcmToken(Request $request)
    {
        $token = $request->input('fcm_token')
            ?: $request->input('fcmToken')
            ?: $request->input('device_token')
            ?: $request->input('token');

        if (empty($token)) {
            return response()->json(['ok' => false, 'message' => 'fcm_token is required.'], 422);
        }

        // Auto-check column exists
        try {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('users', 'fcm_token')) {
                \Illuminate\Support\Facades\Schema::table('users', function (\Illuminate\Database\Schema\Blueprint $table) {
                    $table->string('fcm_token', 500)->nullable();
                });
            }
        } catch (\Throwable $e) {}

        $user = $request->user();
        if (!$user && $request->filled('user_id')) {
            $user = User::find($request->input('user_id'));
        }
        if (!$user) {
            $apiToken = $request->bearerToken() ?: $request->header('X-Api-Token') ?: $request->query('token');
            if ($apiToken) {
                $user = User::where('api_token', $apiToken)->first();
            }
        }

        if ($user) {
            User::where('id', '!=', $user->id)->where('fcm_token', $token)->update(['fcm_token' => null]);
            $user->fcm_token = $token;
            $user->save();

            \Illuminate\Support\Facades\Log::info("FCM Token registered for User #{$user->id} ({$user->name}): " . substr($token, 0, 30) . "...");

            return response()->json([
                'ok' => true,
                'message' => 'FCM Token registered successfully.',
                'user_id' => $user->id,
                'fcm_token' => $user->fcm_token,
            ]);
        }

        return response()->json(['ok' => false, 'message' => 'Unauthenticated or user not found.'], 401);
    }

    public function manualStore(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'status' => 'required|string',
            'shift_id' => 'nullable|exists:shifts,id',
            'work_date' => 'required|date',
            'time' => 'nullable',
            'location_text' => 'nullable|string',
            'remarks' => 'nullable|string',
        ]);

        $actor = $request->user();
        $targetUser = User::findOrFail($data['user_id']);

        $canAdd = $actor->isSuperAdmin()
            || $actor->isAdmin()
            || $actor->hasPermission('attendance.mark')
            || $actor->hasPermission('attendance.bulk');
        if (!$canAdd) {
            return response()->json(['message' => 'Unauthorized to manually add attendance'], 403);
        }

        $type = strtolower($data['status']);
        if (in_array($type, ['in', 'out'])) {
            $timeStr = !empty($data['time']) ? $data['time'] : '09:45:00';
            $punchedAt = \Carbon\Carbon::parse($data['work_date'] . ' ' . $timeStr);

            $punch = AttendancePunch::create([
                'user_id' => $targetUser->id,
                'work_date' => $data['work_date'],
                'type' => $type,
                'source' => 'manual',
                'punched_at' => $punchedAt,
                'location_text' => $data['location_text'] ?: 'Manual Entry',
                'remarks' => $data['remarks'] ?? null,
                'face_detected' => true,
            ]);
            return response()->json(['ok' => true, 'message' => 'Attendance punch created successfully.', 'punch' => $this->serialize($punch)]);
        }

        return response()->json(['ok' => true, 'message' => "Attendance status marked as {$data['status']}."]);
    }

    public function updatePunch(Request $request, AttendancePunch $punch)
    {
        $actor = $request->user();
        $canEdit = $actor->isSuperAdmin() || $actor->isAdmin() || $actor->hasPermission('attendance.edit');
        if (!$canEdit) {
            return response()->json(['message' => 'Unauthorized to update punch'], 403);
        }

        $data = $request->validate([
            'status' => 'nullable|string',
            'time' => 'nullable',
            'location_text' => 'nullable|string',
            'remarks' => 'nullable|string',
            'shift_id' => 'nullable|exists:shifts,id',
        ]);

        $status = strtolower($data['status'] ?? $punch->type);
        if (in_array($status, ['absent', 'week_off', 'holiday', 'leave'])) {
            $punch->delete();
            return response()->json(['ok' => true, 'message' => 'Punch removed and status recorded as ' . strtoupper($status)]);
        }

        $updates = [];
        if ($status === 'half_day') {
            $updates['type'] = 'in';
            $cleanedRemarks = trim(str_ireplace(['DOUBLE_DUTY', 'HALF_DAY'], '', $data['remarks'] ?? $punch->remarks ?? ''));
            $updates['remarks'] = trim(($cleanedRemarks ? $cleanedRemarks . ' | ' : '') . 'HALF_DAY');
        } elseif ($status === 'double_duty') {
            $updates['type'] = 'in';
            $cleanedRemarks = trim(str_ireplace(['DOUBLE_DUTY', 'HALF_DAY'], '', $data['remarks'] ?? $punch->remarks ?? ''));
            $updates['remarks'] = trim(($cleanedRemarks ? $cleanedRemarks . ' | ' : '') . 'DOUBLE_DUTY');
        } elseif (in_array($status, ['wop', 'hop'])) {
            $updates['type'] = 'in';
            $cleanedRemarks = trim(str_ireplace(['DOUBLE_DUTY', 'HALF_DAY', 'WOP', 'HOP'], '', $data['remarks'] ?? $punch->remarks ?? ''));
            $updates['remarks'] = trim(($cleanedRemarks ? $cleanedRemarks . ' | ' : '') . strtoupper($status));
        } else {
            $updates['type'] = in_array($status, ['in', 'out']) ? $status : 'in';
            $cleanedRemarks = trim(str_ireplace(['DOUBLE_DUTY', 'HALF_DAY', 'WOP', 'HOP'], '', $data['remarks'] ?? $punch->remarks ?? ''));
            $updates['remarks'] = $cleanedRemarks;
        }

        if (!empty($data['time'])) {
            $workDate = $punch->work_date->toDateString();
            $updates['punched_at'] = \Carbon\Carbon::parse($workDate . ' ' . $data['time']);
        }
        if (isset($data['location_text'])) {
            $updates['location_text'] = $data['location_text'];
        }

        $punch->update($updates);

        if (!empty($data['shift_id'])) {
            $punch->user?->update(['shift_id' => $data['shift_id']]);
        }

        return response()->json(['ok' => true, 'message' => 'Attendance punch updated successfully.', 'punch' => $this->serialize($punch)]);
    }

    public function destroyPunch(Request $request, AttendancePunch $punch)
    {
        $actor = $request->user();
        $canDelete = $actor->isAdmin() || $actor->isManager() || $actor->hasPermission('attendance.delete') || $actor->hasPermission('attendance.edit');
        if (!$canDelete) {
            return response()->json(['message' => 'Unauthorized to delete punch'], 403);
        }

        $punch->delete();
        return response()->json(['ok' => true, 'message' => 'Attendance punch deleted successfully.']);
    }

    public function checkForgotPunchout(AttendanceService $attendance)
    {
        $count = $attendance->checkAndSendForgotPunchOutReminders();
        return response()->json([
            'ok' => true,
            'message' => "Dispatched {$count} reminder notification(s) for employees who forgot to punch out.",
            'reminders_sent' => $count,
        ]);
    }

    private function serialize(AttendancePunch $punch): array
    {
        return [
            'id' => $punch->id,
            'type' => strtoupper($punch->type),
            'source' => $punch->source,
            'time' => $punch->punched_at->format('h:i A'),
            'at' => $punch->punched_at->toIso8601String(),
            'location' => $punch->location_text ?: 'Office Location',
            'photo' => $punch->photo ? url('storage/'.$punch->photo) : null,
            'greeting' => $punch->greeting,
        ];
    }
}
