{{-- 钢脊 · 产品：大小不一的照片墙 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12));
  $__n = count($__list);
  // 每排 4 格，保证最后一排不缺角
  $__span = function ($i) use ($__n) {
      if ($__n === 1) { return 'w4'; }
      if ($__n === 2 || $__n === 4) { return 'w2'; }
      if ($__n % 2 === 1) { return $i === 0 ? 'big' : (($__n === 3 || (in_array($__n, [7, 11], true) && $i >= $__n - 2)) ? 'w2' : 'w1'); }
      return in_array($__n, [6, 10], true) && $i < 2 ? 'w2' : 'w1';
  };
@endphp
<section @class(['sr-prod', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="sr-mosaic">
      @foreach($__list as $__i => $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); @endphp
        <article class="k-pic k-zoom {{ $__span($__i) }}" data-rv>
          @include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 100vw, 660px', 'k_n' => $__i])
          <div class="tx">
            @if(($__it['image'] ?? '') === '' && ($__it['icon'] ?? '') !== '')<i class="ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</i>@endif
            <h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['name'] ?? '' }}</a>@else{{ $__it['name'] ?? '' }}@endif</h3>
            @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
          </div>
        </article>
      @endforeach
    </div>
  </div>
</section>
