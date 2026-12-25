{{-- 胶片 · 服务：一张小样表，经过哪格，红笔圈哪格 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); $__n = count($__list); @endphp
<section class="fs-proof s-pad">
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="gd c{{ $__n % 4 === 0 || $__n > 6 && $__n % 3 !== 0 ? 4 : ($__n % 3 === 0 ? 3 : min(4, $__n)) }}">
      @foreach($__list as $__i => $__it)
        <article data-rv="fade">
          <div class="cel"><div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 50vw, 33vw', 'k_n' => $__i])</div><svg viewBox="0 0 300 200" preserveAspectRatio="none" aria-hidden="true"><path pathLength="1" d="M40 60C90 10 230 8 272 66c34 50-24 118-120 122C60 192 6 150 22 92 34 52 100 22 190 26"/></svg></div>
          <h3>@include('themes::film-strip._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>
          @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
          @include('themes::film-strip._m', ['a_it' => $__it])
        </article>
      @endforeach
    </div>
  </div>
</section>
