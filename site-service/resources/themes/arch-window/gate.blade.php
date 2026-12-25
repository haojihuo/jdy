{{-- 窗景 · 号召：一扇宽拱门，话写在门里 --}}
<section class="aw-gate s-pad">
  <div class="wrap">
    <div class="door k-pic">
      <div class="bg" data-plx>@include('themes::_kit._img', ['k_src' => $props['background_image'] ?? null, 'k_kind' => 'wide', 'k_alt' => '', 'k_sizes' => '(max-width:1360px) 100vw, 1280px', 'k_n' => 2])</div>
      <div class="tx">
        <h2 data-rv>{{ $props['title'] ?? '' }}</h2>
        @if(($props['subtitle'] ?? '') !== '')<p data-rv>{{ $props['subtitle'] }}</p>@endif
        @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
      </div>
    </div>
  </div>
</section>
