@if(isset($chapters['opening']))
@php($opening=$chapters['opening'])
<section class="hero posterOnly customOpening"><div class="heropair">
<div class="heroStill">@include('picture',['photo'=>$opening['still'],'sizes'=>'(max-width:720px) 100vw, 60vw','eager'=>true])</div>
<div class="motion">@include('picture',['photo'=>$opening['fallback'],'sizes'=>'(max-width:720px) 100vw, 50vw','eager'=>true])
@if($opening['clips'])
<video id="film" autoplay muted playsinline loop preload="none" aria-label="{{ $opening['description'] }}"
@foreach($opening['clips'] as $width=>$clip) data-film{{ $width }}="/clips/{{ $clip['digest'] }}.mp4" @endforeach></video>
@endif
</div></div>
@if($opening['clips'])
<button type="button" class="audio" id="play" hidden aria-controls="film" aria-label="Play opening film"><svg aria-hidden="true" viewBox="0 0 32 32" fill="currentColor"><path class="pauseMark" d="M11 10h3v12h-3zm7 0h3v12h-3z"/><path class="startMark" d="M12 9l11 7-11 7z"/></svg></button>
<span role="status" id="filmNote" class="filmNote"></span>
@endif
<div class="heroText"><div class="micro">{{ $opening['caption'] }}</div><h1>{{ $opening['title'] }}</h1>
<a class="link" href="#opening-pieces">Shop the look ↘</a></div></section>
@include('look',['group'=>['name'=>$opening['title'],'items'=>$opening['items']],'anchor'=>'opening-pieces'])
@elseif(isset($slots[320],$slots[323],$assets['poster'],$assets[480],$assets[720],$assets[1080]))
<section class="hero posterOnly"><div class="heropair">
<div class="heroStill">@include('picture',['photo'=>$slots[320],'sizes'=>'(orientation:landscape) and (max-height:520px) 60vw, (max-width:720px) max(110vw, 77svh), 60vw','eager'=>true])</div>
<div class="motion"><img class="cover" src="/edition/{{ $assets['poster'] }}" alt="Bolero set in the studio">
<video id="film" autoplay muted playsinline loop preload="none" aria-label="The Bolero set in the studio, a silent fashion film"
@foreach([480,720,1080] as $w) data-film{{ $w }}="/edition/{{ $assets[$w] }}" @endforeach></video></div></div>
<button type="button" class="audio" id="play" hidden aria-controls="film" aria-label="Play opening film"><svg aria-hidden="true" viewBox="0 0 32 32" fill="currentColor"><path class="pauseMark" d="M11 10h3v12h-3zm7 0h3v12h-3z"/><path class="startMark" d="M12 9l11 7-11 7z"/></svg></button>
<span role="status" id="filmNote" class="filmNote"></span>
<div class="heroText"><div class="micro">Inverno &nbsp; / &nbsp; A knitwear study</div><h1>Line of <i>sight.</i></h1>
<div class="looks">@foreach([320,323] as $n)<a class="link" data-quick href="{{ $slots[$n]['url'] }}">{{ $slots[$n]['name'] }} <span>↗</span></a>@endforeach</div></div>
<div class="credits">Bolero, in motion</div></section>
<section class="intro"><span class="micro">From the collection</span><p>Look once for the shape.<br><i>Look again for the stitch.</i></p></section>
@endif
@if(isset($slots[58],$slots[201],$slots[204]))
<section class="match" id="diamond"><div class="pin"><div class="chapter"><span class="micro">Pattern study &nbsp; / &nbsp; Argyle &amp; crochet</span><h2>A diamond, <i>twice.</i></h2></div>
<div class="pair">
@foreach([58,201] as $n)
<a class="{{ $n===58?'a':'crochet' }}" data-quick href="{{ $slots[$n]['url'] }}?frame={{ $n }}">
<div class="plate"><template data-delayed>@include('picture',['photo'=>$slots[$n],'sizes'=>'(orientation:landscape) and (max-width:720px) and (max-height:520px) 56vw, (max-width:720px) 100vw, 50vw'])</template>
<noscript>@include('picture',['photo'=>$slots[$n],'sizes'=>'(orientation:landscape) and (max-width:720px) and (max-height:520px) 56vw, (max-width:720px) 100vw, 50vw'])</noscript></div><div class="cap"><b>{{ $slots[$n]['name'] }}</b><span>↗</span></div></a>
@endforeach
</div>
<div class="crochetColour" role="group" aria-label="Crochet portrait colour">
@foreach([201,204] as $n)<button data-crochet="{{ $n }}" data-photo="{{ json_encode($slots[$n]) }}" aria-pressed="{{ $n===201?'true':'false' }}">{{ $slots[$n]['colour'] }}</button>@endforeach
</div></div></section>
@endif
@if(isset($slots[314],$slots[202],$assets['202']))
<section class="material whole" id="material"><div class="field">
<template data-delayed>@include('stripes')</template>
<noscript>@include('stripes')</noscript></div>
<div class="matcopy"><span class="micro">Material study &nbsp; / &nbsp; {{ $slots[202]['name'] }}</span>
<h2>Stripes, <br><i>up close.</i></h2><p>Follow the bands of colour across the sleeve, then look closer at the rows of open stitches.</p>
<div class="seg"><button aria-pressed="false" data-whole="0">The stitch</button><button aria-pressed="true" data-whole="1">The silhouette</button></div>
<a class="link" data-quick href="{{ $slots[202]['url'] }}?frame=202">View the sweater <span>↗</span></a></div></section>
@endif
@if(isset($slots[82]))
<section class="street" id="street" data-piece="5" data-look="82" data-photos="{{ json_encode(array_intersect_key($slots,array_flip([82,87,79,117,154,160,121]))) }}">
<div class="stext"><span class="micro">The location edit</span><h2>Out <br><i>of doors.</i></h2><h3 id="stitle">{{ $slots[82]['name'] }}</h3>
<div id="locationLooks" role="group" aria-label="Location photographs">
@foreach([82,87,79] as $n)@isset($slots[$n])<button data-look="{{ $n }}" aria-pressed="{{ $n===82?'true':'false' }}">{{ $slots[$n]['colour'] }}</button>@endisset @endforeach
</div>
<a class="link" data-quick id="sopen" href="{{ $slots[82]['url'] }}?frame=82">View piece <span>↗</span></a>
<div class="sctrl"><button id="prevStreet" aria-label="Previous location photograph">←</button><span id="scount"></span><button id="nextStreet" aria-label="Next location photograph">→</button></div></div>
<figure>@include('picture',['photo'=>$slots[82]])</figure></section>
@endif
@if(isset($slots[73],$slots[323],$slots[125]))
<section class="company" id="company"><div class="companyTitle"><span class="micro">The studio edit</span><h2>In good <i>company.</i></h2></div>
<div class="companyFrames">
@foreach([73,323,125] as $n)
<a data-quick class="study-{{ $n }}" href="{{ $slots[$n]['url'] }}?frame={{ $n }}">
@include('picture',['photo'=>$slots[$n],'sizes'=>'(orientation:landscape) and (max-width:720px) 70vw, '.($n===323?'(max-width:720px) 86vw, 33vw':'(max-width:720px) 100vw, 33vw')])
<span data-number="0{{ $loop->iteration }}">{{ $slots[$n]['name'] }} ↗</span></a>
@endforeach
</div></section>
@endif
