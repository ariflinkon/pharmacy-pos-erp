@extends('public.frame', ['identity' => []])
@use('App\Services\Say')
@section('body')
<hr>
@if ($sent)<p role="status"><strong>{{ Say::bn($sent) }}টি ছবি কাউন্টারে পৌঁছেছে।</strong> আর না থাকলে এই পেজ বন্ধ করুন।</p>@endif
<form method="post" enctype="multipart/form-data" action="{{ url('l/'.$token) }}">
<label for="p">{{ $sent ? 'আরেক পাতার ছবি' : 'প্রেসক্রিপশনের ছবি তুলুন' }}</label><input id="p" type="file" name="photo" accept="image/jpeg,image/png,image/webp" capture="environment" required>
<button>কাউন্টারে পাঠান</button></form>
<p class="soft" style="margin-top:14px">ছবি তালাবদ্ধ হয়ে শুধু এই দোকানে থাকে। পুরো পাতা, আলো ভালো রেখে তুলুন।</p>
@endsection
