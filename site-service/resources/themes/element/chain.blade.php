{{-- 元素 · 流程：一串高低相连的六边形，像分子链 --}}
@php $__list = array_values(array_slice($props['items'] ?? [], 0, 30)); $__n = count($__list); @endphp
<section @class(['el-chain', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ol @class(['c' . min(6, max(1, $__n > 6 ? 4 : $__n)), 'many' => $__n > 6])>
      @foreach($__list as $__it)
        <li data-rv="zoom"><b><span>{{ $__it['year'] ?? '' }}</span></b><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>
      @endforeach
    </ol>
  </div>
</section>
