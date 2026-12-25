{{-- 守夜 · 历程 / 流程：左边标题不动，右边一条发光的线 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); @endphp
<section @class(['nw-path', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="l">@include('themes::_kit._title')</div>
    <ol>
      @foreach($__list as $__it)
        <li data-rv><b>{{ $__it['year'] ?? '' }}</b><div><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</div></li>
      @endforeach
    </ol>
  </div>
</section>
