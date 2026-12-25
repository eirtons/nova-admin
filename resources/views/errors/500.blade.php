{{--
    包内默认 500 零依赖兜底模板（不继承布局、不查库、不投广告、不读配置），
    防止数据库故障时渲染错误页引发二次异常导致白屏。
    宿主提供 resources/views/errors/500.blade.php 时按 Laravel 默认规则优先使用宿主模板。
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Service Unavailable</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
               font-family: system-ui, -apple-system, "Segoe UI", sans-serif; color: #171717; background: #fff; }
        .box { max-width: 32rem; padding: 0 1.5rem; }
        .code { font-size: .875rem; font-weight: 500; color: #a3a3a3; margin: 0; }
        h1 { font-size: 1.5rem; line-height: 1.25; margin: .5rem 0 0; }
        p { font-size: 1rem; line-height: 1.75; color: #525252; margin: 1rem 0 0; }
        a { display: inline-block; margin-top: 1.5rem; padding: .5rem 1rem; border-radius: .375rem;
            background: #171717; color: #fff; font-size: .875rem; font-weight: 500; text-decoration: none; }
        a:hover { background: #404040; }
    </style>
</head>
<body>
    <div class="box">
        <p class="code">500</p>
        <h1>Service unavailable</h1>
        <p>Something went wrong on our end. Please try again later.</p>
        <a href="{{ url('/') }}">Back to home</a>
    </div>
</body>
</html>
