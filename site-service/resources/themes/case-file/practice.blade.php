{{-- 卷宗 · 业务：条款式编号，一项一行 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); @endphp
<section @class(['cf-prac', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap cf-g">
    <div class="cf-l">@include('themes::_kit._title')</div>
    <ol class="cf-num">
      @foreach($__list as $__it)
        <li data-rv="fade">
          <h3>@include('themes::case-file._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>
          <div>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif @include('themes::case-file._m', ['m_it' => $__it])</div>
          @if($h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 88px, 160px'])</div>@endif
        </li>
      @endforeach
    </ol>
  </div>
</section>
