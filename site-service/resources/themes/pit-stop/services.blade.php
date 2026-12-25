{{-- 进站 · 服务：一排斜着的工位，指到哪个哪个撑开；多于六项改成网格，手机上竖着排 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); $__n = count($__list); @endphp
<section @class(['ps-bay', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">@include('themes::_kit._title')</div>
  <div @class(['ln', 'many' => $__n > 6, 'few' => $__n < 3])>
    @foreach($__list as $__i => $__it)
      @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); $__pic = $h->img($__it['image'] ?? null) !== null; @endphp
      <article @class(['np' => !$__pic])>
        <div class="in">
          @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_kind' => 'wide', 'k_sizes' => '(max-width:768px) 100vw, 1000px'])</div>
          @elseif(($__it['icon'] ?? '') !== '')<i class="ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</i>@endif
          <div class="tx"><h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['name'] ?? '' }}</a>@else{{ $__it['name'] ?? '' }}@endif</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif @if($__u && ($props['link_text'] ?? '') !== '')<span class="mo">{{ $props['link_text'] }}</span>@endif</div>
        </div>
      </article>
    @endforeach
  </div>
</section>
