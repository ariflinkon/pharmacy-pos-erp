@foreach (['font_en' => 'U+0000-00FF,U+2010-2027,U+2212', 'font_bn' => 'U+0951-0952,U+0964-0965,U+0980-09FE,U+200C-200D,U+20B9,U+25CC'] as $key => $range)
@php([, $family, $file] = \App\Services\Platform::FONTS[$key][$brand[$key]])
@font-face{font-family:'{!! $family !!}';src:url('{{ request()->getBasePath() }}/build/fonts/{{ $file }}-wght-normal.woff2') format('woff2');font-weight:100 900;unicode-range:{{ $range }}}
@endforeach
