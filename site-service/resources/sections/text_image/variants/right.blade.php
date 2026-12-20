{{-- 图文介绍 · 右图左文 --}}
@php
  $__b = $props['button'] ?? [];
  $__bh = $h->url($__b['link'] ?? null);
@endphp
<section @class(['s-ti', 'v-right', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap s-ti-row">
    <div class="s-ti-pic">@include('sections::_shared.img', ['i_src' => $props['image'] ?? null, 'i_alt' => $props['image_alt'] ?? '', 'i_sizes' => '(max-width:768px) 100vw, 546px', 'i_cls' => '', 'i_label' => '公司照片', 'i_eager' => false])</div>
    <div class="s-ti-tx">
      @if(($props['subtitle'] ?? '') !== '')<small>{{ $props['subtitle'] }}</small>@endif
      @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
      <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
      @if(($__b['text'] ?? '') !== '' && $__bh)<a class="btn-o" href="{{ $__bh }}" @if($h->isExternal($__bh)) target="_blank" rel="noopener" @endif>{{ $__b['text'] }}</a>@endif
    </div>
  </div>
</section>
