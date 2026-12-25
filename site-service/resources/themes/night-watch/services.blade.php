{{-- 守夜 · 功能：大小不同的卡片拼成一面墙，有图的大、没图的小 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12));
  $__n = count($__list);
  // 6 格一排：前两张 4+2 / 2+4，后面三张一排；剩下的补满整排
  $__rest = max(0, $__n - 4) % 3;
  $__span = function ($i) use ($__n, $__rest) {
      if ($__n < 4) { return $__n === 1 ? 6 : ($__n === 2 ? 3 : 2); }
      if ($i < 4) { return [4, 2, 2, 4][$i]; }
      return $__rest !== 0 && $i >= $__n - $__rest ? ($__rest === 1 ? 6 : 3) : 2;
  };
@endphp
<section @class(['nw-bento', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="gd">
      @foreach($__list as $__i => $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
          $__w = $__span($__i);
          $__pic = $h->img($__it['image'] ?? null) !== null;
        @endphp
        <article @class(['c' . $__w, 'pic' => $__pic, 'k-zoom']) data-rv>
          @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_kind' => $__w >= 4 ? 'wide' : 'card', 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 100vw, ' . ($__w >= 4 ? '820px' : '410px')])</div>@endif
          <div class="tx">
            @if(($__it['icon'] ?? '') !== '')<i class="ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</i>@endif
            <h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['name'] ?? '' }}</a>@else{{ $__it['name'] ?? '' }}@endif</h3>
            @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
          </div>
        </article>
      @endforeach
    </div>
  </div>
</section>
