{{-- 长桌 · 首屏：中间挂一排竖写的菜牌，两边错落放图；点哪块牌子，哪张图提到前面 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
  $__sz = fn ($t) => match (true) { mb_strlen((string) $t) <= 7 => 'a', mb_strlen((string) $t) <= 10 => 'b', mb_strlen((string) $t) <= 16 => 'c', default => 'd' };
@endphp
<section @class(['k-hero', 'lt-hero', 'n' . min(3, $__n)]) data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(4, min(10, (int) ($props['interval'] ?? 6))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  <div class="tags">
    @foreach($__slides as $__i => $__s)
      <div @class(['tag', $__sz($__s['title'] ?? '')])>
        @if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif
        @if($__n > 1)<button type="button" data-dot @class(['on' => $__i === 0]) aria-label="{{ $__s['title'] ?? '' }}"></button>@endif
      </div>
    @endforeach
  </div>
  @foreach($__slides as $__i => $__s)
    <div @class(['sl', 'p' . ($__i % 3), 'ex' => $__i > 2, 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
      <div class="k-pic">
        @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => $__n === 1 ? 'wide' : 'card', 'k_sizes' => $__n === 1 ? '(max-width:768px) 100vw, 58vw' : '(max-width:768px) 100vw, 26vw', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
        @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
      </div>
      <div class="nt">
        @if(($__s['subtitle'] ?? '') !== '')<p>{{ $__s['subtitle'] }}</p>@endif
        @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
      </div>
    </div>
  @endforeach
</section>
