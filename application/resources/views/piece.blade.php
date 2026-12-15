<article class="productSpread" data-piece-page="{{ $item['url'] }}" data-colour="{{ $colour }}" data-initial="{{ $first['asset']??'' }}">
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
@if($item['chart'])<button aria-label="Measurement chart" data-frame="null"><span class="ruleIcon">Size<br>chart</span></button>@endif
</div>
<noscript>@foreach($item['gallery'] as $photo)<a class="link" href="{{ $photo['src'] }}">{{ $photo['alt']??'Photo' }}</a>@endforeach</noscript>
</div>
<div class="info">
<span class="eyebrow">{{ $item['category']??'' }}</span>
<h2>{{ $item['name'] }}</h2><p class="note">{{ $item['display'] }}</p>
@if(!empty($item['offers']))
<details class="offerDisclosure">
<summary>{{ count($item['offers']) === 1 ? 'Offer · '.$item['offers'][0]['label'] : count($item['offers']).' eligible offers' }}</summary>
@foreach($item['offers'] as $pubOffer)
<p class="note"><strong>{{ $pubOffer['label'] }}</strong><br>{{ $pubOffer['terms'] }}</p>
@endforeach
</details>
@endif
@if($colours)
<p class="micro">Colour</p>
<div class="choices">@foreach($colours as $shade)
<a href="?colour={{ rawurlencode($shade) }}" data-shade="{{ $shade }}" aria-current="{{ $colour===$shade?'true':'false' }}">{{ $shade }}</a>
@endforeach</div>
@endif
@php($hasSize = count(array_filter(array_column($item['variants'], 'size'), static fn($v) => $v !== null)) > 0)
<div class="flex"><p class="micro">{{ $hasSize ? 'Size' : 'Option' }}</p>@if($item['chart'])<button class="textAction" data-guide-link hidden>{{ $hasSize ? 'Size guide' : 'Measurements' }} ↗</button>@endif</div>
<div class="choices">
@foreach($item['variants'] as $v)
<button type="button" data-option="{{ $v['colour']??'' }}" data-size="{{ $v['size']??'' }}" data-sku="{{ $v['id'] }}" aria-pressed="false" @disabled($v['status']!=='Available')>
<span class="shadeLabel">{{ $v['colour']??'' }}</span> {{ $v['size']??($hasSize?'No size':$v['status']) }}{{ $v['status']==='Available'||!$hasSize?'':' · '.$v['status'] }}
</button>
@endforeach
</div>
@if(!$preview)
<div class="purchase" hidden>
<div class="flex"><span class="micro">Quantity</span><div class="stepper"><button data-minus aria-label="Decrease quantity">−</button><output>1</output><button data-plus aria-label="Increase quantity">+</button></div></div>
<button class="primary" data-add disabled>{{ $hasSize?'Choose a size':'Choose an option' }}</button>
<div class="flex"><button class="textAction" data-save aria-pressed="false">Save to favourites</button><button class="textAction" data-share>Share ↗</button></div>
</div>
<noscript>
<form action="/checkout" class="plainBuy">
@php($currentOptions = array_filter($item['variants'], static fn($option) => ($option['colour']??null)===$colour))
<label>Option<select name="sku" required>
@if(count($item['variants']) > 1)<option value="">Choose an option</option>@endif
@foreach($item['variants'] as $v)
<option value="{{ $v['id'] }}" @disabled($v['status']!=='Available') @selected($v['status']==='Available' && ($v['colour']??null)===$colour && count($currentOptions)===1)>{{ implode(' · ', array_filter([$v['colour']??null, $v['size']??null, $v['status']], static fn($label) => $label !== null)) }}</option>
@endforeach
</select></label><label>Quantity<input type="number" name="quantity" min="1" max="9999" required value="1"></label>
<button class="primary" @disabled(!$item['available'])>Review at checkout</button>
</form></noscript>
@endif
<p class="status note" aria-live="polite"></p>
<details open><summary>About the piece</summary><p class="note">{{ $item['description']??'' }}</p></details>
<details><summary>Measurements</summary>@include('measurements')</details>
@if(!$preview)<a class="link" data-full href="{{ $item['url'] }}">Product page ↗</a>@endif
</div></article>
