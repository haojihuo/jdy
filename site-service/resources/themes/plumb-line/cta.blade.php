{{-- 准绳 · 号召：一整块安全橙，照片从右边切进来 --}}
@php $__pic = $h->img($props['background_image'] ?? null) !== null; @endphp
<section @class(['pl-cta', 'pic' => $__pic])>
  <div class="tx" data-rv>
    <h2>{{ $props['title'] ?? '' }}</h2>
    @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
  </div>
  @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 520px'])</div>@endif
</section>
