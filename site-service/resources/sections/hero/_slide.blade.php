{{-- 首屏大图：单张幻灯片内容（sl_slide 幻灯片、sl_index 序号、sl_first 是否首张、sl_back 图不在这里画时的平台素材底图） --}}
@php
  $__im = $h->img($sl_slide['image'] ?? null);
  // 平台素材：导航和手机端文字下面垫图自己的底色（library.css 的 --nb / --sb）；别的图没有这两个值
  $__bk = $sl_back ?? $__im;
  $__sc = isset($__bk['bg']) ? \App\SiteLibrary\HeroTone::scrims($__bk['bg'], ($sl_slide['text_color'] ?? 'auto') === 'dark' || (($sl_slide['text_color'] ?? 'auto') !== 'light' && $__bk['text'] === 'dark'), (int) ($__ov ?? 35), ($__al ?? 'left') === 'center') : null;
  $__btn = $sl_slide['button'] ?? [];
  $__bh = $h->url($__btn['link'] ?? null);
@endphp
@if(!empty($__im['mobile']))<picture style="--nb:{{ $__sc['nav'] }}"><source media="(max-width:768px)" srcset="{{ $__im['mobile'] }}"><img class="s-hero-bg" src="{{ $__im['src'] }}" alt="{{ $sl_slide['image_alt'] ?? '' }}" @if($sl_first)fetchpriority="high"@else loading="lazy" fetchpriority="low"@endif decoding="async"@if(($__im['focus_y'] ?? 50) !== 50) style="--fy:{{ $__im['focus_y'] }}%"@endif></picture>@elseif($__im)<img class="s-hero-bg" src="{{ $__im['src'] }}"@if($__im['srcset']) srcset="{{ $__im['srcset'] }}" sizes="100vw"@endif alt="{{ $sl_slide['image_alt'] ?? '' }}" @if($sl_first)fetchpriority="high"@else loading="lazy" fetchpriority="low"@endif decoding="async">@endif
<div class="wrap"@if($__sc) style="--sb:{{ $__sc['text'] }}@if($__sc['desk']);--tb:{{ $__sc['desk'] }}@endif"@endif>
  <div class="s-hero-tx">
    @if($sl_first)<h1>{{ $sl_slide['title'] ?? '' }}</h1>@else<p class="h1">{{ $sl_slide['title'] ?? '' }}</p>@endif
    @if(($sl_slide['subtitle'] ?? '') !== '')<p class="sub">{{ $sl_slide['subtitle'] }}</p>@endif
    @if(($__btn['text'] ?? '') !== '' && $__bh)<a class="btn" href="{{ $__bh }}" @if($h->isExternal($__bh)) target="_blank" rel="noopener" @endif>{{ $__btn['text'] }} <span aria-hidden="true">→</span></a>@endif
  </div>
</div>
