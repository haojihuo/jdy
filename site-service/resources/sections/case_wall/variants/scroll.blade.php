{{-- 案例墙 · 横向滚动 --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))));
@endphp
<section @class(['s-cases', 'v-scroll', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <div class="hs" data-hs>
      <button class="hs-btn prev" type="button" aria-label="向左滚动">‹</button>
      <div class="hs-track" tabindex="0" aria-label="{{ $props['title'] ?? '案例' }}">
        @foreach($__list as $__it)
          @include('sections::case_wall._card', ['c_it' => $__it, 'c_logo' => (bool) ($props['show_logo'] ?? false), 'c_tag' => (bool) ($props['show_tag'] ?? true)])
        @endforeach
      </div>
      <button class="hs-btn next" type="button" aria-label="向右滚动">›</button>
    </div>
    @include('sections::_shared.more', ['m_btn' => $props['more'] ?? []])
  </div>
</section>
