<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ \App\Models\Setting::current()->company_name ?: 'Tulsi Group' }} - Login</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body>
@php
    $setting = \App\Models\Setting::current();
    $companyName = ($setting && !empty($setting->company_name)) ? $setting->company_name : 'Tulsi Group';
    $logoUrl = ($setting && !empty($setting->company_logo))
        ? asset('storage/' . $setting->company_logo)
        : asset('images/tulsi_logo.png');
@endphp
<div class="login-wrap">
    <form class="login-card" method="post" action="{{ route('login') }}">
        @csrf
        <div class="brand" style="color:#111;margin-bottom:10px;display:flex;align-items:center;gap:12px">
            <img src="{{ $logoUrl }}" alt="{{ $companyName }} Logo" style="height:40px;width:auto;max-width:56px;object-fit:contain;border-radius:8px;">
            <span>{{ $companyName }}</span>
        </div>
        <p class="muted">Admin panel for attendance, payroll and tasks</p>
        @if($errors->any())<div class="flash" style="background:#fee2e2;color:#991b1b">{{ $errors->first() }}</div>@endif
        <label>Employee Code, Phone or Email</label>
        <input name="login" value="{{ old('login') }}" placeholder="Enter Employee Code, Phone or Email" required autocomplete="username">
        <label>Password</label>
        <input type="password" name="password" required autocomplete="current-password">
        <button class="btn" style="width:100%;margin-top:16px">Sign in</button>
        <p class="muted" style="margin-top:14px">Login using Employee Code (e.g. RI0001), Phone Number, or Email Address with your password.</p>
    </form>
</div>
</body>
</html>
