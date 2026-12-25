{{-- 发布 · 数据：几个数连成一句话往下排 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="rn-stats">
  <div class="wrap">
    @if(($props['title'] ?? '') !== '' || ($props['subtitle'] ?? '') !== '')<div class="hd">@if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>@endif
    <ul>@foreach($__list as $__i => $__it)<li data-rv="fade" class="q{{ $__i % 4 }}"><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b><span>{{ $__it['label'] ?? '' }}</span></li>@endforeach</ul>
  </div>
</section>
