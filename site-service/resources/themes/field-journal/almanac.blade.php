{{-- 田野志 · 历程 / 时令：像年历一样竖着写，多了左右滑 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); @endphp
<section class="fj-alm s-pad">
  <div class="wrap">
    @include('themes::_kit._title')
    <ol tabindex="0" aria-label="{{ $props['title'] ?? '历程' }}" style="--n:{{ max(1, count($__list)) }}">
      @foreach($__list as $__it)
        <li data-rv><b>{{ $__it['year'] ?? '' }}</b><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>
      @endforeach
    </ol>
  </div>
</section>
