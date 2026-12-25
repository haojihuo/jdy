{{-- 起伏 · 号召：一句大字，按钮和字一样大 --}}
<section class="bp-shout s-pad">
  <div class="wrap">
    <h2 @class(['m' => mb_strlen((string) ($props['title'] ?? '')) > 12, 's' => mb_strlen((string) ($props['title'] ?? '')) > 22]) data-rv="left">{{ $props['title'] ?? '' }}</h2>
    <div class="lo">
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
      @if(($props['subtitle'] ?? '') !== '')<p data-rv>{{ $props['subtitle'] }}</p>@endif
      @if($h->img($props['background_image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_kind' => 'wide', 'k_alt' => '', 'k_sizes' => '(max-width:768px) 92vw, 420px'])</div>@endif
    </div>
  </div>
</section>
