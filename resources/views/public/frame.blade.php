@php($brand = \App\Services\Platform::face())
<!doctype html>
<html lang="bn">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>{{ $shop->name }}</title>
<style>
@font-face{font-family:'Anek Bangla';src:url('{{ request()->getBasePath() }}/build/fonts/anek-bangla-bengali-wght-normal.woff2') format('woff2');font-weight:100 800;unicode-range:U+0951-0952,U+0964-0965,U+0980-09FE,U+200C-200D,U+20B9,U+25CC}
@font-face{font-family:'Atkinson Hyperlegible Next';src:url('{{ request()->getBasePath() }}/build/fonts/atkinson-hyperlegible-next-latin-wght-normal.woff2') format('woff2');font-weight:200 800}
:root{--ink:#14211F;--soft:#4F5F5C;--line:#CBD5D2;--paper:#fff;--ground:#EEF2F1;--main:{{ $brand['colour'] }}}
*{box-sizing:border-box}body{margin:0;background:var(--ground);color:var(--ink);font:18px/1.5 'Atkinson Hyperlegible Next','Anek Bangla',sans-serif}
main{max-width:620px;margin:0 auto;background:var(--paper);min-height:100vh;padding:20px 18px 40px}h1{font-size:24px;line-height:1.3;margin:0}p{margin:0 0 10px}.soft{color:var(--soft);font-size:15px}
table{width:100%;border-collapse:collapse;margin:16px 0}th{font-size:15px;font-weight:500;color:var(--soft);text-align:left}td,th{border-bottom:1px solid var(--line);padding:9px 6px 9px 0;vertical-align:top}.r{text-align:right;padding-right:0;white-space:nowrap}
.total{font-size:40px;font-weight:600;line-height:1.1}label{display:block;margin:14px 0 4px;font-weight:500}input,textarea{width:100%;min-height:48px;font:inherit;color:inherit;border:1px solid #74847F;border-radius:4px;padding:10px 12px;background:#fff}input[type=file]{padding:9px}
button{min-height:52px;width:100%;margin-top:18px;border:0;border-radius:4px;background:var(--main);color:#fff;font:600 18px/1.3 inherit;font-family:inherit;cursor:pointer}:focus-visible{outline:3px solid var(--main);outline-offset:2px}hr{border:0;border-top:1px solid var(--line);margin:18px 0}a{color:var(--main)}
</style></head>
<body><main>
<header><h1>{{ $shop->name }}</h1><p class="soft">{{ $identity['address'] ?? '' }}@isset($identity['phone'])<br>ফোন <a href="tel:{{ $identity['phone'] }}">{{ $identity['phone'] }}</a>@endisset @isset($identity['licence'])<br>ড্রাগ লাইসেন্স {{ $identity['licence'] }}@endisset</p></header>
@yield('body')
</main></body>
</html>
