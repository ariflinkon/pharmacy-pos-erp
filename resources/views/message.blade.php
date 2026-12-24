@php($brand = \App\Services\Platform::face())
<!doctype html>
<html lang="bn">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>{{ $brand['name'] }}</title>
<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#EEF2F1;color:#14211F;font:18px/1.5 'Anek Bangla','Noto Sans Bengali',sans-serif}main{background:#fff;border:1px solid #CBD5D2;border-radius:4px;padding:28px;max-width:460px;margin:16px}p{margin:0 0 10px}.en{color:#4F5F5C;font-size:15px}a{color:{{ $brand['colour'] }}}</style></head>
<body><main><p><strong>{{ $brand['name'] }}</strong></p><p>{{ $bn }}</p><p class="en" lang="en">{{ $en }}</p>@isset($link)<p><a href="{{ $link }}">{{ $label ?? $link }}</a></p>@endisset</main></body>
</html>
