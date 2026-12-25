{{-- 日轨 · 数据：数字沿着日轨弧线升起再落下 --}}
@php $__list = array_values(array_slice($props['items'] ?? [], 0, 6)); $__n = max(1, count($__list)); @endphp
<section class="st-stats">
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="arc" data-prog style="--n:{{ $__n }}">
      <svg viewBox="0 0 1200 170" preserveAspectRatio="none" aria-hidden="true"><path d="M0 168Q600-164 1200 168" pathLength="1"/><path class="g" d="M0 168Q600-164 1200 168" pathLength="1"/></svg>
      <ul>
        @foreach($__list as $__i => $__it)
          @php $__t = ($__i + .5) / $__n; @endphp
          <li style="--y:{{ round(1 - 4 * $__t * (1 - $__t), 3) }}"><i aria-hidden="true"></i><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<small>{{ $__it['unit'] }}</small>@endif</b><span class="lbl">{{ $__it['label'] ?? '' }}</span></li>
        @endforeach
      </ul>
    </div>
  </div>
</section>
