{{-- 零件柜 · 产品：目录册的分格，左图右文带编号 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); @endphp
<section @class(['pb-cat', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="gd">
      @foreach($__list as $__i => $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); $__pic = $h->img($__it['image'] ?? null) !== null; @endphp
        <article data-rv="fade">
          @if($__pic)<div class="k-pic pb-duo">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 32vw, 240px'])</div>
          @else<div class="ic">@include('sections::_shared.icon', ['ic_name' => ($__it['icon'] ?? '') !== '' ? $__it['icon'] : 'gear'])</div>@endif
          <div class="tx">
            <b aria-hidden="true">{{ sprintf('%02d', $__i + 1) }}</b>
            <h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['name'] ?? '' }}</a>@else{{ $__it['name'] ?? '' }}@endif</h3>
            @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
            @if($__u && ($props['link_text'] ?? '') !== '')<span class="mo">{{ $props['link_text'] }}</span>@endif
          </div>
        </article>
      @endforeach
    </div>
  </div>
</section>
