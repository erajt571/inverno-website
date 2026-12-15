@php($hasSaving = $offers && array_filter($offers, static fn($v) => !empty($v['campaign']) || ($v['discount'] ?? 0) > 0 || ($v['delivery'] ?? 0) > 0))
@if($hasSaving)
@php($benefits = array_map(static fn($v) => ($v['discount'] ?? 0) + ($v['delivery'] ?? 0), $offers))
@php($sets = array_map(static fn($v) => json_encode($v['campaigns'] ?? [$v['campaign'] ?? null]), $offers))
@php($sameSet = count(array_unique($sets)) <= 1)
@if($sameSet && !empty($offers[0]['offers']))
@foreach($offers[0]['offers'] as $applied)
<div class="sumRow offerRow"><span>{{ $applied['label'].(($applied['repetitions'] ?? 1) > 1 ? ' · '.$applied['repetitions'].'×' : '') }}</span><span>−{{ $money($applied['discount']) }}</span></div>
@endforeach
@endif
<div class="sumRow"><span>Offer savings</span><span>{{ $range(min($benefits),max($benefits)) }}</span></div>
@if(!$sameSet)
<p class="note">Your best offer depends on the delivery area.</p>
@else
@if(($offers[0]['discount'] ?? 0) > 0)
<div class="sumRow"><span>Pieces after discount</span><span>{{ $money($offers[0]['net']) }}</span></div>
@endif
@if(($offers[0]['delivery'] ?? 0) > 0)
<p class="note">Delivery savings of {{ $money($offers[0]['delivery']) }} are included below.</p>
@endif
@endif
@if($pending)<p class="note">Limited offers are secured at confirmation, subject to availability.</p>@endif
@endif
