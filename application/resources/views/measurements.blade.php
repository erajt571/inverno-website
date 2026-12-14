@forelse($chart as $part=>$grid)
<div class="compare" tabindex="0" role="region" aria-label="Compare {{ $part }} sizes">
<table><caption>{{ $part ? $part.' · ' : '' }}{{ ucfirst($item['basis']??'Draft') }} measurements · inches</caption>
<thead><tr><th scope="col">Size</th>
@foreach($grid['sizes'] as $size=>$_)<th scope="col" data-measure="{{ $size }}">{{ $size }}</th>@endforeach
</tr></thead>
<tbody>
@foreach($grid['rows'] as $label=>$values)
<tr><th scope="row">{{ $label }}</th>
@foreach($grid['sizes'] as $size=>$_)<td data-measure="{{ $size }}">{{ $values[$size]??'—' }}</td>@endforeach</tr>
@endforeach
</tbody></table></div>
@empty<p>Measurements pending</p>@endforelse
