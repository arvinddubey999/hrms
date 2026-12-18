<?php

namespace App\Services;

use App\Models\User;

class PayrollService
{
    public function compute(User $user, int $year, int $month): array
    {
        $daysInMonth = \Carbon\Carbon::createFromDate($year, $month, 1)->daysInMonth;
        $summary = app(AttendanceService::class)->monthSummary($user, $year, $month);
        
        $daily = $user->dailyRate($daysInMonth);
        
        $presentDays = $summary['present'] ?? 0;
        $weekOffDays = $summary['weekOff'] ?? 0;
        $holidayDays = $summary['holiday'] ?? 0;
        $leaveDays   = $summary['leave'] ?? 0;
        $halfDays    = $summary['half'] ?? 0;
        $doubleDutyDays = $summary['doubleDuty'] ?? 0;

        // WOP & HOP applicability checked from Employee Master
        $wopCount = $summary['wop'] ?? 0;
        $hopCount = $summary['holidayPresent'] ?? ($summary['hop'] ?? 0);

        // Extra day salary only if employee has WOP / HOP applicable flag checked in Master
        $extraWop = (!empty($user->wop_applicable)) ? $wopCount : 0;
        $extraHop = (!empty($user->hop_applicable)) ? $hopCount : 0;

        $totalWorkedUnits = $presentDays + $halfDays + $doubleDutyDays + $wopCount + $hopCount;
        if ($totalWorkedUnits <= 0) {
            $payableDays = 0;
            $basic = 0.0;
        } elseif ($user->pay_type === 'daily') {
            // Daily Basis from Employee Master: include qualified Week Offs, Holidays, and applicable extra WOP/HOP days
            $daily = (float) $user->salary;
            $payableDays = max(0, $presentDays + ($halfDays * 0.5) + ($doubleDutyDays * 2.0) + $weekOffDays + $holidayDays + $extraWop + $extraHop);
            $hopBonus = 0;
            $basic = round($daily * $payableDays, 2);
        } elseif ($user->pay_type === 'hourly') {
            $daily = (float) $user->salary * 8;
            $payableDays = max(0, $presentDays + ($halfDays * 0.5) + ($doubleDutyDays * 2.0) + $wopCount + $hopCount + $extraWop + $extraHop);
            $hopBonus = 0;
            $basic = round($daily * $payableDays, 2);
        } else {
            $daily = $user->dailyRate($daysInMonth);
            $basis = $user->company?->salary_calculation_days ?? \App\Models\Setting::current()->salary_day_basis ?? '30';
            if ($basis === '26') {
                $payableDays = max(0, $presentDays + ($halfDays * 0.5) + ($doubleDutyDays * 2.0) + $extraWop + $extraHop);
                $hopBonus = 0;
                $basic = round($daily * $payableDays, 2);
            } else {
                $payableDays = max(0, $presentDays + ($halfDays * 0.5) + ($doubleDutyDays * 2.0) + $weekOffDays + $holidayDays + $extraWop + $extraHop);
                $hopBonus = 0;
                $basic = round($daily * $payableDays, 2);
            }
        }
        
        if ($totalWorkedUnits <= 0) {
            $advances = collect();
            $incentives = collect();
            $advanceTotal = 0.0;
            $incentiveTotal = 0.0;
            $gross = 0.0;
            $employeeEsi = 0.0;
            $employerEsi = 0.0;
            $employeePf = 0.0;
            $employerPf = 0.0;
            $totalDeductions = 0.0;
            $net = 0.0;
        } else {
            $advances = $user->advances()
                ->whereYear('paid_on', $year)
                ->whereMonth('paid_on', $month)
                ->get();
                
            $incentives = $user->incentives()
                ->whereYear('paid_on', $year)
                ->whereMonth('paid_on', $month)
                ->get();
                
            $advanceTotal = (float) $advances->sum('amount');
            $incentiveTotal = (float) $incentives->sum('amount');
            $gross = round($basic + $incentiveTotal, 2);

            // Statutory Calculations as per Govt Rules:
            // 1. ESI (Employee: 0.75%, Employer: 3.25% - Applicable if Gross <= Rs. 21,000)
            $employeeEsi = 0.00;
            $employerEsi = 0.00;
            if ($user->esi_applicable && $user->salary <= 21000) {
                $employeeEsi = round($gross * 0.0075, 2);
                $employerEsi = round($gross * 0.0325, 2);
            }

            // 2. PF (Employee: 12% capped at Rs. 15,000 basic = max 1800, Employer: 12%)
            $employeePf = 0.00;
            $employerPf = 0.00;
            if (!empty($user->pf_number) || !empty($user->uan)) {
                $pfBasicCap = min($basic, 15000);
                $employeePf = round($pfBasicCap * 0.12, 2);
                $employerPf = round($pfBasicCap * 0.12, 2);
            }

            $totalDeductions = round($advanceTotal + $employeeEsi + $employeePf, 2);
            $net = max(0, round($gross - $totalDeductions, 2));
        }

        if ($user->pay_type === 'daily' || $user->pay_type === 'hourly') {
            $remarksNote = sprintf(
                "Month: %02d/%d (%d days). Daily Rate: Rs. %.2f/day (Daily Basis from Master). Present: %d, Half: %d, Double Duty: %d. Payable Units: %.1f. Basic: Rs. %.2f.",
                $month, $year, $daysInMonth, $daily, $presentDays, $halfDays, $doubleDutyDays, $payableDays, $basic
            );
        } else {
            $basis = $user->company?->salary_calculation_days ?? \App\Models\Setting::current()->salary_day_basis ?? '30';
            $remarksNote = sprintf(
                "Month: %02d/%d (%d days). Daily Rate: Rs. %.2f/day (Rule: %s days). Present: %d, Half: %d, Double Duty: %d. Payable Units: %.1f. Basic: Rs. %.2f.",
                $month, $year, $daysInMonth, $daily, $basis, $presentDays, $halfDays, $doubleDutyDays, $payableDays, $basic
            );
        }

        return [
            'summary' => $summary,
            'daily' => $daily,
            'days_in_month' => $daysInMonth,
            'payable_days' => $payableDays,
            'half_days' => $halfDays,
            'double_duty_days' => $doubleDutyDays,
            'basic' => $basic,
            'advances' => $advances,
            'incentives' => $incentives,
            'advance_total' => $advanceTotal,
            'incentive_total' => $incentiveTotal,
            'employee_esi' => $employeeEsi,
            'employer_esi' => $employerEsi,
            'employee_pf' => $employeePf,
            'employer_pf' => $employerPf,
            'total_deductions' => $totalDeductions,
            'gross' => $gross,
            'net' => $net,
            'remarks' => $remarksNote,
            'year' => $year,
            'month' => $month,
        ];
    }

    public static function inWords(float $amount): string
    {
        $rupees = (int) floor($amount);
        $paise = (int) round(($amount - $rupees) * 100);
        $words = self::numberToWords($rupees).' Rupees';
        if ($paise > 0) {
            $words .= ' and '.self::numberToWords($paise).' Paise';
        }

        return $words.' Only';
    }

    private static function numberToWords(int $number): string
    {
        if ($number === 0) {
            return 'Zero';
        }
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

        $convert = function (int $n) use (&$convert, $ones, $tens): string {
            if ($n < 20) {
                return $ones[$n];
            }
            if ($n < 100) {
                return trim($tens[intdiv($n, 10)].' '.$ones[$n % 10]);
            }
            if ($n < 1000) {
                return trim($ones[intdiv($n, 100)].' Hundred '.$convert($n % 100));
            }
            if ($n < 100000) {
                return trim($convert(intdiv($n, 1000)).' Thousand '.$convert($n % 1000));
            }
            if ($n < 10000000) {
                return trim($convert(intdiv($n, 100000)).' Lakh '.$convert($n % 100000));
            }

            return trim($convert(intdiv($n, 10000000)).' Crore '.$convert($n % 10000000));
        };

        return trim($convert($number));
    }
}
