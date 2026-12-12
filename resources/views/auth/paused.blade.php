<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Company paused · Pilot Business Suite</title>
    <link rel="stylesheet" href="{{ asset('assets/pilot.css') }}?v=18">
    <link rel="stylesheet" href="{{ asset('assets/design.css') }}?v=7">
</head>
<body>
<div class="login">
    <div class="card stack">
        <h1>{{ $company['name'] }} is paused</h1>
        <p class="muted">This company has been paused by the administrator, so its office and chats are closed for now. Ask your administrator to turn it back on.</p>
        <a class="btn" href="{{ url('/login') }}">Go to sign in</a>
    </div>
</div>
</body>
</html>
