{{-- 运单 · 图文：照片上压一张便条纸，纸角盖一个邮戳 --}}
<section @class(['wb-note', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="k-pic" data-rv="fade">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => 'wide', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => '(max-width:900px) 100vw, 1000px'])</div>
    <div class="tx" data-rv>
      <svg class="pm" viewBox="0 0 170 110" aria-hidden="true"><circle cx="54" cy="55" r="50"/><circle cx="54" cy="55" r="36"/><path d="M28 55h52M54 29v52M100 26q9-9 18 0t18 0 18 0 14 0M106 45q9-9 18 0t18 0 18 0 8 0M106 64q9-9 18 0t18 0 18 0 8 0M100 83q9-9 18 0t18 0 18 0 14 0"/></svg>
      @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
      @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
      <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
    </div>
  </div>
</section>
