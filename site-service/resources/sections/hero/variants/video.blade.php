{{-- 首屏大图 · 视频背景（静音循环；用户偏好减少动态时只显示封面） --}}
@php
  $__s = ($props['slides'] ?? [])[0] ?? [];
  $__hh = max(300, min(800, (int) ($props['height'] ?? 520)));
  $__ov = max(0, min(80, (int) ($props['overlay'] ?? 35)));
  $__al = ($props['align'] ?? 'left') === 'center' ? 'center' : 'left';
  $__v = $h->media($props['video'] ?? null);
  $__po = $h->img($props['poster'] ?? null);
  // 有视频时画面深浅不知道：只有明确选「深色字」才用；没有视频、只有平台素材封面时按封面深浅
  $__t = $__s['text_color'] ?? 'auto';
  $__cls = ['lib' => ! $__v && isset($__po['text']), 'tx-dark' => $__t === 'dark' || ($__t !== 'light' && ! $__v && ($__po['text'] ?? '') === 'dark')];
@endphp
<section class="s-hero v-video align-{{ $__al }}" style="--hh:{{ $__hh }}px;--ov:{{ $__ov / 100 }}">
  <div @class(['s-slide', 'on', 'has-img' => $__v || $__po] + $__cls)>
    @if($__v)
      <video class="s-hero-bg" autoplay muted loop playsinline preload="metadata" @if($__po) poster="{{ $__po['src'] }}" @endif aria-hidden="true"><source src="{{ $__v }}" type="video/mp4"></video>
    @elseif(!empty($__po['mobile']))
      <picture style="--nb:{{ \App\SiteLibrary\HeroTone::scrims($__po['bg'], $__cls['tx-dark'], $__ov)['nav'] }}"><source media="(max-width:768px)" srcset="{{ $__po['mobile'] }}"><img class="s-hero-bg" src="{{ $__po['src'] }}" alt="" fetchpriority="high"@if(($__po['focus_y'] ?? 50) !== 50) style="--fy:{{ $__po['focus_y'] }}%"@endif></picture>
    @elseif($__po)
      <img class="s-hero-bg" src="{{ $__po['src'] }}" alt="" fetchpriority="high">
    @endif
    @include('sections::hero._slide', ['sl_slide' => array_merge($__s, ['image' => null]), 'sl_first' => true, 'sl_back' => $__v ? null : $__po])
  </div>
</section>
