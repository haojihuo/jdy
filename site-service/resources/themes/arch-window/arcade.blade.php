{{-- 窗景 · 历程 / 一天：一道连拱廊，天色从早到晚 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); $__n = max(1, count($__list)); @endphp
<section class="aw-arc s-pad">
  <div class="wrap">
    @include('themes::_kit._title')
    <ol tabindex="0" aria-label="{{ $props['title'] ?? '安排' }}" style="--n:{{ $__n }}">
      @foreach($__list as $__i => $__it)
        <li data-rv @class(['h' . (int) round($__i / max(1, $__n - 1) * 5)])><b @class(['s' => mb_strlen((string) ($__it['year'] ?? '')) > 5])>{{ $__it['year'] ?? '' }}</b><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>
      @endforeach
    </ol>
  </div>
</section>
