{{-- 日轨 · 业务：左边一列大字，指到哪项右边换哪张图；没有脚本时每项连图带字依次排开 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); $__n = count($__list); @endphp
<section @class(['st-serv', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt', 'many' => $__n > 6])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div @class(['tb', 'one' => $__n < 2]) data-tabs="hover">
      @if($__n > 1)<div class="ls">@foreach($__list as $__i => $__it)<button type="button" data-tab @class(['on' => $__i === 0])>{{ $__it['name'] ?? '' }}</button>@endforeach</div>@endif
      <div class="ps">
        @foreach($__list as $__i => $__it)
          @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); $__pic = $h->img($__it['image'] ?? null) !== null; @endphp
          <article data-pane @class(['on' => $__i === 0, 'np' => !$__pic])>
            @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 92vw, 620px'])</div>
            @elseif(($__it['icon'] ?? '') !== '')<i class="ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</i>@endif
            <div class="tx"><h3>{{ $__it['name'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
            @if($__u)<a class="k-link" href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ ($props['link_text'] ?? '') !== '' ? $props['link_text'] : '了解更多' }}<span class="sr-only">{{ $__it['name'] ?? '' }}</span></a>@endif</div>
          </article>
        @endforeach
      </div>
    </div>
  </div>
</section>
