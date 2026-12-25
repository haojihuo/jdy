{{-- 零件柜 · 数据：图纸上的尺寸标注，每个数字上面一条尺寸线 --}}
@php $__list = array_values(array_slice($props['items'] ?? [], 0, 6)); @endphp
<section class="pb-stats">
  <div class="wrap">
    @include('themes::_kit._title')
    <ul class="c{{ count($__list) }}">
      @foreach($__list as $__it)
        <li data-rv="fade"><i aria-hidden="true"></i><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<small>{{ $__it['unit'] }}</small>@endif</b><span class="lbl">{{ $__it['label'] ?? '' }}</span></li>
      @endforeach
    </ul>
  </div>
</section>
