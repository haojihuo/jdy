{{-- 圆乎乎 · 数据：一堆彩球，大小不一，挤在一条地面上 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="sp-balls">
  <div class="wrap">
    @include('themes::_kit._title')
    <ul>
      @foreach($__list as $__i => $__it)
        @php $__l = mb_strlen(($__it['value'] ?? '') . ($__it['unit'] ?? '')); @endphp
        <li class="t{{ $__i % 4 }}" data-rv="zoom"><b @class(['m' => $__l > 4, 's' => $__l > 8])><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b><p>{{ $__it['label'] ?? '' }}</p></li>
      @endforeach
    </ul>
  </div>
</section>
