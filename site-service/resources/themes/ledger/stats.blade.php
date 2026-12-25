{{-- 账页 · 数据：深蓝底的一行账，竖线分格 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="lg-stats">
  <div class="wrap">
    @if(($props['title'] ?? '') !== '' || ($props['subtitle'] ?? '') !== '')<div class="hd">@if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>@endif
    <ul class="c{{ count($__list) }}">@foreach($__list as $__it)<li data-rv="fade"><span>{{ $__it['label'] ?? '' }}</span><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b></li>@endforeach</ul>
  </div>
</section>
