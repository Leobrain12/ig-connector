<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title', 'Instagram Direct') — коннектор для Битрикс24</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 24px; background: #f5f7f8; color: #333; font: 14px/1.5 -apple-system, "Segoe UI", Roboto, Arial, sans-serif; }
        main { max-width: 640px; margin: 0 auto; }
        h1 { margin: 0 0 16px; font-size: 20px; font-weight: 600; }
        h2 { margin: 0 0 8px; font-size: 15px; font-weight: 600; }
        p { margin: 0 0 12px; }
        .card { margin-bottom: 16px; padding: 20px; background: #fff; border: 1px solid #e3e7ea; border-radius: 10px; }
        .muted { color: #80868e; font-size: 13px; }
        .notice { padding: 12px 14px; border-radius: 8px; background: #fff8e1; border: 1px solid #f2d98b; }
        .notice.error { background: #fdecea; border-color: #f3b3ad; }
        .notice.success { background: #e9f7ec; border-color: #a9dbb4; }
        .row { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
        .button { display: inline-block; padding: 9px 18px; border: 0; border-radius: 6px; background: #2fc6f6; color: #fff; font: inherit; font-weight: 600; text-decoration: none; cursor: pointer; }
        .button.secondary { background: #eef2f4; color: #525c69; }
        .button.danger { background: #fff; color: #d0342c; border: 1px solid #f3b3ad; }
        input[type="number"] { width: 120px; padding: 8px 10px; border: 1px solid #c6cdd3; border-radius: 6px; font: inherit; }
        label { display: block; margin-bottom: 6px; font-weight: 600; }
        ul, ol { margin: 0 0 12px; padding-left: 20px; }
        code { padding: 1px 5px; border-radius: 4px; background: #eef2f4; }
    </style>
    @stack('head')
</head>
<body>
    <main>
        @yield('content')
    </main>
</body>
</html>
