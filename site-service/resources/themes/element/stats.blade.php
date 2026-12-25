{{-- 元素 · 数据：一排色格，数字当主角 --}}
@php $__list = array_values(array_slice($props['items'] ?? [], 0, 6)); @endphp
<section class="el-num">
  @if(($props['title'] ?? '') !== '' || ($props['subtitle'] ?? '') !== '')<div class="wrap">@include('themes::_kit._title')</div>@endif
  <ul class="c{{ count($__list) }}">
    @foreach($__list as $__it)
      <li data-rv="zoom"><span class="lbl">{{ $__it['label'] ?? '' }}</span><b><span data-count>{{ $__it['value'] ?? '' }}</span></b>@if(($__it['unit'] ?? '') !== '')<small>{{ $__it['unit'] }}</small>@endif</li>
    @endforeach
  </ul>
</section>
