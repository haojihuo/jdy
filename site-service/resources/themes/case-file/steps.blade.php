{{-- 卷宗 · 流程：条款式编号，左边一条线随滚动往下画 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); @endphp
<section @class(['cf-steps', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap cf-g" data-prog>
    <div class="cf-l">@include('themes::_kit._title')</div>
    <ol>@foreach($__list as $__it)<li data-rv="fade">@if(($__it['year'] ?? '') !== '')<b>{{ $__it['year'] }}</b>@endif<h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>@endforeach</ol>
  </div>
</section>
