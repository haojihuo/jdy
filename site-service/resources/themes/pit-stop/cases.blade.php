{{-- 进站 · 案例：固定一段，照片随滚动横着冲过去。没有脚本、减少动态、手机上就是一条可以左右滑的长条 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 8))))); $__n = count($__list); @endphp
<section @class(['ps-run', 'k-pin' => $__n > 2]) @if($__n > 2) data-prog="pin" @endif>
  <div class="stg">
    <div class="wrap">@include('themes::_kit._title', ['k_more' => $props['more'] ?? []])</div>
    <div class="vp" tabindex="0" aria-label="{{ ($props['title'] ?? '') !== '' ? $props['title'] : '案例' }}">
      <div class="tr">
        @foreach($__list as $__i => $__it)
          @php
            $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
            $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== ''));
          @endphp
          <article class="k-zoom">
            <div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_kind' => 'wide', 'k_alt' => '', 'k_sizes' => '(max-width:768px) 84vw, 1000px', 'k_n' => $__i])@php $__lg = ($props['show_logo'] ?? false) ? $h->img($__it['logo'] ?? null) : null; @endphp @if($__lg)<img class="lg" src="{{ $__lg['src'] }}" alt="{{ $__it['client'] ?? '' }}" loading="lazy" height="28">@endif</div>
            <div class="tx"><h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
            @if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif</div>
          </article>
        @endforeach
      </div>
    </div>
  </div>
</section>
