@if(isset($chapters['feature']))
@php($feature=$chapters['feature'])
<section class="campaignFeature">
@include('picture',['photo'=>$feature['still'],'sizes'=>'100vw'])
<div><span class="micro">{{ $feature['caption'] }}</span><h2>{{ $feature['title'] }}</h2>
@foreach($feature['items'] as $piece)
<a class="link" data-quick href="{{ $piece['url'] }}">{{ $piece['name'] }} ↗</a>
@endforeach</div>
</section>
@endif
@foreach($chapters['looks'] as $group)
@include('look',['group'=>$group])
@endforeach
