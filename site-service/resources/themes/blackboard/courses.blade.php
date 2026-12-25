{{-- 板书 · 课程：一本一本的作业本，封面贴着标签 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); @endphp
<section @class(['bb-cs', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ul class="c{{ count($__list) > 4 ? (count($__list) % 4 === 0 ? 4 : 3) : count($__list) }}">
      @foreach($__list as $__i => $__it)
        <li data-rv class="b{{ $__i % 6 }}">
          <div class="bb-lb"><h3>@include('themes::blackboard._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif @include('themes::blackboard._m', ['m_it' => $__it])</div>
          @if($h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 100vw, 400px'])</div>@endif
        </li>
      @endforeach
    </ul>
  </div>
</section>
