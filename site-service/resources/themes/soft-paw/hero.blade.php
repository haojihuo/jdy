{{-- 圆乎乎 · 首屏：一大团圆图，旁边几个小圆是别的图，点一下换过来；四周漂着小图形 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
@endphp
<section class="k-hero sp-hero" data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(4, min(10, (int) ($props['interval'] ?? 6))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  @foreach($__slides as $__i => $__s)
    @php $__l = mb_strlen((string) ($__s['title'] ?? '')); @endphp
    <div @class(['sl', 'c' . ($__i % 4), 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
      <div class="blob k-pic">
        @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'card', 'k_sizes' => '(max-width:768px) 96vw, 56vw', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
        @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
      </div>
      <div class="wrap"><div class="tx">
        @if($__i === 0)<h1 @class(['m' => $__l > 10, 's' => $__l > 18])>{{ $__s['title'] ?? '' }}</h1>@else<p @class(['h1', 'm' => $__l > 10, 's' => $__l > 18])>{{ $__s['title'] ?? '' }}</p>@endif
        @if(($__s['subtitle'] ?? '') !== '')<p>{{ $__s['subtitle'] }}</p>@endif
        @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
      </div></div>
    </div>
  @endforeach
  <div class="fl" aria-hidden="true">
    <svg class="f1" viewBox="0 0 60 60"><ellipse cx="30" cy="40" rx="15" ry="12"/><ellipse cx="11" cy="26" rx="6" ry="8"/><ellipse cx="23" cy="14" rx="6" ry="9"/><ellipse cx="38" cy="14" rx="6" ry="9"/><ellipse cx="50" cy="26" rx="6" ry="8"/></svg>
    <svg class="f2" viewBox="0 0 80 40"><path d="M16 13a9 9 0 1 1 9-9l1 10h28l1-10a9 9 0 1 1 9 9 9 9 0 1 1-9 14v-1H25v1a9 9 0 1 1-9-14z" transform="translate(0 5)"/></svg>
    <svg class="f3" viewBox="0 0 40 70"><path d="M15 2h10v6l5 6v4H10v-4l5-6zM8 22h24v36a8 8 0 0 1-8 8h-8a8 8 0 0 1-8-8z"/></svg>
    <i class="f4"></i><i class="f5"></i>
  </div>
  @if($__n > 1)
  <div class="pk">@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) aria-label="{{ $__s['title'] ?? '' }}"><span class="k-pic">@include('themes::_kit._img', ['k_src' => $__s['image'] ?? null, 'k_alt' => '', 'k_sizes' => '110px', 'k_eager' => true, 'k_n' => $__i])</span></button>@endforeach</div>
  @endif
</section>
