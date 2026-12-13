<article class="productSpread" data-piece-page data-colour="{{ $colour }}" data-initial="{{ $first['asset']??'' }}">
<div class="visual">
<div class="imagePlate" tabindex="0" aria-label="Product gallery. Use left and right arrows.">
@if($first)
@include('picture',['photo'=>$first,'class'=>'gallery','eager'=>true])
@endif
<div id="chartPlate" hidden>
<div class="chartHead"><div><span class="eyebrow">Inverno Apparels · Inches</span><h3>{{ $item['name'] }}</h3></div>
@if($first)<img src="{{ $first['base'] }}320.webp" alt="">@endif</div>
@include('measurements')
</div></div>
<div class="gbar flex"><button class="pagebtn" data-step="-1" aria-label="Previous frame">←</button><span aria-live="polite"></span><button class="pagebtn" data-step="1" aria-label="Next frame">→</button></div>
<div class="frameStrip">
@foreach($item['gallery'] as $frame)
<button data-frame="{{ json_encode($frame) }}" aria-label="{{ $frame['alt']??'Photo' }}"><img loading="lazy" src="{{ $frame['base'] }}320.webp" alt=""></button>
@endforeach
@if($item['chart'])<button aria-label="Measurement chart" data-frame="null"><span class="ruleIcon">↔</span></button>@endif
</div>
<noscript>@foreach($item['gallery'] as $photo)<a class="link" href="{{ $photo['src'] }}">{{ $photo['alt']??'Photo' }}</a>@endforeach</noscript>
</div>
<div class="info">
<span class="eyebrow">{{ $item['category']??'' }}</span>
<h2>{{ $item['name'] }}</h2><p class="note">{{ $item['display'] }}</p>
@if($colours)
<p class="micro">Colour</p>
<div class="choices">@foreach($colours as $shade)
<a href="?colour={{ rawurlencode($shade) }}" data-shade="{{ $shade }}" aria-current="{{ $colour===$shade?'true':'false' }}">{{ $shade }}</a>
@endforeach</div>
@endif
<p class="micro">Select a combination</p>
<div class="choices">
@foreach($item['variants'] as $v)
<button type="button" data-option="{{ $v['colour']??'' }}" data-size="{{ $v['size']??'' }}" aria-pressed="false" @disabled($v['status']!=='Available')>
{{ $v['colour']??'' }} {{ $v['size']??'Standard' }}{{ $v['status']==='Available'?'':' · '.$v['status'] }}
</button>
@endforeach
</div>
<p class="status" aria-live="polite"></p>
<p>Online ordering is closed.</p>
<details open><summary>About the piece</summary><p class="note">{{ $item['description']??'' }}</p></details>
<details><summary>Measurements</summary>@include('measurements')</details>
@if(!$preview)<a class="link" href="{{ $item['url'] }}">Product page ↗</a>@endif
</div></article>
