{{-- 日轨 · 流程：太阳沿着一条竖线往下走，走到哪步哪步点亮 --}}
@php $__list = array_values(array_slice($props['items'] ?? [], 0, 30)); $__n = max(1, count($__list)); @endphp
<section @class(['st-day', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="l">@include('themes::_kit._title')</div>
    <div class="tk" data-prog>
      <i aria-hidden="true"></i><b aria-hidden="true"></b>
      <ol>
      @foreach($__list as $__i => $__it)
        <li style="--at:{{ round(($__i + .3) / $__n, 3) }}"><span>{{ $__it['year'] ?? '' }}</span><div><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</div></li>
      @endforeach
      </ol>
    </div>
  </div>
</section>
