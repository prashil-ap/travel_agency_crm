<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Subscription inactive · {{ $tenant->name }}</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #f8fafc; color: #0f172a; display: grid; place-items: center; min-height: 100vh; margin: 0; }
        .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 2rem; max-width: 28rem; text-align: center; }
        h1 { font-size: 1.25rem; margin: 0 0 .75rem; }
        p { color: #475569; line-height: 1.5; }
        form button { margin-top: 1rem; background: #0f172a; color: #fff; border: 0; border-radius: 8px; padding: .6rem 1.2rem; cursor: pointer; }
    </style>
</head>
<body>
<main class="card" role="main">
    <h1>{{ $tenant->name }}: subscription {{ $subscription ? strtolower($subscription->status->label()) : 'not found' }}</h1>
    <p>
        Access to this workspace is paused because the subscription is not active.
        Your data is safe and will be available again once the subscription is renewed.
        Please contact your platform administrator.
    </p>
    <form method="POST" action="{{ route('filament.app.auth.logout') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
</body>
</html>
