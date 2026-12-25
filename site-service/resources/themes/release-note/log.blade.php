{{-- 发布 · 更新记录：左边版本或日期，右边改了什么 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); @endphp
<section @class(['rn-log', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ol>@foreach($__list as $__i => $__it)<li data-rv="fade">@if(($__it['year'] ?? '') !== '')<b class="q{{ $__i % 4 }}">{{ $__it['year'] }}</b>@endif<h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>@endforeach</ol>
  </div>
</section>
