<picture>
<source type="image/webp" srcset="{{ $photo['set'] }}" sizes="{{ $sizes??'(max-width:720px) 100vw, 50vw' }}">
<img class="{{ $class??'cover' }}" src="{{ $photo['src'] }}" data-pic="{{ $photo['ref'] }}" alt="{{ $photo['alt']??'' }}" @if($eager??false) fetchpriority="high" @else loading="lazy" @endif>
</picture>
