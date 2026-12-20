{{-- 首屏大图 · 轮播 --}}
@php
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, 6));
  $__hh = max(300, min(800, (int) ($props['height'] ?? 520)));
  $__ov = max(0, min(80, (int) ($props['overlay'] ?? 35)));
  $__al = ($props['align'] ?? 'left') === 'center' ? 'center' : 'left';
@endphp
<section class="s-hero v-carousel align-{{ $__al }}" style="--hh:{{ $__hh }}px;--ov:{{ $__ov / 100 }}" data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(3, min(10, (int) ($props['interval'] ?? 5))) }}" aria-roledescription="carousel" aria-label="首屏轮播">
  @foreach($__slides as $__i => $__s)
    <div @class(['s-slide', 'on' => $__i === 0, 'has-img' => $h->img($__s['image'] ?? null) !== null]) data-slide @if($__i > 0) aria-hidden="true" @endif aria-roledescription="slide" aria-label="{{ $__i + 1 }} / {{ count($__slides) }}">
      @include('sections::hero._slide', ['sl_slide' => $__s, 'sl_first' => $__i === 0])
    </div>
  @endforeach
  @if(count($__slides) > 1)
    <button class="s-arrow prev" type="button" data-prev aria-label="上一张">‹</button>
    <button class="s-arrow next" type="button" data-next aria-label="下一张">›</button>
    <div class="s-dots">
      @foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) aria-label="第 {{ $__i + 1 }} 张"></button>@endforeach
    </div>
  @endif
</section>
