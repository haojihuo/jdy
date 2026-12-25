{{-- 运单 · 流程：一条路线，小车随滚动往前开；多于六站时改成竖排 --}}
@php $__list = array_values(array_slice($props['items'] ?? [], 0, 30)); $__n = max(1, count($__list)); @endphp
<section @class(['wb-route', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div @class(['ln', 'many' => $__n > 6]) data-prog style="--n:{{ $__n }}">
      <div class="rd" aria-hidden="true"><i></i><b><svg viewBox="0 0 64 36"><path d="M2 4h36v22H2zM40 11h12l9 9v6H40z"/><circle cx="14" cy="28" r="6"/><circle cx="49" cy="28" r="6"/></svg></b></div>
      <ol>
        @foreach($__list as $__it)
          <li><span>{{ $__it['year'] ?? '' }}</span><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>
        @endforeach
      </ol>
    </div>
  </div>
</section>
