<div class="sumRow">
<span>{{ $line['name'] }} × {{ $line['quantity'] }}<small>{{ implode(' · ',array_filter([$line['colour'],$line['size']])) }}</small></span>
<span>{{ $money($line['line_total']) }}</span>
</div>
