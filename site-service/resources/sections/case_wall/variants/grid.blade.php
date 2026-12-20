{{-- 案例墙 · 网格卡片 --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))));
  $__cols = ((int) ($props['columns'] ?? 3)) === 4 ? 4 : 3;
@endphp
<section @class(['s-cases', 'v-grid', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <div class="s-cases-grid" style="--cols:{{ $__cols }}">
      @foreach($__list as $__it)
        @include('sections::case_wall._card', ['c_it' => $__it, 'c_logo' => (bool) ($props['show_logo'] ?? false), 'c_tag' => (bool) ($props['show_tag'] ?? true)])
      @endforeach
    </div>
    @include('sections::_shared.more', ['m_btn' => $props['more'] ?? []])
  </div>
</section>
