{{-- 准绳 · 首屏：左边三分之一实底放标题，右边照片被细线分成楼房立面的格子 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
@endphp
<section class="k-hero pl-hero" data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(4, min(10, (int) ($props['interval'] ?? 6))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  @foreach($__slides as $__i => $__s)
    <div @class(['pl-slide', 'on' => $__i === 0, 'first' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
      <div class="tx">
        @if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif
        @if(($__s['subtitle'] ?? '') !== '')<p class="sb">{{ $__s['subtitle'] }}</p>@endif
        @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
      </div>
      <div class="k-pic">
        @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'wide', 'k_sizes' => '(max-width:1100px) 100vw, 1100px', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
        @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
        <div class="sh" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></div>
      </div>
    </div>
  @endforeach
  @if($__n > 1)
    <div class="pl-pg">@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) aria-label="第 {{ $__i + 1 }} 张">{{ $__i + 1 }}</button>@endforeach</div>
  @endif
</section>
