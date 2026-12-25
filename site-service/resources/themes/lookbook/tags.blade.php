{{-- 画册 · 数据：一根衣杆，下面挂着吊牌 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="lk-tags">
  <div class="wrap">
    @include('themes::_kit._title')
    <ul style="--n:{{ max(1, count($__list)) }}">
      @foreach($__list as $__it)
        @php $__l = mb_strlen(($__it['value'] ?? '') . ($__it['unit'] ?? '')); @endphp
        <li><div class="tg" data-rv="fade"><p>{{ $__it['label'] ?? '' }}</p><b @class(['m' => $__l > 4, 's' => $__l > 8])><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b></div></li>
      @endforeach
    </ul>
  </div>
</section>
