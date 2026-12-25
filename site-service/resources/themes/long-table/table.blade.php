{{-- 长桌 · 数据：数字盛在盘子里，摆在一张长桌上 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="lt-table">
  <div class="wrap">
    @include('themes::_kit._title')
    <ul style="--n:{{ max(2, min(6, count($__list))) }}">
      @foreach($__list as $__it)
        @php $__l = mb_strlen(($__it['value'] ?? '') . ($__it['unit'] ?? '')); @endphp
        <li data-rv="zoom"><div @class(['pl', 'm' => $__l > 4, 's' => $__l > 8])><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b></div><p>{{ $__it['label'] ?? '' }}</p></li>
      @endforeach
    </ul>
  </div>
</section>
