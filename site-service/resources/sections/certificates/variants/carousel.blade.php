{{-- 资质证书 · 轮播（横向滑动） --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(40, (int) ($props['limit'] ?? 8))));
@endphp
<section @class(['s-certs', 'v-carousel', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <div class="hs" data-hs>
      <button class="hs-btn prev" type="button" aria-label="向左滚动">‹</button>
      <div class="hs-track" tabindex="0" aria-label="{{ $props['title'] ?? '资质证书' }}">
        @foreach($__list as $__it)
          @include('sections::certificates._item', ['ct_it' => $__it, 'ct_zoom' => (bool) ($props['zoom'] ?? true)])
        @endforeach
      </div>
      <button class="hs-btn next" type="button" aria-label="向右滚动">›</button>
    </div>
  </div>
</section>
