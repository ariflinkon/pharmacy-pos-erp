<!doctype html>
<html lang="bn">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="base" content="{{ request()->getBasePath() }}">
<meta name="robots" content="noindex">
<meta name="theme-color" content="{{ $brand['colour'] }}">
<title>{{ $brand['name'] }}</title>
@if ($brand['pictures']['favicon'] ?? $brand['pictures']['icon'])
<link rel="icon" href="{{ $brand['pictures']['favicon'] ?? $brand['pictures']['icon'] }}">
@else
<link rel="icon" href="{{ request()->getBasePath() }}/icon.svg">
@endif
<link rel="manifest" href="{{ request()->getBasePath() }}/app.webmanifest">
@foreach ($css as $file)
<link rel="stylesheet" href="{{ request()->getBasePath() }}/build/{{ $file }}">
@endforeach
<script type="module" src="{{ request()->getBasePath() }}/build/{{ $js }}"></script>
</head>
<body><div id="app"></div><noscript>এই অ্যাপ চালাতে ব্রাউজারের JavaScript চালু করুন।</noscript></body>
</html>
