@extends('public.frame')
@use('App\Services\Say')
@section('body')
<hr><p>অর্ডার <strong>{{ $order->no }}</strong>, {{ $supplier }}<br><span class="soft">{{ Say::time($order->created_at) }}</span></p>
<table><thead><tr><th>ওষুধ</th><th class="r">পরিমাণ</th></tr></thead><tbody>
@foreach ($lines as $l)
<tr><td>{{ $l->name }} {{ $l->strength }}</td><td class="r">{{ Say::bn($l->packs) }} প্যাক<br><span class="soft">প্রতি প্যাকে {{ Say::bn($l->per_pack) }}</span></td></tr>
@endforeach
</tbody></table>
@endsection
