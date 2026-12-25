{{-- 钢脊 · 号召：整幅照片加黄色按钮 --}}
<section class="sr-cta">
  <div class="bg" data-plx>@include('themes::_kit._img', ['k_src' => $props['background_image'] ?? null, 'k_kind' => 'wide', 'k_n' => 1])</div>
  <div class="wrap" data-rv>
    <div><h2>{{ $props['title'] ?? '' }}</h2>@if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
  </div>
</section>
