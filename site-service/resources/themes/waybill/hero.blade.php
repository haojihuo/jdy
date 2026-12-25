{{-- 运单 · 首屏：一张大运单。抬头是站点连成的路线，点哪站换哪张；下面是标题、照片、备注和按钮 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
@endphp
<section class="k-hero wb-hero" data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(4, min(10, (int) ($props['interval'] ?? 6))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  <div class="bill">
    <div class="hd">
      <div @class(['rt', 'solo' => $__n < 2])>
        @if($__n > 1)
          @foreach($__slides as $__i => $__s)
            <button type="button" data-dot @class(['on' => $__i === 0])><i>{{ $__i === 0 ? '起' : ($__i === $__n - 1 ? '终' : $__i) }}</i><span>{{ $h->text(($__s['image_alt'] ?? '') !== '' ? $__s['image_alt'] : ($__s['title'] ?? ''), 9) }}</span></button>
          @endforeach
        @else<i aria-hidden="true"></i><i aria-hidden="true"></i>@endif
      </div>
      <div class="bc" aria-hidden="true"></div>
    </div>
    <div class="bd">
      @foreach($__slides as $__i => $__s)
        <div @class(['sl', 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
          <div class="tt">@if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif</div>
          <div class="k-pic">
            @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'card', 'k_sizes' => '(max-width:768px) 100vw, 560px', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
            @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
          </div>
          <div class="nt">@if(($__s['subtitle'] ?? '') !== '')<p>{{ $__s['subtitle'] }}</p>@endif</div>
          <div class="go">@include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])</div>
        </div>
      @endforeach
    </div>
  </div>
</section>
