{{-- 资质证书 · 画廊 --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(40, (int) ($props['limit'] ?? 8))));
  $__n = max(3, min(5, (int) ($props['per_row'] ?? 4)));
@endphp
<section @class(['s-certs', 'v-gallery', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <div class="s-certs-grid" style="--n:{{ $__n }}">
      @foreach($__list as $__it)
        @include('sections::certificates._item', ['ct_it' => $__it, 'ct_zoom' => (bool) ($props['zoom'] ?? true)])
      @endforeach
    </div>
  </div>
</section>
