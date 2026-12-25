{{-- 清样 · 项目：一份能折叠的检测项目表，第一项打开；用浏览器自带的折叠，没有脚本也能开合 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); @endphp
<section @class(['cs-items', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="ls">
      @foreach($__list as $__i => $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); $__pic = $h->img($__it['image'] ?? null) !== null; @endphp
        <details name="cs-{{ $section['id'] ?? 'items' }}" @if($__i === 0) open @endif>
          <summary><span aria-hidden="true">{{ $__i + 1 }}</span><h3>{{ $__it['name'] ?? '' }}</h3><i aria-hidden="true"></i></summary>
          <div @class(['bd', 'pic' => $__pic])>
            @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_kind' => 'wide', 'k_sizes' => '(max-width:768px) 100vw, 900px'])</div>
            @elseif(($__it['icon'] ?? '') !== '')<div class="ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</div>@endif
            <div>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
            @if($__u)<a class="k-link" href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ ($props['link_text'] ?? '') !== '' ? $props['link_text'] : '了解更多' }}<span class="sr-only">{{ $__it['name'] ?? '' }}</span></a>@endif</div>
          </div>
        </details>
      @endforeach
    </div>
  </div>
</section>
