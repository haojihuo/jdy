{{-- 首屏大图 · 视频背景（静音循环；用户偏好减少动态时只显示封面） --}}
@php
  $__s = ($props['slides'] ?? [])[0] ?? [];
  $__hh = max(300, min(800, (int) ($props['height'] ?? 520)));
  $__ov = max(0, min(80, (int) ($props['overlay'] ?? 35)));
  $__al = ($props['align'] ?? 'left') === 'center' ? 'center' : 'left';
  $__v = $h->media($props['video'] ?? null);
  $__po = $h->img($props['poster'] ?? null);
@endphp
<section class="s-hero v-video align-{{ $__al }}" style="--hh:{{ $__hh }}px;--ov:{{ $__ov / 100 }}">
  <div @class(['s-slide', 'on', 'has-img' => $__v || $__po])>
    @if($__v)
      <video class="s-hero-bg" autoplay muted loop playsinline preload="metadata" @if($__po) poster="{{ $__po['src'] }}" @endif aria-hidden="true"><source src="{{ $__v }}" type="video/mp4"></video>
    @elseif($__po)
      <img class="s-hero-bg" src="{{ $__po['src'] }}" alt="" fetchpriority="high">
    @endif
    @include('sections::hero._slide', ['sl_slide' => array_merge($__s, ['image' => null]), 'sl_first' => true])
  </div>
</section>
