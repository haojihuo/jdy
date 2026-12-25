{{-- 户型 · 服务：一排页签，点一个换一屏；没有脚本时依次排开 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); $__n = count($__list); @endphp
<section @class(['fp-tabs', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div data-tabs>
      @if($__n > 1)<div class="bar">@foreach($__list as $__i => $__it)<button type="button" data-tab @class(['on' => $__i === 0])>{{ $__it['name'] ?? '' }}</button>@endforeach</div>@endif
      @foreach($__list as $__i => $__it)
        <article @class(['pn', 'on' => $__i === 0]) @if($__n > 1) data-pane @endif>
          <div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_kind' => 'wide', 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:900px) 100vw, 62vw', 'k_n' => $__i])</div>
          <div class="tx"><h3>@include('themes::floor-plan._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif @include('themes::floor-plan._m', ['a_it' => $__it])</div>
        </article>
      @endforeach
    </div>
  </div>
</section>
