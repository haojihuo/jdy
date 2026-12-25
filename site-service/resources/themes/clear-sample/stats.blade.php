{{-- 清样 · 数据：四支刻度尺上的读数 --}}
@php $__list = array_values(array_slice($props['items'] ?? [], 0, 6)); @endphp
<section class="cs-read">
  <div class="wrap">
    @include('themes::_kit._title')
    <ul class="c{{ count($__list) }}">
      @foreach($__list as $__it)
        <li data-rv="fade"><i aria-hidden="true"></i><span class="lbl">{{ $__it['label'] ?? '' }}</span><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<small>{{ $__it['unit'] }}</small>@endif</b></li>
      @endforeach
    </ul>
  </div>
</section>
