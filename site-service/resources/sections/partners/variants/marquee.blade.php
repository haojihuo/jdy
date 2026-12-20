{{-- 合作伙伴 · 滚动条（CSS 动画，内容复制一份做无缝循环；复制份对读屏隐藏） --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 48);
  $__sp = max(20, min(120, (int) ($props['speed'] ?? 40)));
@endphp
<section @class(['s-partners', 'v-marquee', 's-pad', 'gray' => (bool) ($props['grayscale'] ?? true), 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
  </div>
  <div class="s-mq">
    <div class="s-mq-track" style="--sp:{{ $__sp }}s">
      <div class="s-mq-set">@foreach($__list as $__it)@include('sections::partners._logo', ['p_it' => $__it])@endforeach</div>
      <div class="s-mq-set" aria-hidden="true" inert>@foreach($__list as $__it)@include('sections::partners._logo', ['p_it' => $__it])@endforeach</div>
    </div>
  </div>
</section>
