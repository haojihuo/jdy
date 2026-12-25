{{-- 公示 · 首屏：左边大图配说明，右边各张标题排成一列，点哪条看哪条 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
@endphp
<section @class(['k-hero', 'nb-hero', 'one' => $__n < 2]) data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(5, min(10, (int) ($props['interval'] ?? 8))) }}" @endif aria-label="首屏">
  <div class="wrap">
    <div class="nb-stage">
    @foreach($__slides as $__i => $__s)
      <div @class(['nb-slide', 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
        <div class="k-pic">
          @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'wide', 'k_sizes' => $__n > 1 ? '(max-width:900px) 100vw, 860px' : '(max-width:1360px) 100vw, 1280px', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
          @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
        </div>
        <div class="tx">
          @if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif
          @if(($__s['subtitle'] ?? '') !== '')<p class="sub">{{ $__s['subtitle'] }}</p>@endif
          @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
        </div>
      </div>
    @endforeach
    </div>
    @if($__n > 1)<div class="nb-pick">@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0])><span>{{ $__s['title'] ?? '' }}</span></button>@endforeach</div>@endif
  </div>
</section>
