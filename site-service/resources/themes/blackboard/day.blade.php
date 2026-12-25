{{-- 板书 · 流程：一条手画的曲线从头穿到尾，随滚动往前走 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); $__n = count($__list); @endphp
<section @class(['bb-day', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="ln" data-prog>
      <svg viewBox="0 0 1200 90" preserveAspectRatio="none" aria-hidden="true"><path d="M0 52C90 4 190 4 270 44s190 44 270 4 180-46 262-6 190 48 268 8 90-26 130-20"/><path pathLength="1" d="M0 52C90 4 190 4 270 44s190 44 270 4 180-46 262-6 190 48 268 8 90-26 130-20"/></svg>
      <ol style="--n:{{ max(1, min(5, $__n)) }}">
        @foreach($__list as $__it)<li data-rv="fade">@if(($__it['year'] ?? '') !== '')<b>{{ $__it['year'] }}</b>@endif<h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>@endforeach
      </ol>
    </div>
  </div>
</section>
