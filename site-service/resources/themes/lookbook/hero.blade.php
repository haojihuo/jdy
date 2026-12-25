{{-- 画册 · 首屏：左页大图顶到边，右页一行细字，右下角小图是下一页，点它就翻过去 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
@endphp
<section @class(['k-hero', 'lk-hero', 'n1' => $__n < 2]) data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(4, min(10, (int) ($props['interval'] ?? 6))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  @foreach($__slides as $__i => $__s)
    <div @class(['sl', 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
      <div class="lg-p k-pic">
        @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'card', 'k_sizes' => '(max-width:768px) 100vw, 58vw', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
        @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
      </div>
      <div class="tx">
        @if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif
        @if(($__s['subtitle'] ?? '') !== '')<p>{{ $__s['subtitle'] }}</p>@endif
        @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'k-link'])
      </div>
      @if($__n > 1)
        @php $__nx = $__slides[($__i + 1) % $__n]; @endphp
        <div class="sm-p k-pic k-zoom">@include('themes::_kit._img', ['k_src' => $__nx['image'] ?? null, 'k_sizes' => '(max-width:768px) 30vw, 20vw', 'k_alt' => '', 'k_eager' => $__i === 0, 'k_n' => $__i + 1])</div>
      @endif
    </div>
  @endforeach
  @if($__n > 1)
    <button class="nx" type="button" data-next aria-label="下一页"></button>
    <div class="pg">@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) aria-label="第 {{ $__i + 1 }} 页"></button>@endforeach</div>
  @endif
</section>
