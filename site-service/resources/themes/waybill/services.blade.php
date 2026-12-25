{{-- 运单 · 业务：贴在纸箱上的面单，照片高矮错开，底下一条条码 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); $__n = count($__list); @endphp
<section @class(['wb-box', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="gd c{{ $__n % 3 === 0 ? 3 : ($__n === 1 ? 1 : ($__n % 2 === 0 ? 2 : 3)) }}">
      @foreach($__list as $__i => $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); $__pic = $h->img($__it['image'] ?? null) !== null; @endphp
        <article class="k-zoom" data-rv>
          <header><span aria-hidden="true">{{ sprintf('%02d', $__i + 1) }}</span><h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['name'] ?? '' }}</a>@else{{ $__it['name'] ?? '' }}@endif</h3></header>
          @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_kind' => 'wide', 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 100vw, 900px'])</div>
          @elseif(($__it['icon'] ?? '') !== '')<i class="ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</i>@endif
          @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif @if($__u && ($props['link_text'] ?? '') !== '')<span class="mo">{{ $props['link_text'] }}</span>@endif
          <div class="bc" aria-hidden="true"></div>
        </article>
      @endforeach
    </div>
  </div>
</section>
