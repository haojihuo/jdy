{{-- 账页 · 首屏：标题开头的数字放到最大，下面一条画出来的折线，线上每个点是一张 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
  $__ys = [128, 74, 104, 46, 84, 40];
  $__pts = []; $__m = max(1, $__n);
  foreach (range(0, $__m - 1) as $__i) { $__pts[] = [(int) round(1200 * ($__i + .04) / $__m), $__ys[$__i]]; }
  $__d = 'M' . $__pts[0][0] . ' ' . $__pts[0][1];
  foreach ($__pts as $__i => $__p) { $__nx = $__pts[$__i + 1] ?? [1200, 58]; $__s = ($__nx[0] - $__p[0]) / 3; $__d .= ' L' . round($__p[0] + $__s) . ' ' . ($__p[1] + ($__i % 2 ? 26 : -22)) . ' L' . round($__p[0] + 2 * $__s) . ' ' . ($__nx[1] + 14) . ' L' . $__nx[0] . ' ' . $__nx[1]; }
@endphp
<section @class(['k-hero', 'lg-hero', 'one' => $__n < 2]) data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(5, min(10, (int) ($props['interval'] ?? 7))) }}" @endif aria-label="首屏">
  <div class="wrap">
    <div class="lg-stage">
    @foreach($__slides as $__i => $__s)
      @php
        $__t = (string) ($__s['title'] ?? ''); $__big = '';
        if (preg_match('/^\s*(\d[\d,.]{0,4})\s*(\D.*)$/us', $__t, $__mm)) { $__big = $__mm[1]; $__t = $__mm[2]; }
        $__img = $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null); $__has = $h->img($__img) !== null || $__v;
      @endphp
      <div @class(['lg-slide', 'on' => $__i === 0, 'pic' => $__has, 'num' => $__big !== '']) data-slide @if($__i > 0) aria-hidden="true" @endif>
        @if($__big !== '')<b class="big" aria-hidden="true">{{ $__big }}</b>@endif
        <div class="tx">
          @if($__i === 0)<h1>@if($__big !== '')<span class="sr-only">{{ $__s['title'] }}</span><span aria-hidden="true">{{ $__t }}</span>@else{{ $__t }}@endif</h1>
          @else<p class="h1">@if($__big !== '')<span class="sr-only">{{ $__s['title'] }}</span><span aria-hidden="true">{{ $__t }}</span>@else{{ $__t }}@endif</p>@endif
          @if(($__s['subtitle'] ?? '') !== '')<p class="sub">{{ $__s['subtitle'] }}</p>@endif
          @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
        </div>
        @if($__has)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__img, 'k_sizes' => '(max-width:768px) 100vw, 380px', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])@if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif</div>@endif
      </div>
    @endforeach
    </div>
  </div>
  <div class="lg-line">
    <div class="wrap">
      <svg viewBox="0 0 1200 160" preserveAspectRatio="none" aria-hidden="true"><path pathLength="1" d="{{ $__d }}"/></svg>
      @if($__n > 1)<div class="lg-pg" style="--n:{{ $__n }}">@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) style="--y:{{ $__pts[$__i][1] }}"><span>{{ $__s['title'] ?? '' }}</span></button>@endforeach</div>@endif
    </div>
  </div>
</section>
