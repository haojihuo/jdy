{{-- 合作伙伴单个 logo（p_it） --}}
@php
  $__u = $h->url($p_it['url'] ?? ($p_it['link'] ?? null));
  $__lg = $h->img($p_it['logo'] ?? null);
@endphp
@if($__u)<a class="s-plogo" href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener nofollow" @endif>@else<div class="s-plogo">@endif
  @if($__lg)<img src="{{ $__lg['src'] }}" alt="{{ $p_it['name'] ?? '' }}" loading="lazy" decoding="async">@else<span>{{ $p_it['name'] ?? '' }}</span>@endif
@if($__u)</a>@else</div>@endif
