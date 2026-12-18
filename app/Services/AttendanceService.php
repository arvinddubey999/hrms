<?php

namespace App\Services;

use App\Models\AttendancePunch;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\FirebaseNotificationService;
use App\Services\GeoService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AttendanceService
{
    public function punch(
        User $user,
        string $type,
        ?float $lat,
        ?float $lng,
        ?string $locationText,
        ?UploadedFile $photo,
        bool $faceDetected,
        string $source = 'mobile',
        ?User $markedBy = null,
        bool $skipGeofence = false,
        ?string $remarks = null,
        ?string $customWorkDate = null,
        ?string $customPunchedAt = null
    ): AttendancePunch {
        $setting = Setting::current();
        $now = $customPunchedAt ? Carbon::parse($customPunchedAt) : now('Asia/Kolkata');
        $workDate = $customWorkDate ?: ($customPunchedAt ? Carbon::parse($customPunchedAt)->toDateString() : $now->toDateString());
        $type = strtolower($type) === 'out' ? 'out' : 'in';

        // Geofence / Location Mode Check:
        // If employee has valid active "anywhere" tour dates, skip geofence restriction;
        // otherwise strictly enforce assigned company/office geofence radius.
        $isAnywhereActive = $user->isAnywherePunchValid(Carbon::parse($workDate));
        $requiresGeofence = !$isAnywhereActive;

        if ($requiresGeofence && ! $skipGeofence && $source === 'mobile') {
            if (! GeoService::insideOffice($lat, $lng, $setting, $user)) {
                throw ValidationException::withMessages(['lat' => 'You are outside the company location. Attendance can be marked only at office.']);
            }
        }

        if ($user->ai_selfie && $source === 'mobile' && ! $skipGeofence) {
            if (! $faceDetected) {
                throw ValidationException::withMessages(['photo' => 'Face not detected. Please take a clear selfie.']);
            }
        }

        $openIn = AttendancePunch::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->where('type', 'in')
            ->orderByDesc('punched_at')
            ->first();

        $last = AttendancePunch::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->orderByDesc('punched_at')
            ->first();

        if (! $user->multiple_attendance && $source !== 'admin') {
            if ($type === 'in' && $openIn && (! $last || $last->type === 'in')) {
                throw ValidationException::withMessages(['type' => 'Already punched IN for this date.']);
            }
            if ($type === 'out' && (! $openIn || ($last && $last->type === 'out'))) {
                throw ValidationException::withMessages(['type' => 'No open IN punch to mark OUT for this date.']);
            }
        }

        $loc = $locationText ?: $this->fallbackLocation($lat, $lng, $setting, $user);

        $path = null;
        if ($photo) {
            $path = $photo->store('punches', 'public');
            try {
                $fullPath = storage_path('app/public/' . $path);
                $this->stampGpsMapWatermark($fullPath, $lat, $lng, $loc, $now);
            } catch (\Throwable $e) {
                Log::warning('GPS Map Watermark stamping failed: ' . $e->getMessage());
            }
        }

        $greeting = $type === 'in' ? GeoService::greetingFor($user, $now) : 'Have a good day '.$user->first_name;

        $punch = AttendancePunch::query()->create([
            'user_id' => $user->id,
            'marked_by' => $markedBy?->id,
            'work_date' => $workDate,
            'type' => $type,
            'source' => $source,
            'punched_at' => $now,
            'lat' => $lat,
            'lng' => $lng,
            'location_text' => $loc,
            'photo' => $path,
            'face_detected' => $faceDetected,
            'greeting' => $greeting,
            'remarks' => $remarks,
        ]);

        // Push notifications are strictly for live mobile punches, never during administrative/bulk entry
        if ($source !== 'admin') {
            FirebaseNotificationService::sendPunchNotification($user, $type, $punch->location_text);
        }

        return $punch;
    }

    public function autoOutIfOutside(User $user, float $lat, float $lng, ?string $address = null): ?AttendancePunch
    {
        if ($user->punch_from !== 'geofence') {
            return null;
        }
        if (GeoService::insideOffice($lat, $lng)) {
            return null;
        }

        $today = now('Asia/Kolkata')->toDateString();
        $last = AttendancePunch::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $today)
            ->orderByDesc('punched_at')
            ->first();

        if (! $last || $last->type !== 'in') {
            return null;
        }

        $punch = AttendancePunch::query()->create([
            'user_id' => $user->id,
            'work_date' => $today,
            'type' => 'out',
            'source' => 'geofence',
            'punched_at' => now('Asia/Kolkata'),
            'lat' => $lat,
            'lng' => $lng,
            'location_text' => $address ?: 'Auto OUT — left company location',
            'face_detected' => false,
            'greeting' => 'You left the company location. Attendance marked OUT.',
        ]);

        FirebaseNotificationService::sendPunchNotification($user, 'out', $punch->location_text);

        return $punch;
    }

    public function isPresentOnDate(User $user, Carbon $date): bool
    {
        return AttendancePunch::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $date->toDateString())
            ->where('type', 'in')
            ->exists();
    }

    public function isApplicableHoliday(User $user, Carbon $date): ?Holiday
    {
        return Holiday::query()
            ->whereDate('date', $date->toDateString())
            ->get()
            ->first(fn($h) => 
                $h->isApplicableToCompany($user->company_id) &&
                $h->isApplicableToDepartment($user->department_id) &&
                $h->isApplicableToCategory($user->category_id)
            );
    }

    public function isWeekOffDay(User $user, Carbon $date): bool
    {
        return (!empty($user->week_off_day) && strcasecmp($user->week_off_day, 'None') !== 0)
            ? (strcasecmp($user->week_off_day, $date->format('l')) === 0)
            : false;
    }

    public function isNonWorkingDay(User $user, Carbon $date): bool
    {
        return $this->isWeekOffDay($user, $date) || ($this->isApplicableHoliday($user, $date) !== null);
    }

    /**
     * Find the preceding working day before a non-working cluster (skipping adjacent week-offs and holidays where employee did NOT work)
     */
    public function getPrecedingWorkingDay(User $user, Carbon $date): Carbon
    {
        $prev = $date->copy()->subDay();
        while ($this->isNonWorkingDay($user, $prev) && !$this->isPresentOrOnLeave($user, $prev) && $prev->gt($date->copy()->subDays(14))) {
            $prev->subDay();
        }
        return $prev;
    }

    /**
     * Find the succeeding working day after a non-working cluster (skipping adjacent week-offs and holidays where employee did NOT work)
     */
    public function getSucceedingWorkingDay(User $user, Carbon $date): Carbon
    {
        $next = $date->copy()->addDay();
        while ($this->isNonWorkingDay($user, $next) && !$this->isPresentOrOnLeave($user, $next) && $next->lt($date->copy()->addDays(14))) {
            $next->addDay();
        }
        return $next;
    }

    /**
     * Check if employee was present or on approved leave on given date
     */
    public function isPresentOrOnLeave(User $user, Carbon $date): bool
    {
        if ($this->isPresentOnDate($user, $date)) {
            return true;
        }

        return LeaveRequest::query()
            ->where('user_id', $user->id)
            ->where('status', 'approved')
            ->whereDate('from_date', '<=', $date)
            ->whereDate('to_date', '>=', $date)
            ->exists();
    }

    /**
     * Client Eligibility Policy (Weekly Off & Holiday Sandwich Rule):
     * - Sunday Weekly Off Eligibility: Saturday Present OR Monday Present.
     *   (If both Saturday & Monday are Absent => Sunday Weekly Off will NOT be granted -> Marked Continuous Absent).
     * - Saturday Holiday + Sunday Weekly Off:
     *   If employee worked on Saturday (H-P), Saturday has physical presence -> Sunday Weekly Off is earned!
     *   If neither was worked: Friday Present OR Monday Present qualifies both; Friday Absent AND Monday Absent => Both Absent.
     * - Present on any adjacent day (e.g. 1 day before or 1 day after) grants the weekly off.
     */
    public function isNonWorkingDayQualified(User $user, Carbon $date): bool
    {
        // 1. Direct immediate adjacent presence check:
        // If employee was present (or on leave) on the immediately preceding calendar day (e.g. Saturday Holiday worked),
        // or on the immediately succeeding calendar day (or next day is today/future), they qualify!
        $immediatePrev = $date->copy()->subDay();
        if ($this->isPresentOrOnLeave($user, $immediatePrev)) {
            return true;
        }

        $immediateNext = $date->copy()->addDay();
        if ($immediateNext->isFuture() || $immediateNext->isToday() || $this->isPresentOrOnLeave($user, $immediateNext)) {
            return true;
        }

        // 2. Cluster traversal: Look backwards skipping unworked non-working days:
        $prevWorkingDay = $this->getPrecedingWorkingDay($user, $date);
        $nextWorkingDay = $this->getSucceedingWorkingDay($user, $date);

        // Preceding working day presence / approved leave
        $prevPresent = $this->isPresentOrOnLeave($user, $prevWorkingDay);
        if ($prevPresent) {
            return true;
        }

        // If succeeding working day is in the future or today, we cannot penalize employee in advance
        if ($nextWorkingDay->isFuture() || $nextWorkingDay->isToday()) {
            return true;
        }

        // Succeeding working day presence / approved leave
        return $this->isPresentOrOnLeave($user, $nextWorkingDay);
    }

    public function isWeekOffQualified(User $user, Carbon $date): bool
    {
        return $this->isNonWorkingDayQualified($user, $date);
    }

    public function isHolidayQualified(User $user, Carbon $holidayDate): bool
    {
        return $this->isNonWorkingDayQualified($user, $holidayDate);
    }

    public function dayStatus(User $user, Carbon $date): string
    {
        $hasIn = $this->isPresentOnDate($user, $date);

        // Check Leave
        $leave = LeaveRequest::query()
            ->where('user_id', $user->id)
            ->where('status', 'approved')
            ->whereDate('from_date', '<=', $date)
            ->whereDate('to_date', '>=', $date)
            ->exists();
        if ($leave) {
            return 'leave';
        }

        // Check Holiday
        $holiday = $this->isApplicableHoliday($user, $date);

        if ($holiday) {
            if ($hasIn) {
                return 'hop'; // Holiday Present (HOP)
            }
            if ($date->isFuture() || $date->isToday() || $this->isHolidayQualified($user, $date)) {
                return 'holiday';
            } else {
                return 'absent'; // Not qualified for holiday credit as per sandwich rule
            }
        }

        // Check Week Off
        $isWeekOffDay = $this->isWeekOffDay($user, $date);

        if ($isWeekOffDay) {
            if ($hasIn) {
                // Rule: WEEK OFF HAI AND WEEK OFF KE DIN AGAR KOI BHI EMPLOYEE PRESENT HOTA HAI TO USKO WOP AANA CHAHIYE , ( WEEK OFF PRESENT )
                return 'wop';
            }
            $todayIst = now('Asia/Kolkata')->startOfDay();
            $dateStart = $date->copy()->startOfDay();
            // Future week-off dates have not arrived yet and must not be counted or highlighted in advance
            if ($dateStart->gt($todayIst)) {
                return 'not_marked';
            }
            if ($dateStart->equalTo($todayIst)) {
                return 'week_off';
            }
            if ($this->isWeekOffQualified($user, $date)) {
                return 'week_off';
            } else {
                return 'absent';
            }
        }

        if ($hasIn) {
            $punchesOnDate = AttendancePunch::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $date->toDateString())
                ->get();

            // Check if explicitly marked as Double Duty (2 days salary)
            $isDoubleDuty = $punchesOnDate->contains(function ($p) {
                return $p->type === 'double_duty' || str_contains(strtoupper($p->remarks ?? ''), 'DOUBLE_DUTY');
            });
            if ($isDoubleDuty) {
                return 'double_duty';
            }

            // Check if explicitly marked as Half Day (0.5 day salary)
            $isHalfDay = $punchesOnDate->contains(function ($p) {
                return $p->type === 'half_day' || str_contains(strtoupper($p->remarks ?? ''), 'HALF_DAY');
            });
            if ($isHalfDay) {
                return 'half_day';
            }

            $firstIn = $punchesOnDate->where('type', 'in')->sortBy('punched_at')->first();

            $isLate = false;
            $shiftStart = $user->shift?->start_time;
            if ($shiftStart && $firstIn && $firstIn->punched_at->format('H:i:s') > $shiftStart) {
                $isLate = true;
            }

            // Punch exists -> Present (or Late if after shift start time). Never show '-' for present days.
            return $isLate ? 'late' : 'present';
        }

        if ($date->isToday() || $date->isFuture()) {
            return 'not_marked';
        }

        return 'absent';
    }

    public function getShiftMinutes(User $user): int
    {
        if ($user->shift && $user->shift->start_time && $user->shift->end_time) {
            $start = Carbon::parse($user->shift->start_time);
            $end = Carbon::parse($user->shift->end_time);
            if ($end->lt($start)) {
                $end->addDay();
            }
            $diff = $start->diffInMinutes($end);
            if ($diff > 0) {
                return $diff;
            }
        }
        return 480; // Standard 8 hours
    }

    public function getDayWorkedMinutes(User $user, Carbon $date): int
    {
        $ins = AttendancePunch::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $date->toDateString())
            ->where('type', 'in')
            ->orderBy('punched_at')
            ->get();
        $outs = AttendancePunch::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $date->toDateString())
            ->where('type', 'out')
            ->orderBy('punched_at')
            ->get();

        $minutes = 0;
        $pairs = max($ins->count(), $outs->count());
        for ($i = 0; $i < $pairs; $i++) {
            if (isset($ins[$i], $outs[$i])) {
                $minutes += $ins[$i]->punched_at->diffInMinutes($outs[$i]->punched_at);
            }
        }
        return $minutes;
    }

    public function monthSummary(User $user, int $year, int $month, ?array $dateRange = null): array
    {
        if ($dateRange && !empty($dateRange)) {
            $days = count($dateRange);
            $dates = $dateRange;
        } else {
            $start = Carbon::create($year, $month, 1);
            $days = $start->daysInMonth;
            $dates = [];
            for ($d = 1; $d <= $days; $d++) {
                $dates[] = Carbon::create($year, $month, $d);
            }
        }

        $present = $absent = $leave = $weekOff = $late = $holiday = $half = $doubleDuty = $wop = $hop = 0;
        $totalOtMinutes = $totalShortMinutes = 0;
        $rows = [];
        $shiftMinutes = $this->getShiftMinutes($user);

        foreach ($dates as $date) {
            $status = $this->dayStatus($user, $date);

            $holidayObj = $this->isApplicableHoliday($user, $date);

            $ins = AttendancePunch::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $date->toDateString())
                ->where('type', 'in')
                ->orderBy('punched_at')
                ->get();
            $outs = AttendancePunch::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $date->toDateString())
                ->where('type', 'out')
                ->orderBy('punched_at')
                ->get();

            $hasInNoOut = ($ins->count() > 0 && $outs->count() === 0);

            if ($status === 'present') {
                $present++;
            } elseif ($status === 'late') {
                $late++;
                $present++;
            } elseif ($status === 'half_day') {
                $half++;
            } elseif ($status === 'double_duty') {
                $doubleDuty++;
            } elseif ($status === 'wop') {
                $wop++;
            } elseif ($status === 'hop') {
                $hop++;
            } elseif ($status === 'absent') {
                $absent++;
            } elseif ($status === 'leave') {
                $leave++;
            } elseif ($status === 'week_off') {
                $weekOff++;
            } elseif ($status === 'holiday') {
                $holiday++;
            }

            $minutes = 0;
            $pairs = max($ins->count(), $outs->count());
            for ($i = 0; $i < $pairs; $i++) {
                if (isset($ins[$i], $outs[$i])) {
                    $minutes += $ins[$i]->punched_at->diffInMinutes($outs[$i]->punched_at);
                }
            }

            // OT and Short calculation
            $otMins = 0;
            $shortMins = 0;
            if ($minutes > 0) {
                if ($minutes > $shiftMinutes) {
                    $otMins = $minutes - $shiftMinutes;
                    $totalOtMinutes += $otMins;
                } elseif ($minutes < $shiftMinutes) {
                    $shortMins = $shiftMinutes - $minutes;
                    $totalShortMinutes += $shortMins;
                }
            }

            $holidayTitle = null;
            if ($holidayObj) {
                $holidayTitle = $holidayObj->name;
                if (!empty($holidayObj->description)) {
                    $holidayTitle .= ' (' . $holidayObj->description . ')';
                }
            }

            $rows[] = [
                'date' => $date->toDateString(),
                'status' => $status,
                'holiday_title' => $holidayTitle,
                'has_in_no_out' => $hasInNoOut,
                'ins' => $ins,
                'outs' => $outs,
                'hours' => sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60),
                'ot_hours' => sprintf('%02d:%02d', intdiv($otMins, 60), $otMins % 60),
                'short_hours' => sprintf('%02d:%02d', intdiv($shortMins, 60), $shortMins % 60),
                'worked_minutes' => $minutes,
                'ot_minutes' => $otMins,
                'short_minutes' => $shortMins,
            ];
        }

        // Zero-attendance safeguard: if an employee has no present/worked days in the month,
        // no Week Offs should be granted or paid.
        $hasAnyWorkedDay = ($present + $half + $doubleDuty + $wop + $hop) > 0;
        if (!$hasAnyWorkedDay) {
            $weekOff = 0;
            $wop = 0;
            $todayIst = now('Asia/Kolkata')->startOfDay();
            foreach ($rows as &$row) {
                if ($row['status'] === 'week_off') {
                    $rowDate = Carbon::parse($row['date'], 'Asia/Kolkata')->startOfDay();
                    if ($rowDate->gt($todayIst)) {
                        $row['status'] = 'not_marked';
                    } else {
                        $row['status'] = 'absent';
                        $absent++;
                    }
                }
            }
            unset($row);
        }

        // Total Qualified Week Offs and Holidays (including days where employee physically worked)
        // For display in WO and H columns so counts do not appear 1 short when employee works on WO / Holiday:
        $totalWeekOff = $weekOff + $wop;
        $totalHoliday = $holiday + $hop;

        // Extra day salary only if employee has WOP / HOP applicable flag checked in Master:
        $extraWop = (!empty($user->wop_applicable)) ? $wop : 0;
        $extraHop = (!empty($user->hop_applicable)) ? $hop : 0;

        // Payable formula: Regular Present + Half Day (0.5) + Double Duty (2.0) + Qualified Week Offs + Qualified Holidays + Extra WOP Day + Extra HOP Day (Leaves are unpaid)
        $payable = $present + ($half * 0.5) + ($doubleDuty * 2.0) + $totalWeekOff + $totalHoliday + $extraWop + $extraHop;
        $holidayPresent = $hop;
        $totalOtHoursFormatted = sprintf('%02d:%02d', intdiv($totalOtMinutes, 60), $totalOtMinutes % 60);
        $totalShortHoursFormatted = sprintf('%02d:%02d', intdiv($totalShortMinutes, 60), $totalShortMinutes % 60);

        // weekOff and holiday hold total counts for display; rawWeekOff and rawHoliday hold unattended counts
        $rawWeekOff = $weekOff;
        $rawHoliday = $holiday;
        $weekOff = $totalWeekOff;
        $holiday = $totalHoliday;

        return compact('present', 'absent', 'leave', 'weekOff', 'rawWeekOff', 'late', 'holiday', 'rawHoliday', 'half', 'doubleDuty', 'wop', 'hop', 'holidayPresent', 'days', 'rows', 'payable', 'totalOtMinutes', 'totalShortMinutes', 'totalOtHoursFormatted', 'totalShortHoursFormatted');
    }

    /**
     * Check active employees who punched IN today but haven't punched OUT,
     * and if 30 minutes have passed since their shift ended, dispatch a Push Notification reminder.
     */
    public function checkAndSendForgotPunchOutReminders(): int
    {
        $today = now('Asia/Kolkata')->toDateString();
        $currentTime = now('Asia/Kolkata');

        // Find all active employees who have an open punch IN today
        $punchedInUserIds = AttendancePunch::query()
            ->whereDate('work_date', $today)
            ->where('type', 'in')
            ->pluck('user_id')
            ->unique();

        if ($punchedInUserIds->isEmpty()) {
            return 0;
        }

        $users = User::query()
            ->with('shift')
            ->whereIn('id', $punchedInUserIds)
            ->where('status', 'active')
            ->get();

        $remindersSent = 0;

        foreach ($users as $user) {
            // Check latest punch today for this user
            $latestPunch = AttendancePunch::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $today)
                ->orderByDesc('punched_at')
                ->first();

            // Only remind if currently still punched IN (latest punch is 'in')
            if (!$latestPunch || $latestPunch->type !== 'in') {
                continue;
            }

            // Prevent spam: Check if reminder was already sent today for this user
            $cacheKey = "forgot_punchout_reminder_{$user->id}_{$today}";
            try {
                if (Cache::has($cacheKey)) {
                    continue;
                }
            } catch (\Throwable $e) {}

            // Determine shift end time (default to 7:00 PM if no specific shift assigned)
            $shiftEndTimeStr = $user->shift?->end_time ?: '19:00:00';
            try {
                $shiftEnd = Carbon::parse($today . ' ' . $shiftEndTimeStr, 'Asia/Kolkata');
            } catch (\Throwable $e) {
                $shiftEnd = Carbon::parse($today . ' 19:00:00', 'Asia/Kolkata');
            }

            // Threshold: 30 minutes after shift end
            $reminderThreshold = $shiftEnd->copy()->addMinutes(30);

            if ($currentTime->greaterThanOrEqualTo($reminderThreshold)) {
                FirebaseNotificationService::sendPunchOutReminderNotification($user, $shiftEnd->format('h:i A'));
                try {
                    Cache::put($cacheKey, true, now('Asia/Kolkata')->endOfDay());
                } catch (\Throwable $e) {}
                $remindersSent++;
                Log::info("Forgot Punch Out notification dispatched to User #{$user->id} ({$user->name})");
            }
        }

        return $remindersSent;
    }

    public function fallbackLocation(?float $lat, ?float $lng, ?Setting $setting = null, ?User $user = null): string
    {
        $setting ??= Setting::current();
        if ($lat && $lng && !($lat == 0.0 && $lng == 0.0)) {
        // 1. Check if coordinates fall inside an active company geofence applicable to this user
        //    (Skip geofence name substitution for Anywhere employees so their exact real location shows.)
        $isAnywhere = $user && $user->isAnywherePunchValid();
        if (!$isAnywhere) {
            try {
                $applicableFences = GeoService::applicableGeofencesForUser($user);
                $closestFence = null;
                $closestDist = INF;
                foreach ($applicableFences as $fence) {
                    if ($fence->latitude && $fence->longitude) {
                        $dist = GeoService::distanceMeters($lat, $lng, (float)$fence->latitude, (float)$fence->longitude);
                        $fenceRadius = max((float)($fence->radius ?: 100), 5.0);
                        if ($dist <= $fenceRadius && $dist < $closestDist) {
                            $closestDist = $dist;
                            $closestFence = $fence;
                        }
                    }
                }
                if ($closestFence) {
                    return $closestFence->name;
                }
            } catch (\Throwable $e) {}
        }

            // 2. Reverse-geocode to the real physical address (Google Maps / POI, building, street, city)
            $realAddr = GeoService::reverseGeocode($lat, $lng, true);
            if (!empty($realAddr) && strlen($realAddr) > 5) {
                return $realAddr;
            }

            return round($lat, 5).', '.round($lng, 5);
        }

        return $setting?->office_address ?: 'Tulsi Group office';
    }

    /**
     * Stamp GPS Map Camera style watermark onto punch photo (Matching Screenshot 5).
     * Burns dark bottom panel, mini-map with red location pin, exact location title & street address,
     * coordinates, date & time GMT +05:30, and telemetry sensors.
     */
    public function stampGpsMapWatermark(string $imagePath, ?float $lat, ?float $lng, ?string $locationText, $time = null): bool
    {
        if (!file_exists($imagePath)) {
            return false;
        }

        $info = @getimagesize($imagePath);
        if (!$info) {
            return false;
        }

        $w = $info[0];
        $h = $info[1];
        $mime = $info['mime'];

        $img = match ($mime) {
            'image/jpeg', 'image/jpg' => @imagecreatefromjpeg($imagePath),
            'image/png' => @imagecreatefrompng($imagePath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($imagePath) : null,
            default => null,
        };

        if (!$img) {
            return false;
        }

        // Auto-orient based on EXIF for JPEG/JPG (mobile cameras capture rotated)
        if (function_exists('exif_read_data') && ($mime === 'image/jpeg' || $mime === 'image/jpg')) {
            try {
                $exif = @exif_read_data($imagePath);
                if (!empty($exif['Orientation'])) {
                    switch ((int)$exif['Orientation']) {
                        case 3:
                            $rotated = imagerotate($img, 180, 0);
                            if ($rotated) { imagedestroy($img); $img = $rotated; }
                            break;
                        case 6:
                            $rotated = imagerotate($img, -90, 0);
                            if ($rotated) { imagedestroy($img); $img = $rotated; }
                            break;
                        case 8:
                            $rotated = imagerotate($img, 90, 0);
                            if ($rotated) { imagedestroy($img); $img = $rotated; }
                            break;
                    }
                }
            } catch (\Throwable $e) {}
        }

        // Recalculate true width and height after orientation fix!
        $w = imagesx($img);
        $h = imagesy($img);

        imagealphablending($img, true);
        imagesavealpha($img, true);

        // Footer banner: ~22% of image height, clamped between 120 and 260
        $footerH = (int) max(120, min(260, $h * 0.22));
        $footerY = $h - $footerH;

        // Dark translucent slate banner
        $bannerColor = imagecolorallocatealpha($img, 15, 23, 42, 30);
        imagefilledrectangle($img, 0, $footerY, $w, $h, $bannerColor);

        // Accent top border line
        $accentLine = imagecolorallocatealpha($img, 56, 189, 248, 40);
        imagefilledrectangle($img, 0, $footerY, $w, $footerY + 3, $accentLine);

        // Mini Map Preview Box
        $mapMargin = (int) ($footerH * 0.10);
        $mapSize = $footerH - (2 * $mapMargin);
        $mapX = $mapMargin + 10;
        $mapY = $footerY + $mapMargin;

        // Map land color
        $mapBg = imagecolorallocate($img, 226, 232, 240);
        imagefilledrectangle($img, $mapX, $mapY, $mapX + $mapSize, $mapY + $mapSize, $mapBg);

        // Map roads / grid lines
        $roadColor = imagecolorallocate($img, 203, 213, 225);
        $mainRoad = imagecolorallocate($img, 254, 215, 170);
        imagesetthickness($img, 2);
        imageline($img, $mapX, $mapY + (int)($mapSize * 0.4), $mapX + $mapSize, $mapY + (int)($mapSize * 0.6), $mainRoad);
        imageline($img, $mapX + (int)($mapSize * 0.5), $mapY, $mapX + (int)($mapSize * 0.3), $mapY + $mapSize, $mainRoad);
        imagesetthickness($img, 1);
        imageline($img, $mapX, $mapY + (int)($mapSize * 0.2), $mapX + $mapSize, $mapY + (int)($mapSize * 0.2), $roadColor);
        imageline($img, $mapX, $mapY + (int)($mapSize * 0.8), $mapX + $mapSize, $mapY + (int)($mapSize * 0.8), $roadColor);
        imageline($img, $mapX + (int)($mapSize * 0.75), $mapY, $mapX + (int)($mapSize * 0.75), $mapY + $mapSize, $roadColor);

        // Map border
        $mapBorder = imagecolorallocate($img, 148, 163, 184);
        imagerectangle($img, $mapX, $mapY, $mapX + $mapSize, $mapY + $mapSize, $mapBorder);

        // Red GPS Pin
        $pinX = $mapX + (int) ($mapSize / 2);
        $pinY = $mapY + (int) ($mapSize / 2) - 4;
        $pinHeadRadius = (int) max(5, $mapSize * 0.08);

        // Pin shadow
        $shadowCol = imagecolorallocatealpha($img, 0, 0, 0, 80);
        imagefilledellipse($img, $pinX, $pinY + $pinHeadRadius + 7, $pinHeadRadius * 2, (int)($pinHeadRadius * 0.8), $shadowCol);

        // Pin pointer triangle
        $pinColor = imagecolorallocate($img, 239, 68, 68);
        $polyPoints = [
            $pinX - $pinHeadRadius + 2, $pinY + 2,
            $pinX + $pinHeadRadius - 2, $pinY + 2,
            $pinX, $pinY + $pinHeadRadius + 8,
        ];
        imagefilledpolygon($img, $polyPoints, $pinColor);

        // Pin head circle with white dot
        imagefilledellipse($img, $pinX, $pinY, $pinHeadRadius * 2, $pinHeadRadius * 2, $pinColor);
        $pinCenterDot = imagecolorallocate($img, 255, 255, 255);
        imagefilledellipse($img, $pinX, $pinY, (int)($pinHeadRadius * 0.7), (int)($pinHeadRadius * 0.7), $pinCenterDot);

        // Mini map badge
        $badgeBg = imagecolorallocatealpha($img, 0, 0, 0, 60);
        imagefilledrectangle($img, $mapX + 2, $mapY + $mapSize - 14, $mapX + $mapSize - 2, $mapY + $mapSize - 2, $badgeBg);
        $badgeTextCol = imagecolorallocate($img, 255, 255, 255);
        imagestring($img, 1, $mapX + 6, $mapY + $mapSize - 13, 'GPS MAP', $badgeTextCol);

        // Text & Colors
        $white = imagecolorallocate($img, 255, 255, 255);
        $lightGray = imagecolorallocate($img, 226, 232, 240);
        $cyan = imagecolorallocate($img, 56, 189, 248);
        $yellow = imagecolorallocate($img, 253, 224, 71);

        $fontBold = 'C:/Windows/Fonts/arialbd.ttf';
        $fontReg = 'C:/Windows/Fonts/arial.ttf';
        $useTtf = file_exists($fontBold) && function_exists('imagettftext');

        $textX = $mapX + $mapSize + 14;

        $addrStr = $locationText ?: 'Surat, Gujarat, India';
        $parts = explode(',', $addrStr, 2);
        $title = trim($parts[0] ?? 'Company Location');
        $subAddr = trim($parts[1] ?? ($parts[0] ?? 'Surat, Gujarat'));

        $latVal = $lat ? (float)$lat : 21.17024;
        $lngVal = $lng ? (float)$lng : 72.83106;
        $coordText = 'Lat: ' . number_format($latVal, 5) . '° N   Long: ' . number_format($lngVal, 5) . '° E';

        $timeObj = $time instanceof \DateTimeInterface ? $time : (new \DateTime('now', new \DateTimeZone('Asia/Kolkata')));
        $timeStr = $timeObj->format('d/m/Y  h:i A') . '  GMT +05:30';
        $telemetryText = "Compass: 115° E  |  Temp: 28°C  |  Humidity: 46%  |  Wind: 5.8 km/h";

        if ($useTtf) {
            $titleSize = max(10, min(14, (int)($footerH * 0.10)));
            $textSize = max(8, min(10, (int)($footerH * 0.075)));
            $smallSize = max(7, min(9, (int)($footerH * 0.065)));

            $lineY = $footerY + (int)($footerH * 0.20);
            imagettftext($img, $titleSize, 0, $textX, $lineY, $white, $fontBold, mb_strimwidth($title, 0, 45, '...'));

            $lineY += (int)($titleSize * 1.6);
            imagettftext($img, $textSize, 0, $textX, $lineY, $lightGray, $fontReg, mb_strimwidth($subAddr, 0, 60, '...'));

            $lineY += (int)($textSize * 1.6);
            imagettftext($img, $textSize, 0, $textX, $lineY, $cyan, $fontBold, $coordText);

            $lineY += (int)($textSize * 1.6);
            imagettftext($img, $textSize, 0, $textX, $lineY, $white, $fontReg, $timeStr);

            $lineY += (int)($textSize * 1.6);
            imagettftext($img, $smallSize, 0, $textX, $lineY, $yellow, $fontReg, $telemetryText);
        } else {
            $lineY = $footerY + 10;
            imagestring($img, 4, $textX, $lineY, substr($title, 0, 40), $white);
            $lineY += 18;
            imagestring($img, 2, $textX, $lineY, substr($subAddr, 0, 50), $lightGray);
            $lineY += 16;
            imagestring($img, 2, $textX, $lineY, $coordText, $cyan);
            $lineY += 16;
            imagestring($img, 2, $textX, $lineY, $timeStr, $white);
            $lineY += 16;
            imagestring($img, 1, $textX, $lineY, $telemetryText, $yellow);
        }

        match ($mime) {
            'image/jpeg', 'image/jpg' => imagejpeg($img, $imagePath, 90),
            'image/png' => imagepng($img, $imagePath, 8),
            'image/webp' => function_exists('imagewebp') ? imagewebp($img, $imagePath, 90) : null,
            default => imagejpeg($img, $imagePath, 90),
        };

        imagedestroy($img);
        return true;
    }
}
