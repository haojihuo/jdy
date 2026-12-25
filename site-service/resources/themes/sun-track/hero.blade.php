{{-- 日轨 · 首屏：照片收在圆里，外圈是日轨，轨道上的点切换照片；滚动时圆铺满整屏。
     --k 取 0 就是完整的静态样子（圆形照片加深色字），所以没有脚本、减少动态、手机都停在 0，不留空白的长滚动 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
@endphp
<section class="k-hero st-hero k-pin" data-later data-prog="pin" @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(4, min(10, (int) ($props['interval'] ?? 6))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  <div class="stg">
    @foreach($__slides as $__i => $__s)
      <div @class(['sl', 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
        <div class="ph">
          @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'wide', 'k_sizes' => '100vw', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
          @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
        </div>
        <div class="wrap"><div class="tx">
          @if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif
          @if(($__s['subtitle'] ?? '') !== '')<p class="sb">{{ $__s['subtitle'] }}</p>@endif
          @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
        </div></div>
      </div>
    @endforeach
    <div class="orb">
      @if($__n > 1)@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) style="--i:{{ $__i }}" aria-label="第 {{ $__i + 1 }} 张"></button>@endforeach
      @else<b aria-hidden="true"></b>@endif
    </div>
  </div>
</section>
