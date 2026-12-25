{{-- 发布 · 首屏：左上标题、右上说明，下面一个占满的软件窗口；窗口的页签就是每张的标题 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
@endphp
<section class="k-hero rn-hero" data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(5, min(10, (int) ($props['interval'] ?? 7))) }}" @endif aria-label="首屏">
  <div class="wrap">
    <div class="rn-stage">
    <div class="rn-tabs" aria-hidden="{{ $__n > 1 ? 'false' : 'true' }}"><i></i><i></i><i></i>@if($__n > 1)@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0])><span>{{ $__s['title'] ?? '' }}</span></button>@endforeach @endif</div>
    @foreach($__slides as $__i => $__s)
      @php $__img = $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null); @endphp
      <div @class(['rn-slide', 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
        <div class="tx">
          @if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif
          <div>@if(($__s['subtitle'] ?? '') !== '')<p class="sub">{{ $__s['subtitle'] }}</p>@endif
          @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])</div>
        </div>
        <div class="win">
          @if($h->img($__img) || $__v)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__img, 'k_kind' => 'wide', 'k_sizes' => '(max-width:1400px) 100vw, 1320px', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])@if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif</div>
          @else @include('themes::release-note._ui', ['ui_k' => $__i])@endif
        </div>
      </div>
    @endforeach
    </div>
  </div>
</section>
