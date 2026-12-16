<section class="editLook" @isset($anchor)id="{{ $anchor }}"@endisset>
<div class="micro">Shop the look</div><h2>{{ $group['name'] }}</h2>
<div class="editLinks">
@foreach($group['items'] as $piece)
<a data-quick href="{{ $piece['url'] }}">@include('picture',['photo'=>$piece['gallery'][0],'sizes'=>'(max-width:720px) 41vw, 20vw'])
<div class="cap"><b>{{ $piece['name'] }}</b><span>↗</span></div>
<span>{{ $piece['display'] }} {{ $piece['available']?'':($piece['unknown']?' · Unconfirmed':' · Sold out') }}</span></a>
@endforeach
</div>
</section>
