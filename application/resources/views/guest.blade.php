<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover,interactive-widget=resizes-content">
<meta name="robots" content="noindex,nofollow">
<meta name="csrf-token" content="{{ $csrf }}">
{{-- Native POST needs Origin. With scripting off, allow only the clean same-origin form path. --}}
@if(in_array($screen,['entry','checkout','receipt','withdrawn']))<noscript><meta name="referrer" content="same-origin"></noscript>@endif
<title>{{ $screen==='checkout'?'Guest checkout':'Your order' }} · Inverno Apparels</title>
@vite('resources/js/guest.ts')
</head>
<body class="guest" data-screen="{{ $screen }}">
<header class="header"><a href="/shop" class="navb">← Shop</a>
<a href="/" class="brand">@isset($assets['logo'])<img src="/edition/{{ $assets['logo'] }}" alt="Inverno Apparels">@else INVERNO @endisset</a>
<a class="right navb" href="/care/help" rel="noreferrer">Help</a></header>
@php
    $money = static fn($v) => '৳'.preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', (string) intdiv($v,100)).($v % 100 ? sprintf('.%02d', $v % 100) : '');
    $range = static fn($a,$b) => $money($a).($a===$b?'':' – '.$money($b));
@endphp
<main class="folio">
@if($screen==='checkout')
<span class="eyebrow">Inverno Apparels &nbsp; / &nbsp; Guest checkout</span>
<h1>Delivery <i>details.</i></h1>
@if(!isset($quote))<noscript>Choose your piece and quantity on the <a class="link" href="/shop">product page</a> to continue without JavaScript.</noscript>@endif
<form id="checkout" method="post" action="/checkout" @if(!isset($quote)) hidden @endif>
<input type="hidden" name="_token" value="{{ $csrf }}">
@if(!isset($quote))<a class="quickTotal" href="#review" hidden></a>@endif
<div class="fields">
@foreach(['name'=>['Full name','name',100],'phone'=>['Mobile number','tel',32],'district'=>['District','address-level1',80],'area'=>['Area','address-level2',120],'address'=>['Street, house and apartment','street-address',500],'note'=>['Order note (optional)','off',500]] as $field=>[$label,$auto,$max])
<label class="{{ in_array($field,['area','district'])?'':'wide' }}" @if($field==='area') id="areaField" @endif>{{ $label }}
@php($value = is_string($contact[$field]??null) ? $contact[$field] : '')
@php($zones = \App\Orders\Checkout::choices())
{{-- P6 CR-06: choices come from CHECKOUT_ZONES; only a district with listed areas asks for one. --}}
@if($field==='district')
<select name="contact[district]" autocomplete="{{ $auto }}" required>
<option value="">Choose district</option>
@foreach($zones as $name=>$areas)<option value="{{ $name }}" @selected(mb_strtolower($value)===mb_strtolower($name))>{{ $name }}</option>@endforeach
</select>
@elseif($field==='area')
<select name="contact[area]" autocomplete="{{ $auto }}">
<option value="">Not needed for other districts</option>
@foreach(array_filter($zones) as $name=>$areas)<optgroup label="{{ $name }}">@foreach($areas as $area)<option value="{{ $area }}" @selected(mb_strtolower($value)===mb_strtolower($area))>{{ $area }}</option>@endforeach</optgroup>@endforeach
</select>
@elseif($max===500)
<textarea rows="2" name="contact[{{ $field }}]" autocomplete="{{ $auto }}" maxlength="{{ $max }}" @required($field!=='note')>{{ $value }}</textarea>
@else
<input name="contact[{{ $field }}]" value="{{ $value }}" autocomplete="{{ $auto }}" maxlength="{{ $max }}" required @if($field==='phone') type="tel" placeholder="01… or +880…" @endif>
@endif
</label>
@endforeach
<label class="wide">Coupon (optional)<input name="coupon" id="coupon" autocomplete="off" autocapitalize="characters" maxlength="32" pattern="[A-Za-z0-9_\-]{1,32}" /></label>
<p class="note wide">Pay on delivery.</p>
</div>
<aside class="summary" id="review">
<h2>Your <i>pieces.</i></h2>
<div id="quotation" aria-live="polite">
@isset($quote)
<input type="hidden" name="sku" value="{{ $items[0]['sku'] }}">
<input type="hidden" name="quantity" value="{{ $items[0]['quantity'] }}">
<input type="hidden" name="fingerprint" value="{{ $quote->fingerprint }}">
@foreach($quote->lines as $line) @include('order-line') @endforeach
@include('savings',['offers'=>$priceList ?? $quote->price->jsonSerialize(),'pending'=>true])
@foreach($guidance ?? [] as $hint)<p class="note offerHint">{{ $hint }}</p>@endforeach
<div class="sumRow"><span>Delivery</span><span>{{ $range($quote->terms['fee_min'],$quote->terms['fee_max']) }}</span></div>
<div class="sumRow total"><span>{{ $quote->terms['delivery_agreed']?'Total':'Estimated total' }}</span><span>{{ $range($quote->terms['total_min'],$quote->terms['total_max']) }}</span></div>
<p class="note">{{ $quote->terms['terms'] }}</p>
@if(!$quote->terms['delivery_agreed'])<p class="note">We’ll agree the delivery fee with you before confirmation.</p>@endif
@endisset
</div>
<p class="warning" role="alert" id="message">{{ $notice??'' }}</p>
<button type="button" id="retry" class="link" hidden>Try again</button>
<a class="link" id="checkReceipt" href="/receipt" target="_blank" rel="noopener noreferrer" hidden>Check receipt in a new tab ↗</a>
<label class="agreement"><input type="checkbox" name="agree" value="yes" required @disabled(!isset($quote))>I agree to the quotation above. My order will be pending until Inverno confirms it.</label>
<button class="primary" id="place" @disabled(!isset($quote))>Submit order ↗</button>
<p class="note">Submitting an order doesn’t reserve stock.</p>
</aside></form>
@elseif($screen==='receipt')
<span class="eyebrow">Order received &nbsp; / &nbsp; Original submission</span>
<h1>Thank <i>you.</i></h1>
<p>We’ve received your request. This receipt shows what you submitted. Open your private link for the current order and amount.</p>
<p class="reference" data-bag="{{ $receipt->bagRevision }}">Reference &nbsp; {{ $receipt->reference }}</p>
@include('savings',['offers'=>$receipt->price,'pending'=>true])
<div class="sumRow total"><span>{{ $receipt->deliveryAgreed?'Original total':'Original estimate' }}</span><span>{{ $range($receipt->totalMin,$receipt->totalMax) }}</span></div>
<p class="note">Save your private link now. This browser can recover the receipt for up to one day, or until you start another order.</p>
@if(!$receipt->deliveryAgreed)<p class="note">Delivery was estimated at submission.</p>@endif
<h2>Keep your <i>link.</i></h2>
<p>Save this private link to check your order on any device. Anyone with it can see the order.</p>
@php($link = config('app.url').'/order#'.$receipt->reference.'.'.$receipt->privateToken())
<input readonly aria-label="Private order link" id="privateLink" value="{{ $link }}">
<button id="copy" class="primary" hidden>Copy private link</button><p class="note" role="status" id="copied"></p>
<a class="link" href="{{ $link }}" rel="noreferrer">Check order status ↗</a>
@elseif($screen==='entry')
<span class="eyebrow">Client care &nbsp; / &nbsp; Order status</span>
<h1>Your <i>order.</i></h1>
<p>Paste the private link from your receipt, or the code after the # sign.</p>
<form id="redeem" method="post" action="/order" autocomplete="off">
<input type="hidden" name="_token" value="{{ $csrf }}">
<label>Private link or code<input name="code" type="password" required maxlength="512" autocomplete="off" spellcheck="false"></label>
<p class="warning" id="invalid" role="alert" @if(empty($invalid)) hidden @endif>This link couldn’t be opened. Try the latest link or ask Inverno for a replacement.</p>
<button class="primary">View order ↗</button></form>
@elseif($screen==='status')
<span class="eyebrow">Private &nbsp; / &nbsp; Order status</span>
@php($resolved = $delivery && $delivery['state'] !== 'pending')
@if($resolved)
<h1><i>{{ ['delivered'=>'Delivered', 'partial'=>'Partially delivered', 'failed'=>'Delivery unsuccessful'][$delivery['state']] }}.</i></h1>
<p>{{ $delivery['day'] }} · {{ $delivery['state']==='failed'?'No pieces accepted.':'Original delivery details are shown below.' }}</p>
@else
<h1><i>{{ ucfirst($state) }}.</i></h1>
<p>{{ ['pending'=>'Awaiting confirmation. Stock isn’t reserved yet.', 'confirmed'=>'Your order is confirmed.', 'packed'=>'Packed and awaiting handover.', 'dispatched'=>'Your parcel has been handed to the courier.', 'cancelled'=>'Your order has been cancelled.'][$state] }}</p>
@endif
<p class="reference">Reference &nbsp; {{ $reference }}<br>Mobile &nbsp; ••• {{ $phone }}</p>
@if($tracking!==null)<p>Tracking number &nbsp; <strong>{{ $tracking }}</strong></p>@endif
@if($resolved)
@foreach($lines as $i => $line)
@php($part = $delivery['lines'][$i])
<div class="sumRow"><span>{{ $line['name'] }} · {{ $part['accepted'] }} accepted
<small>{{ implode(' · ',array_filter([$line['colour'],$line['size']])) }}</small>
@if($part['returning'])<small>{{ $part['returning'] }} returning</small>@endif
@if(!empty($part['accounted']))<small>{{ $part['accounted'] }} accounted for</small>@endif
@if($part['missing'])<small>{{ $part['missing'] }} under review</small>@endif
</span><span>{{ $money($part['net']) }}</span></div>
@endforeach
<div class="sumRow"><span>Agreed delivery</span><span>{{ $money($delivery['fee']) }}</span></div>
@foreach($delivery['cases'] as $case)
<section>
<p><strong>{{ !empty($case['for_replacement']) ? ($case['replacement'] ? 'Exchange of replacement' : 'Return of replacement') : ($case['replacement'] ? 'Exchange' : 'Return') }}</strong> · {{ $case['quantity'] }} {{ $case['quantity'] === 1 ? 'piece' : 'pieces' }} · {{ ['requested'=>'Requested','approved'=>'Approved','reserved'=>'Replacement reserved','packed'=>'Replacement packed','review'=>'Under review','financial'=>'Payment follow-up','resolved'=>'Resolved','cancelled'=>'Cancelled','declined'=>'Declined','shipped'=>'Replacement sent'][$case['stage']] }}</p>
@if(!empty($case['for_replacement']) && !empty($case['item_name']))<p>Returned piece · {{ $case['item_name'] }}</p>@endif
@if($case['received'])<p>{{ $case['received'] }} received back</p>@endif
@if($case['credit'])<div class="sumRow"><span>Returned items</span><span>−{{ $money($case['credit']) }}</span></div>@endif
@if($case['charge'])<div class="sumRow"><span>Agreed {{ $case['replacement'] ? 'replacement and delivery' : 'delivery' }}</span><span>{{ $money($case['charge']) }}</span></div>@endif
@if($case['replacement'])<p>{{ $case['replacement'] }}</p>@endif
@if($case['tracking'])<p>Replacement tracking · {{ $case['tracking'] }}<br>{{ ['pending'=>'With courier','delivered'=>'Delivered','partial'=>'Partially delivered','failed'=>'Delivery unsuccessful'][$case['outcome']] }}</p>@endif
@if($case['deadline'])<p>{{ $money($case['refund']) }} refund due by {{ \Carbon\CarbonImmutable::parse($case['deadline'],'UTC')->setTimezone('Asia/Dhaka')->format('j M Y, g:i a') }} (Dhaka)</p>@endif
</section>
@endforeach
<div class="sumRow total"><span>Current total</span><span>{{ $money($delivery['total']) }}</span></div>
@php($hasOriginalPromo = $price && array_filter($price, static fn($v) => !empty($v['campaign']) || ($v['discount'] ?? 0) > 0 || ($v['delivery'] ?? 0) > 0))
@if($hasOriginalPromo)
<details class="originalTerms">
<summary>Original agreed terms</summary>
@foreach($lines as $line) @include('order-line') @endforeach
@include('savings',['offers'=>$price,'pending'=>false])
@php($origFees = array_column($price,'fee'))
<div class="sumRow"><span>Original delivery</span><span>{{ $range(min($origFees),max($origFees)) }}</span></div>
<div class="sumRow"><span>Original agreed total</span><span>{{ $range($min,$max) }}</span></div>
</details>
@endif
@else
@foreach($lines as $line) @include('order-line') @endforeach
@include('savings',['offers'=>$price,'pending'=>$state==='pending'])
@if($price)
@php($fees = array_column($price,'fee'))
<div class="sumRow"><span>Delivery</span><span>{{ $range(min($fees),max($fees)) }}</span></div>
@endif
@if($state==='cancelled')<p><strong>{{ !empty($balance['refund']) ? 'No payment due from you.' : 'No payment due.' }}</strong> No stock is held.</p>@endif
<div class="sumRow total"><span>{{ $state==='cancelled'?'Previous ':'' }}{{ $estimated?'Estimated total':'Total' }}</span><span>{{ $range($min,$max) }}</span></div>
@endif
@if($balance === null)
<p>Payment details are under review.</p>
@else
@if($balance['paid'])<div class="sumRow"><span>Payment received</span><span>{{ $money($balance['paid']) }}</span></div>@endif
@if($balance['returned'])<div class="sumRow"><span>Refunded</span><span>{{ $money($balance['returned']) }}</span></div>@endif
@if($resolved && !$delivery['verified'])<p>Courier payment is being verified. Please don’t pay again while we check.</p>@endif
@if($balance['refund'])
<div class="sumRow total"><span>Refund due to you</span><span>{{ $money($balance['refund']) }}</span></div>
@elseif($resolved && $delivery['verified'])
<div class="sumRow total"><span>Balance remaining</span><span>{{ $money($balance['due']) }}</span></div>
@elseif(!$resolved && $balance['due'] !== null && $state !== 'cancelled')
<div class="sumRow total"><span>Remaining on delivery</span><span>{{ $money($balance['due']) }}</span></div>
@elseif($balance['due'] === null)
<p>We’ll confirm the balance when delivery is agreed.</p>
@endif
@endif
<a class="link" href="/order/status">Refresh status ↻</a>
@else
<span class="eyebrow">Inverno Apparels</span>
@if($screen==='recovery')<h1>Check your <i>order.</i></h1><p>We couldn’t verify this request. Please wait a minute, then <a class="link" href="/receipt">check your receipt</a> or use your saved link. Contact us before ordering again.</p>
@elseif($screen==='expiring')<h1>Checkout is <i>expiring.</i></h1><p>No new order was placed. Wait five minutes, then check your receipt or contact us before restarting checkout.</p>
@elseif($screen==='closed')<h1>Checkout is <i>closed.</i></h1><p>Your bag stays on this browser. Please contact us for help with your order.</p>
@elseif($screen==='unavailable')<h1>Check your <i>selection.</i></h1><p>That quantity or combination is unavailable. Please return to the piece and choose again.</p>
@elseif($screen==='withdrawn')<h1>Order <i>received.</i></h1><p>This private link is no longer available. Please use your latest link or contact us before ordering again.</p>
@else<h1>Your <i>receipt.</i></h1><p>No receipt is available on this browser. If you’ve already submitted an order, contact us before trying again.</p>@endif
@endif
@if(in_array($screen,['receipt','withdrawn']))
<form id="restart" method="post" action="/checkout/next"><input type="hidden" name="_token" value="{{ $csrf }}"><button class="textAction">Start a different order</button></form>
@endif
<footer><a class="link" rel="noreferrer" href="https://www.instagram.com/{{ $instagram ?? 'invernoapparels' }}/">Help on Instagram ↗</a></footer>
</main>
</body></html>
