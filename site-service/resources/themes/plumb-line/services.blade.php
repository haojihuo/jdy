{{-- 准绳 · 业务：一行一层，像楼板一样叠上去 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); @endphp
<section @class(['pl-floors', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="fl">
      @foreach($__list as $__i => $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
          $__pic = $h->img($__it['image'] ?? null) !== null;
        @endphp
        <article @class(['pic' => $__pic]) data-rv>
          <h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['name'] ?? '' }}</a>@else{{ $__it['name'] ?? '' }}@endif</h3>
          <p>{{ $__it['desc'] ?? '' }}</p>@if($__u && ($props['link_text'] ?? '') !== '')<span class="mo">{{ $props['link_text'] }}</span>@endif
          @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 100vw, 420px'])</div>
          @elseif(($__it['icon'] ?? '') !== '')<i class="ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</i>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
