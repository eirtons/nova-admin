{{-- 包内默认 410 Gone 零广告兜底模板；宿主提供 resources/views/errors/410.blade.php 时自动优先使用宿主模板。 --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, follow">
    <title>410 Content Removed - {{ site_config('site_name', config('app.name')) }}</title>
    {!! site_ad_head('global_head') !!}
    <style>
        body { margin: 0; font-family: system-ui, -apple-system, sans-serif; line-height: 1.65; color: #1f2328; background: #fafafa; }
        .np-shell { max-width: 64ch; margin: 0 auto; padding: 64px 20px; }
        .np-code { font-size: 0.85rem; font-weight: 600; letter-spacing: 0.08em; text-transform: uppercase; color: #b91c1c; }
        h1 { font-size: 1.9rem; line-height: 1.25; margin: 10px 0 14px; }
        p { margin: 0 0 1.5em; color: #57606a; }
        .np-btn { display: inline-block; padding: 10px 18px; border-radius: 6px; background: #1f2328; color: #fff; text-decoration: none; font-size: 0.92rem; }
        .np-btn:hover { background: #374151; }
    </style>
</head>
<body>
    <main class="np-shell">
        <div class="np-code">Error 410</div>
        <h1>This Page Has Been Removed</h1>
        <p>The page you requested is permanently no longer available on {{ site_config('site_name', config('app.name')) }}.</p>
        <a class="np-btn" href="{{ url('/') }}">Return Home</a>
    </main>
</body>
</html>
