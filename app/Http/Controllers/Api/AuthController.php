<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate([
            'login' => 'required|string',
            'password' => 'required|string',
        ]);

        $field = filter_var($data['login'], FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';
        $user = User::query()->where($field, $data['login'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'Invalid phone/email or password'], 422);
        }
        if ($user->status !== 'active') {
            return response()->json(['message' => 'Account is archived'], 403);
        }

        // Ensure users table has fcm_token column (auto-migration check for live server)
        try {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('users', 'fcm_token')) {
                \Illuminate\Support\Facades\Schema::table('users', function (\Illuminate\Database\Schema\Blueprint $table) {
                    $table->string('fcm_token', 500)->nullable();
                });
            }
        } catch (\Throwable $e) {}

        $fcmToken = $request->input('fcm_token')
            ?: $request->input('fcmToken')
            ?: $request->input('device_token')
            ?: $request->input('token');

        if (!empty($fcmToken)) {
            User::where('id', '!=', $user->id)->where('fcm_token', $fcmToken)->update(['fcm_token' => null]);
            $user->fcm_token = $fcmToken;
            \Illuminate\Support\Facades\Log::info("FCM Token stored on login for User #{$user->id} ({$user->name}): " . substr($fcmToken, 0, 30) . "...");
        }

        $token = Str::random(60);
        $user->api_token = $token;
        $user->save();

        $setting = Setting::current();

        return response()->json([
            'token' => $token,
            'fcm_token' => $user->fcm_token,
            'user' => $this->payload($user),
            'company' => [
                'name' => $setting->company_name,
                'address' => $setting->company_address,
                'lat' => (float) $setting->office_lat,
                'lng' => (float) $setting->office_lng,
                'radius' => (int) $setting->geofence_radius_m,
            ],
        ]);
    }

    public function me(Request $request)
    {
        $setting = Setting::current();

        return response()->json([
            'user' => $this->payload($request->user()),
            'company' => [
                'name' => $setting->company_name,
                'address' => $setting->company_address,
                'lat' => (float) $setting->office_lat,
                'lng' => (float) $setting->office_lng,
                'radius' => (int) $setting->geofence_radius_m,
            ],
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->forceFill(['api_token' => null, 'fcm_token' => null])->save();

        return response()->json(['ok' => true]);
    }

    public function team(Request $request)
    {
        if (! $request->user()->isManager()) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $staff = User::query()
            ->where('status', 'active')
            ->where('role', 'employee')
            ->orderBy('first_name')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->displayName(),
                'phone' => $u->phone,
                'photo' => $u->profile_photo ? url('storage/'.$u->profile_photo) : null,
                'ai_selfie' => $u->ai_selfie,
                'mobile_attendance' => $u->mobile_attendance,
                'keypad' => ! $u->mobile_attendance,
            ]);

        return response()->json(['data' => $staff]);
    }

    public function updateProfile(Request $request)
    {
        $actor = $request->user();
        $targetId = $request->get('user_id') ?: $actor->id;

        if ($targetId != $actor->id && !$actor->isManager()) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $targetUser = User::findOrFail($targetId);

        $data = $request->validate([
            'first_name' => 'nullable|string',
            'last_name' => 'nullable|string',
            'phone' => ['nullable', 'string', Rule::unique('users', 'phone')->ignore($targetUser->id)],
            'email' => ['nullable', 'email', Rule::unique('users', 'email')->ignore($targetUser->id)],
            'employee_code' => ['nullable', 'string', Rule::unique('users', 'employee_code')->ignore($targetUser->id)],
            'designation' => 'nullable|string',
            'department' => 'nullable|string',
            'vendor_name' => 'nullable|string',
            'password' => 'nullable|string',
            'birthday' => 'nullable|date',
            'date_of_joining' => 'nullable|date',
            'salary' => 'nullable|numeric',
            'pay_type' => 'nullable|string',
            'profile_photo' => 'nullable|file|max:10240',
        ], [
            'email.unique' => "Please change the email ID because this email is already registered to another employee.",
            'phone.unique' => "Please change the phone number because this phone number is already registered to another employee.",
            'employee_code.unique' => "Please change the employee code because this code is already assigned to another employee.",
        ]);

        if (!empty($data['first_name'])) {
            $targetUser->first_name = $data['first_name'];
        }
        if (isset($data['last_name'])) {
            $targetUser->last_name = $data['last_name'];
        }
        $targetUser->name = trim(($targetUser->first_name ?? '') . ' ' . ($targetUser->last_name ?? ''));

        if (!empty($data['phone'])) {
            $targetUser->phone = $data['phone'];
        }
        if (!empty($data['email'])) {
            $targetUser->email = $data['email'];
        }
        if (isset($data['employee_code'])) {
            $targetUser->employee_code = $data['employee_code'];
        }
        if (isset($data['designation'])) {
            $targetUser->designation = $data['designation'];
        }
        if (isset($data['department'])) {
            $targetUser->department = $data['department'];
        }
        if (isset($data['vendor_name'])) {
            $targetUser->vendor_name = $data['vendor_name'];
        }

        // Handle password safely without corrupting login password!
        if (!empty($data['password']) && $data['password'] !== '********' && trim($data['password']) !== '') {
            $targetUser->password = Hash::make($data['password']);
        }

        if ($request->hasFile('profile_photo')) {
            $path = $request->file('profile_photo')->store('profiles', 'public');
            $targetUser->profile_photo = $path;
        }

        // Toggles
        foreach (['mobile_attendance', 'multiple_attendance', 'ai_selfie', 'live_tracking', 'self_odometer', 'esi_applicable', 'overtime_applicable'] as $flag) {
            if ($request->has($flag)) {
                $val = $request->input($flag);
                $targetUser->$flag = filter_var($val, FILTER_VALIDATE_BOOLEAN);
            }
        }

        if ($request->filled('fcm_token')) {
            $targetUser->forceFill(['fcm_token' => $request->input('fcm_token')]);
        }

        $targetUser->save();

        return response()->json([
            'ok' => true,
            'message' => 'Profile updated successfully!',
            'user' => $this->payload($targetUser),
        ]);
    }

    private function payload(User $user): array
    {
        $shiftFormatted = null;
        if ($user->shift) {
            $startFormatted = $user->shift->start_time ? \Carbon\Carbon::parse($user->shift->start_time)->format('g:i A') : '';
            $endFormatted = $user->shift->end_time ? \Carbon\Carbon::parse($user->shift->end_time)->format('g:i A') : '';
            $timeStr = ($startFormatted && $endFormatted) ? " ({$startFormatted} - {$endFormatted})" : '';
            $shiftFormatted = $user->shift->name . $timeStr;
        }

        $canMarkOthers = $user->isSuperAdmin() || $user->isManager() || $user->hasPermission('attendance.mark') || $user->hasPermission('attendance.bulk') || $user->hasPermission('employee.edit') || $user->hasPermission('employees.edit');
        $canAddAttendance = $user->isSuperAdmin() || $user->isAdmin() || $user->hasPermission('attendance.mark') || $user->hasPermission('attendance.bulk');
        $canEditAttendance = $user->isSuperAdmin() || $user->isAdmin() || $user->hasPermission('attendance.edit');
        $canViewEmployees = $user->isSuperAdmin() || $user->isAdmin() || $user->isManager() || $user->hasPermission('employee.view') || $user->hasPermission('employees.view');
        $canEditEmployees = $user->isSuperAdmin() || $user->isAdmin() || $user->hasPermission('employee.edit') || $user->hasPermission('employees.edit') || $user->hasPermission('employee.manage');
        $canViewTasks = $user->isSuperAdmin() || $user->hasPermission('tasks.view') || $user->hasPermission('tasks.create') || $user->hasPermission('tasks.manage');
        $canCreateTasks = $user->isSuperAdmin() || $user->hasPermission('tasks.create');
        $canManageTasks = $user->isSuperAdmin() || $user->hasPermission('tasks.manage');

        return [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'name' => $user->displayName(),
            'phone' => $user->phone,
            'email' => $user->email,
            'fcm_token' => $user->fcm_token,
            'employee_code' => $user->employee_code,
            'role' => $user->role,
            'designation' => $user->designation,
            'department' => $user->department,
            'company_name' => $user->company?->name ?? 'TULSI FABRICS INDIA PVT LTD',
            'shift_name' => $shiftFormatted ?? 'General Staff Shift (09:45 AM - 08:30 PM)',
            'can_mark_others' => $canMarkOthers,
            'can_add_attendance' => $canAddAttendance,
            'can_edit_attendance' => $canEditAttendance,
            'can_view_employees' => $canViewEmployees,
            'can_edit_employees' => $canEditEmployees,
            'can_view_tasks' => $canViewTasks,
            'can_create_tasks' => $canCreateTasks,
            'can_manage_tasks' => $canManageTasks,
            'permissions' => $user->allPermissions(),
            'vendor_name' => $user->vendor_name,
            'mobile_attendance' => $user->mobile_attendance,
            'multiple_attendance' => $user->multiple_attendance,
            'ai_selfie' => $user->ai_selfie,
            'live_tracking' => $user->live_tracking,
            'self_odometer' => $user->self_odometer,
            'esi_applicable' => $user->esi_applicable,
            'overtime_applicable' => $user->overtime_applicable,
            'punch_from' => $user->isAnywherePunchValid() ? 'anywhere' : 'geofence',
            'punch_from_setting' => $user->punch_from,
            'is_anywhere_active' => $user->isAnywherePunchValid(),
            'anywhere_from_date' => $user->anywhere_from_date?->format('Y-m-d'),
            'anywhere_to_date' => $user->anywhere_to_date?->format('Y-m-d'),
            'is_super_admin' => $user->isSuperAdmin(),
            'accessible_company_ids' => $user->accessibleCompanyIds(),
            'view_self_salary' => $user->view_self_salary,
            'photo' => $user->profile_photo ? url('storage/'.$user->profile_photo) : null,
        ];
    }
}
