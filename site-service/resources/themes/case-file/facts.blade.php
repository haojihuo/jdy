{{-- 卷宗 · 数据：像目录，名称在左、数字在右，中间一排点 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section @class(['cf-facts', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap cf-g">
    <div class="cf-l">@include('themes::_kit._title')</div>
    <ul>@foreach($__list as $__it)<li data-rv="fade"><span>{{ $__it['label'] ?? '' }}</span><i aria-hidden="true"></i><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b></li>@endforeach</ul>
  </div>
</section>
