<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Location Timeline Report - {{ $companyName }}</title>
    <style>
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f8fafc; color: #111827; margin: 0; padding: 20px; font-size: 12px; }
        .no-print { margin-bottom: 16px; display: flex; justify-content: space-between; align-items: center; background: #fff; padding: 12px 18px; border-radius: 10px; border: 1px solid #e2e8f0; }
        .report-header { text-align: center; background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 16px; margin-bottom: 18px; }
        .report-header h1 { margin: 0 0 4px; font-size: 18px; font-weight: 800; text-transform: uppercase; color: #0f172a; }
        .report-header h2 { margin: 0 0 4px; font-size: 14px; font-weight: 700; color: #1e293b; }
        .report-header .period { font-size: 12px; color: #475569; font-weight: 600; }
        .emp-section { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; margin-bottom: 20px; overflow: hidden; page-break-inside: avoid; }
        .emp-title { background: #f1f5f9; padding: 10px 14px; font-weight: 700; font-size: 13px; color: #0f172a; border-bottom: 1px solid #cbd5e1; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #d4d4d4; padding: 7px 10px; font-size: 11.5px; }
        th { background: #ffffff; color: #000000; font-weight: 700; text-align: center; border-color: #000000; }
        td.text-center { text-align: center; }
        a.map-link { color: #0563c1; font-weight: 600; text-decoration: underline; }
        @media print {
            body { padding: 0; background: #fff; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>
    <div class="no-print">
        <a href="{{ route('reports.index') }}" style="color:#2563eb;text-decoration:none;font-weight:700">&larr; Back to Reports</a>
        <button onclick="window.print()" style="background:#0f172a;color:#fff;border:0;padding:8px 16px;border-radius:6px;font-weight:700;cursor:pointer">Print / Save PDF</button>
    </div>

    <div class="report-header">
        <h1>{{ strtoupper($companyName) }}</h1>
        <h2>Location Timeline Report</h2>
        <div class="period">Period: From {{ $from->format('d M Y') }} To {{ $to->format('d M Y') }}</div>
    </div>

    @foreach($sections as $section)
        <div class="emp-section">
            <div class="emp-title">Location Timeline Report - {{ strtoupper($section['employee']->displayName()) }}</div>
            <table>
                <thead>
                    <tr>
                        <th style="text-align:left;width:40%">Address</th>
                        <th>Time</th>
                        <th>Journey Status</th>
                        <th>Points</th>
                        <th>Accuracy</th>
                        <th>Battery</th>
                        <th>View Map</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($section['pings'] as $ping)
                        @php
                            $accuracyVal = ($ping->accuracy !== null && is_numeric($ping->accuracy)) ? round($ping->accuracy, 2) : 5;
                            $batteryVal = ($ping->battery !== null) ? $ping->battery . '%' : '--';
                            $statusVal = $ping->journey_status ?: 'Transit';
                            $timeText = ($from->toDateString() !== $to->toDateString() && $ping->pinged_at)
                                ? $ping->pinged_at->format('d M Y') . ' ' . $ping->formatted_time
                                : $ping->formatted_time;
                            $mapUrl = "https://www.google.com/maps/place/{$ping->lat},{$ping->lng}";
                        @endphp
                        <tr>
                            <td>{{ $ping->address ?: 'Unknown Location' }}</td>
                            <td class="text-center">{{ $timeText }}</td>
                            <td class="text-center">{{ $statusVal }}</td>
                            <td class="text-center">{{ $ping->points ?: 1 }}</td>
                            <td class="text-center">{{ $accuracyVal }}</td>
                            <td class="text-center">{{ $batteryVal }}</td>
                            <td class="text-center"><a class="map-link" href="{{ $mapUrl }}" target="_blank">View Map</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center" style="color:#64748b;padding:18px">
                                No location records found for {{ $section['employee']->displayName() }} during From {{ $from->format('d M Y') }} To {{ $to->format('d M Y') }}.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endforeach
</body>
</html>
