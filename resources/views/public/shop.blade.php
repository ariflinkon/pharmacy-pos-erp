@extends('public.frame')
@section('body')
<p class="soft">ড্রাগ লাইসেন্স {{ $licence }}</p><hr>
<form method="post" enctype="multipart/form-data" action="{{ url('o/'.$slug) }}">
<p>যা লাগবে লিখুন বা প্রেসক্রিপশনের ছবি দিন। দোকান দেখে দাম জানাবে, আপনি রাজি হলে তবেই অর্ডার হবে।</p>
<label for="n">আপনার নাম</label><input id="n" name="name" maxlength="100" autocomplete="name" required>
<label for="t">ফোন নম্বর</label><input id="t" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" required>
<label for="a">ঠিকানা <span class="soft">(ডেলিভারি চাইলে)</span></label><input id="a" name="address" maxlength="300" autocomplete="street-address">
<label for="l">কী কী লাগবে</label><textarea id="l" name="list" rows="5" maxlength="2000"></textarea>
<label for="p">প্রেসক্রিপশনের ছবি</label><input id="p" type="file" name="photo" accept="image/jpeg,image/png,image/webp">
<button>দোকানে পাঠান</button></form>
<p class="soft" style="margin-top:14px">যে ওষুধে প্রেসক্রিপশন লাগে, তা আসল প্রেসক্রিপশন দেখে দেওয়া হয়। নাম, ফোন ও ছবি তালাবদ্ধ থাকে এবং শুধু এই দোকান দেখে।</p>
@endsection
