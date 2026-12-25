{{-- 田野志 · 产品：三列高低错开的竖幅照片 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); @endphp
<section @class(['fj-prod', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="fj-stagger">
      @foreach($__list as $__i => $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); @endphp
        <article class="k-zoom">
          <div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 100vw, 410px', 'k_n' => $__i])@if(($__it['image'] ?? '') === '' && ($__it['icon'] ?? '') !== '')<i class="ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</i>@endif</div>
          <h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['name'] ?? '' }}</a>@else{{ $__it['name'] ?? '' }}@endif</h3>
          @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
