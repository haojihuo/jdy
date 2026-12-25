{{-- 总图 · 数据：像图纸上的尺寸标注，两头带短线 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section @class(['mp-stats', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @if(($props['title'] ?? '') !== '' || ($props['subtitle'] ?? '') !== '')<div class="hd">@if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>@endif
    <ul>@foreach($__list as $__it)<li data-rv="fade"><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b><i aria-hidden="true"></i><span>{{ $__it['label'] ?? '' }}</span></li>@endforeach</ul>
  </div>
</section>
