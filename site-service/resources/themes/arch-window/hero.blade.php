{{-- 窗景 · 首屏：一扇拱窗，往下滚打开成整屏；标题跨在窗框上，窗外是深字，窗里是白字 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
  $__sz = fn ($t) => match (true) { mb_strlen((string) $t) <= 10 => 'a', mb_strlen((string) $t) <= 16 => 'b', default => 'c' };
@endphp
<section class="k-hero aw-hero k-pin" data-prog="pin" data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(5, min(10, (int) ($props['interval'] ?? 7))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  <div class="pin" style="--ov:{{ max(0, min(80, (int) ($props['overlay'] ?? 0))) / 100 }}">
    @foreach($__slides as $__i => $__s)
      <div @class(['sl', $__sz($__s['title'] ?? ''), 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
        @if($__i === 0)<h1 class="ti">{{ $__s['title'] ?? '' }}</h1>@else<p class="ti h1">{{ $__s['title'] ?? '' }}</p>@endif
        <div class="win">
          @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'wide', 'k_sizes' => '100vw', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
          @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
          <p class="ti" aria-hidden="true">{{ $__s['title'] ?? '' }}</p>
        </div>
        @if(($__s['subtitle'] ?? '') !== '' || ($__s['button']['text'] ?? '') !== '')
        <div class="nt">
          @if(($__s['subtitle'] ?? '') !== '')<p>{{ $__s['subtitle'] }}</p>@endif
          @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
        </div>
        @endif
      </div>
    @endforeach
    @if($__n > 1)<div class="pg">@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) aria-label="第 {{ $__i + 1 }} 张"></button>@endforeach</div>@endif
  </div>
</section>
