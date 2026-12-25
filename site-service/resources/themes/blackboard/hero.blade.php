{{-- 板书 · 首屏：一整面黑板，左边板书、右边贴着照片；底下粉笔槽里是每张的标题 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
@endphp
<section @class(['k-hero', 'bb-hero', 'bb-board', 'one' => $__n < 2]) data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(5, min(10, (int) ($props['interval'] ?? 7))) }}" @endif aria-label="首屏">
  <div class="wrap">
    <div class="bb-stage">
    @foreach($__slides as $__i => $__s)
      <div @class(['bb-slide', 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
        <div class="tx">
          @if($__i === 0)<h1 aria-label="{{ $__s['title'] ?? '' }}">@include('themes::blackboard._head', ['hd_t' => $__s['title'] ?? ''])</h1>@else<p class="h1" aria-label="{{ $__s['title'] ?? '' }}">@include('themes::blackboard._head', ['hd_t' => $__s['title'] ?? ''])</p>@endif
          @if(($__s['subtitle'] ?? '') !== '')<p class="sub">{{ $__s['subtitle'] }}</p>@endif
          <div class="go">@include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])</div>
        </div>
        <div class="ph"><div class="k-pic">
          @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_sizes' => '(max-width:768px) 86vw, 540px', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
          @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
        </div></div>
      </div>
    @endforeach
    </div>
    @if($__n > 1)<div class="bb-pg">@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0])><i>{{ $__i + 1 }}</i><span>{{ $__s['title'] ?? '' }}</span></button>@endforeach</div>@endif
  </div>
  <div class="bb-tray" aria-hidden="true"><i></i><i></i><i></i><b></b></div>
</section>
