{{-- 圆乎乎 · 服务：一颗颗泡泡，有大有小，高低错开 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); $__n = count($__list); @endphp
<section @class(['sp-bub', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="gd c{{ $__n % 4 === 0 ? 4 : ($__n % 3 === 0 || $__n > 4 ? 3 : $__n) }}">
      @foreach($__list as $__i => $__it)
        <article class="t{{ $__i % 4 }}" data-rv="zoom">
          <div class="bb"><div class="k-pic">@if($h->img($__it['image'] ?? null))@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 44vw, 340px'])@elseif(($__it['icon'] ?? '') !== '')<i class="ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</i>@else<b>{{ mb_substr((string) ($__it['name'] ?? ''), 0, 1) }}</b>@endif</div></div>
          <h3>@include('themes::soft-paw._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>
          @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
          @include('themes::soft-paw._m', ['a_it' => $__it])
        </article>
      @endforeach
    </div>
  </div>
</section>
