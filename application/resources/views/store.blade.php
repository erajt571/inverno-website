<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="{{ $preview && request('screen')==='1280'?'width=1280':($preview && request('screen')==='390'?'width=390':'width=device-width,initial-scale=1') }},viewport-fit=cover">
<title>{{ $preview ? 'Preview · ' : '' }}{{ $title }}</title>
@if(!$preview)
<link rel="canonical" href="{{ $canonical }}">
<meta property="og:title" content="{{ $title }}">
<meta property="og:url" content="{{ $canonical }}">
@if(isset($item))
<meta name="description" content="{{ $item['description'] }}">
<meta property="og:image" content="{{ config('app.url').$first['src'] }}">
@php
    $schema = ['@context'=>'https://schema.org','@type'=>'Product','name'=>$item['name'],'url'=>$canonical,
        'description'=>$item['description'],'image'=>array_map(fn($p)=>config('app.url').$p['src'],$item['gallery']),
        'brand'=>['@type'=>'Brand','name'=>'Inverno Apparels']];
    if (!$item['unknown']) {
        $schema['offers']=['@type'=>'Offer','priceCurrency'=>'BDT','price'=>$item['amount'],'url'=>$canonical,
            'availability'=>'https://schema.org/'.($item['available']?'InStock':'OutOfStock')];
    }
@endphp
<script type="application/ld+json">{!! Illuminate\Support\Js::encode($schema) !!}</script>
@elseif(isset($chapters['opening']))
<meta property="og:image" content="{{ config('app.url').$chapters['opening']['still']['src'] }}">
@elseif(isset($slots[320]))
<meta property="og:image" content="{{ config('app.url').$slots[320]['src'] }}">
@endif
@endif
@vite('resources/js/public.ts')
</head>
<body id="top" @if($preview) data-preview @endif>
<a class="skip" href="#main">Skip to content</a>
<header class="header"><div class="navleft"><a class="navb" href="#explore" id="menu" aria-controls="explore">Menu</a><a class="navb direct" href="{{ $prefix }}/shop">Shop all</a>
@if(!$preview)<a class="find" aria-label="Search" href="{{ $prefix }}/shop#search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg></a>@endif</div>
<a href="{{ $prefix }}/" class="brand">@isset($assets['logo'])<img src="/edition/{{ $assets['logo'] }}" alt="Inverno Apparels">@else INVERNO @endisset</a>
@if($preview)<span class="navb right">Preview</span>@else
<div class="tools right" hidden>
<button aria-label="Favourites" data-panel="favourites"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21 3.6 12.4C-2 6.3 5.6-.8 12 6.1 18.4-.8 26 6.3 20.4 12.4Z"/></svg></button>
<button aria-label="Shopping bag" data-panel="bag"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4.5 8h15l1.5 13H3ZM8 10V6a4 4 0 0 1 8 0v4"/></svg><span data-count></span></button>
</div>@endif</header>
<nav class="explore" id="explore" aria-label="Browse">
<a href="#top" id="hideMenu">Close ×</a>
<a href="{{ $prefix }}/shop">Shop all</a><a href="{{ $prefix }}/shop?kind=set">Sets</a><a href="{{ $prefix }}/shop?kind=single">Singles</a><a href="{{ $prefix }}/collections">Collections</a><a href="{{ $prefix }}/sale">Sale</a><a href="{{ $prefix }}/care/help">Help & FAQs</a>
</nav>
<main id="main">
@if(isset($item))
<div class="detail">@if($preview)<p class="micro">Private draft · Only you can see this version</p>@endif
@include('piece')
</div>
@elseif(isset($topic))
<section class="detail serviceCopy"><h1>{{ $label }}</h1>
@php($copy=$site['pages'][$topic]??['en'=>'','bn'=>''])
@if(trim($copy['en'])!=='')<p class="pageText">{{ $copy['en'] }}</p>@endif
@if(trim($copy['bn'])!=='')<p class="pageText" lang="bn">{{ $copy['bn'] }}</p>@endif
@if($topic==='delivery')
<p>Delivery within Dhaka is ৳{{ intdiv($rates['inside'] ?? 8000,100) }} and outside Dhaka ৳{{ intdiv($rates['outside'] ?? 12000,100) }}. Please confirm your area with Inverno. Pay on delivery.</p>
@elseif(trim($copy['en'].$copy['bn'])==='')
@if($topic==='about')<p>Inverno Apparels · We Build Comfort</p>
@elseif($topic==='track')<p><a class="link" href="/order">Use your private link ↗</a></p>
@elseif(in_array($topic,['terms','privacy','exchange']))<p>Contact Inverno for the current policy.</p>
@else<p>Ask us about a piece, its measurements or an existing order.</p>@endif
@endif
<a class="link" href="https://www.instagram.com/{{ $site['instagram'] }}/" rel="noreferrer">Contact us on Instagram ↗</a></section>
@else
@if($home)
@include('chapters',['slots'=>$assets?$slots:[]])
@include('edits')
@endif
@include('listing')
@endif
</main>
<footer class="ending">
<div class="signoff">
@isset($assets['signature'])<img class="signature" loading="lazy" src="/edition/{{ $assets['signature'] }}" alt="Inverno Apparels — We Build Comfort">@else <h2 class="signature">Inverno Apparels</h2>@endisset
<nav class="house" aria-label="Explore Inverno"><h2>Explore</h2>
<a href="{{ $prefix }}/care/about">About Inverno</a><a href="{{ $prefix }}/shop">Shop all</a><a href="{{ $prefix }}/collections">Collections</a>
<a href="https://www.instagram.com/{{ $site['instagram'] }}/" target="_blank" rel="noreferrer">Instagram <span aria-hidden="true">↗</span></a></nav>
<nav class="careLinks" aria-label="Client care"><h2>Client care</h2>
<a href="{{ $prefix }}/care/contact">Contact us</a>@unless($preview)<a href="/order">Track an order</a>@endunless
<a href="{{ $prefix }}/care/delivery">Delivery & payment</a><a href="{{ $prefix }}/care/exchange">Returns & exchanges</a></nav>
</div>
<div class="colophon"><span>Inverno Apparels @if($site['signoff']) · {{ $site['signoff'] }} @endif @isset($assets['licences']) · <a href="/edition/{{ $assets['licences'] }}">Type credits</a>@endisset</span>
<nav aria-label="Policies"><a href="{{ $prefix }}/care/privacy">Privacy</a><a href="{{ $prefix }}/care/terms">Terms</a></nav>
<a href="#top">Back to {{ $home?'the film':'top' }} <span aria-hidden="true">↑</span></a></div>
</footer>
<dialog id="drawer" aria-label="Piece details"><div class="dhead flex"><span class="micro">Inverno Apparels</span><button class="close" type="button">Close ×</button></div><div class="content"></div></dialog>
</body></html>
