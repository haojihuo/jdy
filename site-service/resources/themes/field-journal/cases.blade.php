{{-- 田野志 · 案例：一大一小交替 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); @endphp
<section @class(['fj-cases', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="fj-pairs">
      @foreach($__list as $__i => $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
          $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== ''));
        @endphp
        <article class="k-zoom">
          <div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_kind' => in_array($__i % 4, [0, 3], true) ? 'wide' : 'card', 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 720px', 'k_n' => $__i])</div>
          <h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
