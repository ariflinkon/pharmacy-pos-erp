@extends('public.frame')
@use('App\Services\Say')
@section('body')
<hr><p>{{ $name }}, আপনার অর্ডার</p>
@if ($state === 'new')<p><strong>দোকানে পৌঁছেছে।</strong> দাম ঠিক হলে এই পেজেই দেখা যাবে। পেজটি রেখে দিন, একটু পরে আবার খুলুন।</p>
@elseif ($state === 'refused')<p><strong>এই অর্ডার নেওয়া গেল না।</strong></p>@if ($answer)<p>{{ $answer }}</p>@endif
@else<p class="soft">মোট দাম</p><p class="total">{{ Say::taka($price) }}</p>@if ($answer)<p>{{ $answer }}</p>@endif
@if ($state === 'priced')<form method="post" action="{{ url('o/f/'.$token) }}"><button>এই দামে রাজি</button></form>@else<p><strong>আপনি রাজি হয়েছেন।</strong> দোকান ওষুধ গুছিয়ে যোগাযোগ করবে।</p>@endif
@endif
@endsection
