{{-- 田野志 · 号召：整幅照片，右下角一张白纸 --}}
<section class="fj-cta">
  <div class="bg" data-plx>@include('themes::_kit._img', ['k_src' => $props['background_image'] ?? null, 'k_kind' => 'wide', 'k_n' => 2])</div>
  <div class="cd" data-rv>
    <h2>{{ $props['title'] ?? '' }}</h2>
    @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
  </div>
</section>
