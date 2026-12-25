{{-- 进站 · 数据：斜体大数字，红色斜杠隔开 --}}
@php $__list = array_values(array_slice($props['items'] ?? [], 0, 6)); @endphp
<section class="ps-num">
  <div class="wrap">
    @include('themes::_kit._title')
    <ul class="c{{ count($__list) }}">
      @foreach($__list as $__it)
        <li data-rv="left"><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<small>{{ $__it['unit'] }}</small>@endif</b><span class="lbl">{{ $__it['label'] ?? '' }}</span></li>
      @endforeach
    </ul>
  </div>
</section>
