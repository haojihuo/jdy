{{-- 胶片 · 历程 / 当天安排：一把刻度尺，时间往右走 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); @endphp
<section class="fs-rule s-pad" data-hs>
  <div class="wrap">@include('themes::_kit._title')</div>
  <ol class="hs-track" tabindex="0" aria-label="{{ $props['title'] ?? '安排' }}">
    @foreach($__list as $__it)
      <li data-rv="right"><b @class(['s' => mb_strlen((string) ($__it['year'] ?? '')) > 5])>{{ $__it['year'] ?? '' }}</b><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>
    @endforeach
  </ol>
</section>
