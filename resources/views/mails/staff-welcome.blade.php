<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>Welcome to {{ config('app.name') }}</title></head>
<body style="font-family:Arial,Helvetica,sans-serif;color:#1E293B;">
    <h1 style="font-size:20px;">Welcome, {{ $user['name'] }}</h1>
    <p>Your {{ config('app.name') }} account is ready.</p>
    <table cellpadding="6">
        <tr><td>Username</td><td><strong>{{ $user['username'] }}</strong></td></tr>
        <tr><td>Temporary password</td><td><strong>{{ $password }}</strong></td></tr>
        <tr><td>Role</td><td>{{ $role }}</td></tr>
    </table>
    <p>You must change this password the first time you sign in. Do not share this email.</p>
    <p><a href="{{ $login_url }}">Sign in</a></p>
    <p style="font-size:12px;color:#64748B;">Created by {{ $created_by }}</p>
</body>
</html>
