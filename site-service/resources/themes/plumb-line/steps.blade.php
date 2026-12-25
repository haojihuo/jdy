{{-- 准绳 · 历程 / 流程：排成施工进度横道图；多于六条时改成竖排 --}}
@php $__list = array_values(array_slice($props['items'] ?? [], 0, 30)); $__n = count($__list); @endphp
<section @class(['pl-gantt', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ol @class(['many' => $__n > 6]) style="--n:{{ max(1, $__n) }}">
      @foreach($__list as $__i => $__it)
        <li data-rv="left" style="--i:{{ $__i + 1 }}"><b>{{ $__it['year'] ?? '' }}</b><div><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</div></li>
      @endforeach
    </ol>
  </div>
</section>
