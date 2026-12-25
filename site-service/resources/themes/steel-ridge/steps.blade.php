{{-- 钢脊 · 历程 / 流程：一条横线串起来，多了可以左右滑 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); @endphp
<section @class(['sr-steps', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ol @class(['many' => count($__list) > 5]) style="--n:{{ max(1, count($__list)) }}">
      @foreach($__list as $__it)
        <li data-rv><b>{{ $__it['year'] ?? '' }}</b><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>
      @endforeach
    </ol>
  </div>
</section>
