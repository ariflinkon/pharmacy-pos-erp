@extends('public.frame')
@use('App\Services\Say')
@section('body')
<hr><p>মেমো <strong>{{ $bill->memo_no }}</strong><br><span class="soft">{{ Say::time($bill->at) }}</span>@if ($bill->state === 'void')<br><strong>এই মেমো বাতিল হয়েছে।</strong>@endif</p>
<table><thead><tr><th>ওষুধ</th><th class="r">পরিমাণ</th><th class="r">টাকা</th></tr></thead><tbody>
@foreach ($lines as $l)
<tr><td>{{ $l['name'] }}<br><span class="soft">ব্যাচ {{ $l['batch'] }}@if ($l['exp']), মেয়াদ {{ Say::month($l['exp']) }}@endif</span>@if ($l['back'])<br><span class="soft">{{ Say::bn($l['back']) }}টি ফেরত</span>@endif</td><td class="r">{{ Say::bn($l['qty']) }}</td><td class="r">{{ Say::taka($l['net']) }}</td></tr>
@endforeach
</tbody></table>
@if ($bill->line_discount + $bill->bill_discount > 0)<p>ছাড় {{ Say::taka($bill->line_discount + $bill->bill_discount) }}</p>@endif
<p class="soft">মোট</p><p class="total">{{ Say::taka($bill->total) }}</p>
@if ($bill->refunded)<p>ফেরত দেওয়া হয়েছে {{ Say::taka($bill->refunded) }}</p>@endif
<hr><p class="soft">এই লিংক ৩০ দিন পর বন্ধ হয়ে যাবে। দরকার হলে মেমোটি প্রিন্ট বা সংরক্ষণ করে রাখুন। ওষুধ ও মেয়াদ মিলিয়ে নিন। {{ $identity['foot'] ?? '' }}</p>
@endsection
