{{-- 首屏大图 · 单图 + 标语（只用第一张幻灯片） --}}
@php
  $__s = ($props['slides'] ?? [])[0] ?? [];
  $__hh = max(300, min(800, (int) ($props['height'] ?? 520)));
  $__ov = max(0, min(80, (int) ($props['overlay'] ?? 35)));
  $__al = ($props['align'] ?? 'left') === 'center' ? 'center' : 'left';
@endphp
<section class="s-hero v-single align-{{ $__al }}" style="--hh:{{ $__hh }}px;--ov:{{ $__ov / 100 }}">
  <div @class(['s-slide', 'on', 'has-img' => $h->img($__s['image'] ?? null) !== null])>
    @include('sections::hero._slide', ['sl_slide' => $__s, 'sl_first' => true])
  </div>
</section>
