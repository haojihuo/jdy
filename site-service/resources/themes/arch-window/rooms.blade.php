{{-- 窗景 · 房间：一面有高有低的窗墙，百叶推开露出窗外的景 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); $__n = count($__list); @endphp
<section class="aw-rooms s-pad">
  <div class="wrap">
    @include('themes::_kit._title')
    <div @class(['row', 'c' . min(4, max(1, $__n % 4 === 1 && $__n > 4 || $__n === 3 || $__n === 6 ? 3 : $__n))])>
      @foreach($__list as $__i => $__it)
        <article>
          <div class="win k-pic k-zoom" data-rv="fade">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => $__n < 3 ? '(max-width:768px) 78vw, 46vw' : '(max-width:768px) 78vw, 30vw', 'k_n' => $__i])@if(($__it['image'] ?? '') === '' && ($__it['icon'] ?? '') !== '')<i class="ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</i>@endif</div>
          <h3>@include('themes::arch-window._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>
          @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
          @include('themes::arch-window._m', ['a_it' => $__it])
        </article>
      @endforeach
    </div>
  </div>
</section>
