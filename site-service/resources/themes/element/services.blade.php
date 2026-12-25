{{-- 元素 · 产品：周期表。标题占左上角空位，每格取名字第一个字；指到时翻面，手机上照片和说明直接显示 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); @endphp
<section @class(['el-table', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="gd">
      <div class="hd">@include('themes::_kit._title')</div>
      @foreach($__list as $__i => $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); $__pic = $h->img($__it['image'] ?? null) !== null; @endphp
        <article @class(['m' . ($__i % 6), 'pic' => $__pic]) data-rv="zoom">
          <div class="in">
            <div class="fr"><small aria-hidden="true">{{ $__i + 1 }}</small><b aria-hidden="true">{{ mb_substr((string) ($__it['name'] ?? ''), 0, 1) }}</b><h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['name'] ?? '' }}</a>@else{{ $__it['name'] ?? '' }}@endif</h3></div>
            <div class="bk">@if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 92vw, 340px'])</div>@elseif(($__it['icon'] ?? '') !== '')<i class="ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</i>@endif @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif @if($__u && ($props['link_text'] ?? '') !== '')<span class="mo">{{ $props['link_text'] }}</span>@endif</div>
          </div>
        </article>
      @endforeach
    </div>
  </div>
</section>
