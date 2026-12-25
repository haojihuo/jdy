{{-- 画册 · 产品：大大小小错开放，不排格子 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); $__any = count(array_filter($__list, fn ($x) => $h->img($x['image'] ?? null) !== null)) > 0; @endphp
<section @class(['lk-col', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div @class(['gd', 'txt' => !$__any, 'one' => count($__list) === 1])>
      @foreach($__list as $__i => $__it)
        <article class="k-zoom">
          @if($__any)<div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_kind' => $__i % 6 === 3 ? 'wide' : 'card', 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => $__i % 6 === 3 ? '(max-width:768px) 100vw, 62vw' : '(max-width:768px) 70vw, 38vw', 'k_n' => $__i])</div>@endif
          <div class="tx"><h3>@include('themes::lookbook._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif @include('themes::lookbook._m', ['a_it' => $__it])</div>
        </article>
      @endforeach
    </div>
  </div>
</section>
