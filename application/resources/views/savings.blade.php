@if($offers && array_filter(array_column($offers,'campaign')))
@php($benefits = array_map(fn($v) => $v['discount'] + $v['delivery'], $offers))
@php($sets = array_map(fn($v) => json_encode($v['campaigns'] ?? [$v['campaign']]), $offers))
<div class="sumRow"><span>Offer savings</span><span>{{ $range(min($benefits),max($benefits)) }}</span></div>
@if(count(array_unique($sets)) > 1)
<p class="note">Your best offer depends on the delivery area.</p>
@elseif($offers[0]['delivery'])
<p class="note">Delivery savings are included in the total.</p>
@else
<div class="sumRow"><span>After discount</span><span>{{ $money($offers[0]['net']) }}</span></div>
@endif
@if($pending)<p class="note">Limited offers are secured at confirmation, subject to availability.</p>@endif
@endif
