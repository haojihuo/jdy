{{-- 户型 · 案例：照片像一套房里的几个房间，中间用墙隔开 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); $__n = count($__list);
  $__rest = $__n % 4; $__cut = $__n - $__rest;
  $__cls = function ($i) use ($__rest, $__cut) { if ($i < $__cut) return ['a', 'c', 'c', 'b'][$i % 4]; $j = $i - $__cut; return [1 => ['d'], 2 => ['b', 'b'], 3 => ['b', 'c', 'c']][$__rest][$j]; };
@endphp
<section @class(['fp-house', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="gd">
      @foreach($__list as $__i => $__it)
        @php $__c = $__cls($__i); $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== '')); @endphp
        <article class="k-zoom {{ $__c }}">
          <div class="k-pic">@if(!$h->img($__it['image'] ?? null))@include('themes::floor-plan._plan', ['f_i' => $__i])@else @include('themes::_kit._img', ['k_src' => $__it['image'], 'k_kind' => $__c === 'c' ? 'card' : 'wide', 'k_alt' => '', 'k_sizes' => $__c === 'c' ? '(max-width:768px) 50vw, 25vw' : '(max-width:768px) 100vw, 50vw', 'k_n' => $__i])@endif</div>
          <div class="tx"><h3>@include('themes::floor-plan._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>@include('themes::floor-plan._g', ['a_it' => $__it])@if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif</div>
        </article>
      @endforeach
    </div>
  </div>
</section>
