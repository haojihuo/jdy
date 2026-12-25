{{-- 运单 · 数据：车站翻牌 --}}
@php $__list = array_values(array_slice($props['items'] ?? [], 0, 6)); @endphp
<section class="wb-flap">
  <div class="wrap">
    @include('themes::_kit._title')
    <ul class="c{{ count($__list) }}">
      @foreach($__list as $__it)
        <li data-rv><b><span data-count>{{ $__it['value'] ?? '' }}</span></b><p>@if(($__it['unit'] ?? '') !== '')<small>{{ $__it['unit'] }}</small>@endif<span>{{ $__it['label'] ?? '' }}</span></p></li>
      @endforeach
    </ul>
  </div>
</section>
