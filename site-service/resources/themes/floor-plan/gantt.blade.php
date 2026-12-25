{{-- 户型 · 历程 / 工期：一道一道进度条往后接 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); $__n = max(1, count($__list)); @endphp
<section class="fp-gantt s-pad">
  <div class="wrap">
    @include('themes::_kit._title')
    <ol>
      @foreach($__list as $__i => $__it)
        <li><div class="tx"><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</div><div class="tr"><b data-rv="left" style="margin-left:{{ round($__i / $__n * 78, 1) }}%">{{ $__it['year'] ?? '' }}</b></div></li>
      @endforeach
    </ol>
  </div>
</section>
