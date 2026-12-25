{{-- 守夜 · 号召：圆角大面板，画面压暗 --}}
<section class="nw-cta">
  <div class="wrap"><div class="pn" data-rv>
    <div class="bg">@include('themes::_kit._img', ['k_src' => $props['background_image'] ?? null, 'k_kind' => 'wide', 'k_sizes' => '1240px', 'k_n' => 1])</div>
    <h2>{{ $props['title'] ?? '' }}</h2>
    @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
  </div></div>
</section>
