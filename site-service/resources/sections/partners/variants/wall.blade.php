{{-- 合作伙伴 · logo 墙 --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 48);
  $__n = max(3, min(8, (int) ($props['per_row'] ?? 6)));
@endphp
<section @class(['s-partners', 'v-wall', 's-pad', 'gray' => (bool) ($props['grayscale'] ?? true), 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <div class="s-plogos" style="--n:{{ $__n }}">
      @foreach($__list as $__it)
        @include('sections::partners._logo', ['p_it' => $__it])
      @endforeach
    </div>
  </div>
</section>
