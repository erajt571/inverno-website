@if($item['chart'])
<table><caption>{{ ucfirst($item['basis']??'Draft') }} measurements · inches</caption>
<thead><tr>@if(($item['kind']??'')==='set')<th scope="col">Part</th>@endif<th scope="col">Size</th><th scope="col">Measure</th><th scope="col">Inches</th></tr></thead>
<tbody>
@foreach($item['chart'] as $r)
<tr data-measure="{{ $r['size']??'' }}">@if(($item['kind']??'')==='set')<th scope="row">{{ $r['part']??'' }}</th>@endif
<th scope="row">{{ $r['size']??'—' }}</th><td>{{ $r['label']??'' }}</td><td>{{ $r['value']??'' }}</td></tr>
@endforeach
</tbody></table>
@else<p>Measurements pending</p>@endif
