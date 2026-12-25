<!doctype html>
<html lang="bn">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="base" content="{{ request()->getBasePath() }}">
<meta name="robots" content="noindex">
<meta name="theme-color" content="{{ $brand['colour'] }}">
<title>{{ $brand['title'] }}</title>
<link rel="icon" href="{{ $brand['pictures']['favicon'] ?? $brand['pictures']['icon'] ?? $brand['pictures']['mark'] }}">
@if ($touch = $brand['pictures']['app'] ?? $brand['pictures']['icon'])
<link rel="apple-touch-icon" href="{{ $touch }}">
@endif
<link rel="manifest" href="{{ request()->getBasePath() }}/app.webmanifest">
@foreach ($css as $file)
<link rel="stylesheet" href="{{ request()->getBasePath() }}/build/{{ $file }}">
@endforeach
{{-- The same as wear() in ui/src/lib/session.ts, so that the first moment has the brand too. --}}
<style id="brand">:root{--brand:{{ $brand['colour'] }};--accent:{{ $brand['accent'] }};--letters:{!! $brand['stack'] !!}}[data-theme=dark]{--brand:{{ $brand['colour_dark'] }};--accent:{{ $brand['accent_dark'] }}}</style>
<script type="module" src="{{ request()->getBasePath() }}/build/{{ $js }}"></script>
</head>
<body><div id="app"></div><noscript>এই অ্যাপ চালাতে ব্রাউজারের JavaScript চালু করুন।</noscript></body>
</html>
