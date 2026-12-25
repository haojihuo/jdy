{{-- 号召横幅 · 通栏背景 --}}
@php
  $__b = $props['button'] ?? [];
  $__bh = $h->url($__b['link'] ?? null);
  $__bg = $h->img($props['background_image'] ?? null);
@endphp
<section @class(['s-cta', 'v-banner', 'has-img' => $__bg !== null])>
  @if(!empty($__bg['mobile']))<picture><source media="(max-width:768px)" srcset="{{ $__bg['mobile'] }}"><img class="s-cta-bg" src="{{ $__bg['src'] }}" alt="" loading="lazy" decoding="async"></picture>@elseif($__bg)<img class="s-cta-bg" src="{{ $__bg['src'] }}"@if($__bg['srcset']) srcset="{{ $__bg['srcset'] }}" sizes="100vw"@endif alt="" loading="lazy" decoding="async">@endif
  <div class="wrap">
    <h2>{{ $props['title'] ?? '' }}</h2>
    @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
    @if(($__b['text'] ?? '') !== '' && $__bh)<a class="btn" href="{{ $__bh }}" @if($h->isExternal($__bh)) target="_blank" rel="noopener" @endif>{{ $__b['text'] }}</a>@endif
  </div>
</section>
