<section class="index" id="pieces">
<span class="micro">Inverno Apparels</span>
<h2>@if($home)The <i>pieces.</i>@else {{ $heading }} @endif</h2>
@if(request()->routeIs('shop.collections','studio.site.collections'))
@if($site['collections'])
<nav class="tabs" aria-label="Selected collections">@foreach($site['collections'] as $group)<a class="link" href="{{ $prefix }}/edits/{{ $group['key'] }}">{{ $group['name'] }}</a>@endforeach</nav>
@endif
<nav class="tabs">@foreach($collections as $slug=>$name)<a class="link" href="{{ $prefix }}/collections/{{ $slug }}">{{ $name }}</a>@endforeach</nav>
@endif
@empty($cardOnly)
<form action="{{ $home?$prefix.'/shop':request()->getPathInfo() }}" class="browse">
<button type="submit" class="defaultSubmit" tabindex="-1" aria-hidden="true"@if(in_array($filters['kind']??'',['set','single'],true)) name="kind" value="{{ $filters['kind'] }}"@endif></button>
<div class="tabs" id="filters">
@foreach([''=>'Shop all','set'=>'Sets','single'=>'Singles'] as $key=>$value)
<button name="kind" value="{{ $key }}" aria-pressed="{{ ($filters['kind']??'')===$key?'true':'false' }}">{{ $value }}</button>
@endforeach
<input type="search" id="search" name="q" value="{{ $filters['q']??'' }}" placeholder="Find a piece" aria-label="Search the collection">
</div>
@if(!$home)
<div class="facets">
@foreach($options as $field=>$values)
<label>{{ ucfirst($field) }}<select name="{{ $field }}"><option value="">All</option>
@foreach(array_keys($values) as $value)<option @selected(($filters[$field]??'')===(string)$value)>{{ $value }}</option>@endforeach
</select></label>
@endforeach
<label>Sort<select name="sort"><option value="new">{{ $edit?'Selected order':'Newest' }}</option><option value="low" @selected(($filters['sort']??'')==='low')>Price ↑</option><option value="high" @selected(($filters['sort']??'')==='high')>Price ↓</option></select></label>
<label><input type="checkbox" name="available" value="1" @checked(isset($filters['available']))> Available</label>
<button class="link" name="kind" value="{{ $filters['kind']??'' }}">Apply</button><a class="link" href="{{ $edit?request()->getPathInfo():$prefix.'/shop' }}">Clear</a>
</div>
@endif
</form>
@endempty
<div class="cards">
@forelse($items as $piece)
@php
    $cover=$piece['gallery'][0];
    foreach ($piece['gallery'] as $frame) {
        if (($home && in_array($frame['ref'],[310,87],true)) || (isset($filters['colour']) && ($frame['colour']??null)===$filters['colour'])) {$cover=$frame;break;}
    }
    $ref=$cover['ref'];
@endphp
<a class="card" data-quick data-open="{{ [117=>4,87=>5,73=>6,310=>3][$ref]??'' }}" href="{{ $piece['url'] }}{{ $ref?'?frame='.$ref:'' }}">
<div class="coverCrop">@include('picture',['photo'=>$cover,'sizes'=>'(max-width:720px) 46vw, 22vw'])</div>
<div class="cap"><b>{{ $piece['name'] }}</b><span>↗</span></div>
<p>{{ $piece['display'] }} {{ $piece['available']?'':($piece['unknown']?' · Unconfirmed':' · Sold out') }}</p>
@if(!empty($piece['offers']) && $piece['available'])
<p class="offerNote">{{ $piece['offers'][0]['label'].($piece['offers'][0]['conditional'] ? ' · in bag' : '') }}</p>
@endif
</a>
@empty
<p>{{ request()->routeIs('shop.sale','studio.site.sale')?'No sale pieces at present.':'No matching pieces.' }}</p>
@endforelse
</div></section>
