{{-- 卷宗 · 图文：左边条号和标题，右边正文分两栏，图压在正文下面 --}}
<section @class(['cf-essay', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap cf-g">
    <div class="cf-l">@include('themes::_kit._title')</div>
    <div class="cf-tx">
      <div data-rv="fade"><div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>@include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])</div>
      @if($h->img($props['image'] ?? null))<div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $props['image'], 'k_kind' => 'wide', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 100vw, 1000px'])</div>@endif
    </div>
  </div>
</section>
