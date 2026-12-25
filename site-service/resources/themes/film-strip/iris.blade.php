{{-- 胶片 · 号召：滚到这里，光圈打开、铺满 --}}
<section class="fs-iris">
  <div class="wrap" data-rv="fade">
    <h2>{{ $props['title'] ?? '' }}</h2>
    @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
  </div>
  <div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'] ?? null, 'k_kind' => 'wide', 'k_alt' => '', 'k_sizes' => '100vw', 'k_n' => 2])</div>
</section>
