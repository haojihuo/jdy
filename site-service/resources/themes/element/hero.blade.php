{{-- 元素 · 首屏：六列四行的色格。标题占一大块，照片占一块，每张图对应一格「元素」，点它换图；空格子画几何图形 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
  $__alt = fn ($s) => trim((string) (($s['image_alt'] ?? '') !== '' ? $s['image_alt'] : ($s['title'] ?? '')));
@endphp
<section class="k-hero el-hero" data-later data-spot @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(4, min(10, (int) ($props['interval'] ?? 6))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  <div class="gd">
    @foreach($__slides as $__i => $__s)
      <div @class(['sl', 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
        <div class="tx">
          @if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif
          @if(($__s['subtitle'] ?? '') !== '')<p class="sb">{{ $__s['subtitle'] }}</p>@endif
          @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
        </div>
        <div class="k-pic">
          @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'wide', 'k_sizes' => '(max-width:768px) 100vw, 1100px', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
          @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
        </div>
      </div>
    @endforeach
    @if($__n > 1)
      @foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['e', 'e' . $__i, 'on' => $__i === 0])><small>{{ $__i + 1 }}</small><b aria-hidden="true">{{ mb_substr($__alt($__s), 0, 1) }}</b><span>{{ $h->text($__alt($__s), 9) }}</span></button>@endforeach
    @endif
    @for($__j = $__n > 1 ? $__n : 0; $__j < 6; $__j++)<i class="e e{{ $__j }}" aria-hidden="true"></i>@endfor
    <i class="g g0" aria-hidden="true"><svg viewBox="0 0 100 100"><path d="M50 14l31 18v36L50 86 19 68V32z"/><circle cx="50" cy="50" r="19"/></svg></i>
    <i class="g g1" aria-hidden="true"><svg viewBox="0 0 100 100"><path class="f" d="M0 100A100 100 0 0 1 100 0v100z"/></svg></i>
    <i class="g g2" aria-hidden="true"><svg viewBox="0 0 100 100"><path class="f" d="M50 14c17 24 26 37 26 50a26 26 0 0 1-52 0c0-13 9-26 26-50z"/></svg></i>
  </div>
</section>
