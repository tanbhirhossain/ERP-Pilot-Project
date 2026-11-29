{{-- Friendly 403: no <script> tags at all, so the CSP script-src (no
     'unsafe-inline') has nothing to block, and no debug stack leaks to staff.
     Inline <style> is fine — style-src explicitly allows 'unsafe-inline'. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>403 — {{ config('app.name', 'ERP Pilot') }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center;
               background: #f8fafc; color: #0f172a;
               font-family: ui-sans-serif, system-ui, 'Segoe UI', Roboto, sans-serif; }
        .card { max-width: 26rem; text-align: center; padding: 2.5rem 2rem;
                background: #fff; border: 1px solid #e2e8f0; border-radius: 1rem;
                box-shadow: 0 10px 30px rgba(15, 23, 42, .06); }
        .code { font-size: 3rem; font-weight: 800; color: #be123c; margin: 0; }
        h1 { font-size: 1.125rem; margin: .5rem 0; }
        p { font-size: .875rem; color: #64748b; margin: 0 0 1.5rem; }
        a { display: inline-block; font-size: .875rem; font-weight: 600; text-decoration: none;
            color: #fff; background: #be123c; padding: .625rem 1.25rem; border-radius: .625rem; }
        a.ghost { color: #334155; background: #f1f5f9; margin-left: .5rem; }
    </style>
</head>
<body>
    <div class="card">
        <p class="code">403</p>
        <h1>You don&rsquo;t have access to this page</h1>
        <p>Your role isn&rsquo;t allowed to see this area. If you need it for your work, ask your administrator to grant access.</p>
        <a href="{{ url()->previous() === url()->current() ? '/' : url()->previous() }}">Go back</a>
        <a class="ghost" href="/">Dashboard</a>
    </div>
</body>
</html>
