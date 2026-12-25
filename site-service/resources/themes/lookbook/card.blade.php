{{-- 画册 · 号召：大图一角贴一张卡片 --}}
<section class="lk-cta">
  <div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'] ?? null, 'k_kind' => 'wide', 'k_alt' => '', 'k_sizes' => '100vw', 'k_n' => 3])</div>
  <div class="wrap"><div class="cd" data-rv>
    <h2>{{ $props['title'] ?? '' }}</h2>
    @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
  </div></div>
</section>
