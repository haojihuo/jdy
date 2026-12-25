{{-- 图片：k_src 图；k_kind wide 横图（手机换竖图）/ card 竖图或小卡片；k_sizes 显示宽度；k_alt 说明；k_eager 首屏第一张；k_n 没图时花纹的序号 --}}
@php
  $__i = $h->img($k_src ?? null);
  $__set = isset($__i['sets']['m'], $__i['sets']['pc']) ? $__i['sets'] : null;
  $__sz = $k_sizes ?? '100vw';
  $__card = ($k_kind ?? 'card') === 'card';
  $__fy = (int) ($__i['focus_y'] ?? 50);
@endphp
@if($__i && $__set && !$__card)
<picture class="k-img"><source media="(max-width:768px)" srcset="{{ $__set['phone'] ?? $__set['m'] }}" sizes="100vw"><img src="{{ $__i['src'] }}" srcset="{{ $__set['pc'] }}" sizes="{{ $__sz }}" alt="{{ $k_alt ?? '' }}" style="--fy:{{ $__fy }}%" @if(!empty($k_eager))fetchpriority="high"@else loading="lazy" fetchpriority="low"@endif decoding="async"></picture>
@elseif($__i && $__set)
<picture class="k-img"><source media="(max-width:768px)" srcset="{{ $__set['phone'] ?? $__set['m'] }}" sizes="{{ $__sz }}"><img src="{{ $__i['mobile'] ?? $__i['src'] }}" srcset="{{ $__set['m'] }}" sizes="{{ $__sz }}" alt="{{ $k_alt ?? '' }}" @if(!empty($k_eager))fetchpriority="high"@else loading="lazy"@endif decoding="async"></picture>
@elseif($__i)
<img class="k-img" src="{{ $__i['src'] }}"@if($__i['srcset']) srcset="{{ $__i['srcset'] }}" sizes="{{ $__sz }}"@endif alt="{{ $k_alt ?? '' }}" @if(!empty($k_eager))fetchpriority="high"@else loading="lazy"@endif decoding="async">
@else
<div class="k-img k-ph n{{ ((int) ($k_n ?? 0)) % 4 }}" aria-hidden="true"></div>
@endif
