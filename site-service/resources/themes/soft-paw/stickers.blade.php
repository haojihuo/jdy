{{-- 圆乎乎 · 案例：贴纸一样的照片，歪歪地贴着 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); $__n = count($__list); @endphp
<section class="sp-stk s-pad">
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="gd g{{ min(4, max(1, $__n % 4 === 0 ? 4 : ($__n > 4 ? 3 : $__n))) }}">
      @foreach($__list as $__i => $__it)
        @php $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== '')); @endphp
        <article data-rv="zoom"><div class="in">
          <div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => '(max-width:768px) 46vw, 380px', 'k_n' => $__i])</div>
          <h3>@include('themes::soft-paw._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>@include('themes::soft-paw._g', ['a_it' => $__it])
          @if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif
        </div></article>
      @endforeach
    </div>
  </div>
</section>
