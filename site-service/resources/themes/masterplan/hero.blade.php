{{-- 总图 · 首屏：上面一张俯瞰大图，右边像电梯按钮一样的楼层条，点哪层看哪张；标题写在图下面 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
@endphp
<section @class(['k-hero', 'mp-hero', 'one' => $__n < 2]) data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(5, min(10, (int) ($props['interval'] ?? 7))) }}" @endif aria-label="首屏">
  <div class="mp-stage">
    @foreach($__slides as $__i => $__s)
      <div @class(['mp-slide', 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
        <div class="k-pic">
          @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'wide', 'k_sizes' => $__n > 1 ? '(max-width:768px) 100vw, 82vw' : '100vw', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
          @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
        </div>
        <div class="tx">
          @if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif
          <div>@if(($__s['subtitle'] ?? '') !== '')<p class="sub">{{ $__s['subtitle'] }}</p>@endif
          @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])</div>
        </div>
      </div>
    @endforeach
    @if($__n > 1)<div class="mp-lift">@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) style="order:{{ $__n - $__i }}"><i>{{ $__i + 1 }}F</i><span>{{ $__s['title'] ?? '' }}</span></button>@endforeach</div>@endif
  </div>
</section>
