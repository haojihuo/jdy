{{-- 晨诊 · 数据：一行小字配数字，不抢眼 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section @class(['mc-stats', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @if(($props['title'] ?? '') !== '' || ($props['subtitle'] ?? '') !== '')<div class="hd">@if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>@endif
    <ul>@foreach($__list as $__it)<li data-rv><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b><span>{{ $__it['label'] ?? '' }}</span></li>@endforeach</ul>
  </div>
</section>
