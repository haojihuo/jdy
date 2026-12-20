{{-- 首屏大图：单张幻灯片内容（sl_slide 幻灯片、sl_index 序号、sl_first 是否首张） --}}
@php
  $__im = $h->img($sl_slide['image'] ?? null);
  $__btn = $sl_slide['button'] ?? [];
  $__bh = $h->url($__btn['link'] ?? null);
@endphp
@if($__im)<img class="s-hero-bg" src="{{ $__im['src'] }}"@if($__im['srcset']) srcset="{{ $__im['srcset'] }}" sizes="100vw"@endif alt="{{ $sl_slide['image_alt'] ?? '' }}" @if($sl_first)fetchpriority="high"@else loading="lazy"@endif decoding="async">@endif
<div class="wrap">
  <div class="s-hero-tx">
    @if($sl_first)<h1>{{ $sl_slide['title'] ?? '' }}</h1>@else<p class="h1">{{ $sl_slide['title'] ?? '' }}</p>@endif
    @if(($sl_slide['subtitle'] ?? '') !== '')<p class="sub">{{ $sl_slide['subtitle'] }}</p>@endif
    @if(($__btn['text'] ?? '') !== '' && $__bh)<a class="btn" href="{{ $__bh }}" @if($h->isExternal($__bh)) target="_blank" rel="noopener" @endif>{{ $__btn['text'] }} <span aria-hidden="true">→</span></a>@endif
  </div>
</div>
