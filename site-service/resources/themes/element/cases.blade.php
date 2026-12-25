{{-- 元素 · 案例：照片格和色格交错的棋盘 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); $__n = count($__list); @endphp
<section @class(['el-chess', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">@include('themes::_kit._title', ['k_more' => $props['more'] ?? []])</div>
  <div @class(['gd', 'one' => $__n === 1])>
    @foreach($__list as $__i => $__it)
      @php
        $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
        $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== ''));
      @endphp
      <article class="k-zoom m{{ $__i % 6 }}">
        <div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => '(max-width:768px) 50vw, 420px', 'k_n' => $__i])@php $__lg = ($props['show_logo'] ?? false) ? $h->img($__it['logo'] ?? null) : null; @endphp @if($__lg)<img class="lg" src="{{ $__lg['src'] }}" alt="{{ $__it['client'] ?? '' }}" loading="lazy" height="28">@endif</div>
        <div class="tx" data-rv="fade"><h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
        @if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif</div>
      </article>
    @endforeach
  </div>
</section>
