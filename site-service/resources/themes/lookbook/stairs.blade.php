{{-- 画册 · 历程 / 工序：一级一级往右下走 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); @endphp
<section class="lk-st s-pad">
  <div class="wrap">
    @include('themes::_kit._title')
    <ol>
      @foreach($__list as $__i => $__it)
        <li data-rv="left" style="--i:{{ $__i % 6 }}"><b>{{ $__it['year'] ?? '' }}</b><div><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</div></li>
      @endforeach
    </ol>
  </div>
</section>
