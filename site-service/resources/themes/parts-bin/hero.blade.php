{{-- 零件柜 · 首屏：一柜子抽屉。有内容的抽屉能点开，其余抽屉只画零件线稿；没有脚本时每格内容依次排开 --}}
@php
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $section['variant'] === 'video' ? $h->media($props['video'] ?? null) : null;
@endphp
<section class="k-hero pb-hero" data-tabs aria-label="首屏">
  <svg width="0" height="0" class="pb-defs" aria-hidden="true">
    <symbol id="pb-0" viewBox="0 0 80 60"><path d="M12 15h13v30H12zM12 24h13M12 36h13M25 22h41l4 3v10l-4 3H25M42 22l3 16M48 22l3 16M54 22l3 16M60 22l3 16"/></symbol>
    <symbol id="pb-1" viewBox="0 0 80 60"><path d="M40 7l20 11.500v23L40 53 20 41.500v-23z"/><circle cx="40" cy="30" r="11"/><circle cx="40" cy="30" r="14" stroke-dasharray="66 22"/></symbol>
    <symbol id="pb-2" viewBox="0 0 80 60"><circle cx="40" cy="30" r="22"/><circle cx="40" cy="30" r="11"/><path d="M12 30h56M40 3v54" stroke-dasharray="8 3 2 3"/></symbol>
    <symbol id="pb-3" viewBox="0 0 80 60"><path d="M8 30h5l5-14 8 28 8-28 8 28 8-28 8 28 5-14h9"/><path d="M18 8h38M18 5v6M56 5v6"/></symbol>
    <symbol id="pb-4" viewBox="0 0 80 60"><circle cx="40" cy="30" r="24"/><circle cx="40" cy="30" r="19"/><circle cx="40" cy="30" r="9"/><circle cx="40" cy="30" r="14" stroke-width="7" stroke-dasharray="0 11" stroke-linecap="round"/></symbol>
    <symbol id="pb-5" viewBox="0 0 80 60"><path d="M12 13l12 10v14L12 47zM24 23h36l10 7-10 7H24M32 23l3 14M39 23l3 14M46 23l3 14M53 23l3 14"/></symbol>
    <symbol id="pb-6" viewBox="0 0 80 60"><path d="M26 11a19 19 0 0 0 0 38zM26 21h38v18H26M4 30h72" /></symbol>
    <symbol id="pb-7" viewBox="0 0 80 60"><circle cx="40" cy="30" r="22" stroke-width="5" stroke-dasharray="5.760 5.760"/><circle cx="40" cy="30" r="19"/><circle cx="40" cy="30" r="7"/></symbol>
  </svg>
  <div class="wrap">
    <div class="op">
      @foreach($__slides as $__i => $__s)
        @php $__src = $section['variant'] === 'video' ? ($props['poster'] ?? null) : ($__s['image'] ?? null); $__pic = $h->img($__src) !== null || $__v; @endphp
        <div @class(['pn', 'pic' => $__pic, 'on' => $__i === 0]) data-pane>
          <div class="tx">
            @if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif
            @if(($__s['subtitle'] ?? '') !== '')<p class="sb">{{ $__s['subtitle'] }}</p>@endif
            @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
          </div>
          @if($__pic)<div class="k-pic pb-duo">@include('themes::_kit._img', ['k_src' => $__src, 'k_sizes' => '(max-width:768px) 40vw, 240px', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0])@if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif</div>@endif
        </div>
      @endforeach
    </div>
    <div class="cab">
      @if($__n > 1)
        @foreach($__slides as $__i => $__s)
          <button type="button" data-tab @class(['dr', 'd' . $__i, 'on' => $__i === 0])><svg aria-hidden="true"><use href="#pb-{{ $__i }}"/></svg><span><b>{{ sprintf('%02d', $__i + 1) }}</b>{{ $h->text(($__s['image_alt'] ?? '') !== '' ? $__s['image_alt'] : ($__s['title'] ?? ''), 8) }}</span></button>
        @endforeach
      @endif
      @for($__j = $__n > 1 ? $__n : 0; $__j < 16; $__j++)<i class="dr" aria-hidden="true"><svg><use href="#pb-{{ ($__j * 5 + 6) % 8 }}"/></svg></i>@endfor
    </div>
  </div>
</section>
