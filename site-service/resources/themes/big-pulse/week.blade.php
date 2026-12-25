{{-- 起伏 · 历程 / 课表：黑底，一格一天，高低错开 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); $__n = count($__list); @endphp
<section class="bp-week s-pad">
  <div class="wrap">
    @include('themes::_kit._title')
    <ol @class(['few' => $__n < 4, 'many' => $__n > 7]) style="--n:{{ min(7, max(1, $__n > 7 ? 5 : $__n)) }}">
      @foreach($__list as $__it)
        <li data-rv><b>{{ $__it['year'] ?? '' }}</b><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>
      @endforeach
    </ol>
  </div>
</section>
