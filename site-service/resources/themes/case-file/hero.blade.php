{{-- 卷宗 · 首屏：一句话占满。客户填了图就在标题下放一条横幅，没填就不留空，后面几张的标题当作条款排在线下面 --}}
@php
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__f = $__slides[0] ?? [];
  $__len = mb_strlen((string) ($__f['title'] ?? ''));
  $__video = $section['variant'] === 'video';
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
  $__pics = $__video ? (($h->img($props['poster'] ?? null) || $__v) ? [['image' => $props['poster'] ?? null, 'image_alt' => '']] : []) : array_values(array_filter($__slides, fn ($s) => $h->img($s['image'] ?? null) !== null));
  $__cn = ['一', '二', '三', '四', '五', '六'];
@endphp
<section @class(['k-hero', 'cf-hero', 'mid' => $__len > 16, 'long' => $__len > 26, 'solo' => count($__slides) < 2]) aria-label="首屏">
  <div class="wrap">
    <h1>{{ $__f['title'] ?? '' }}</h1>
    <div class="cf-lead">
      @if(($__f['subtitle'] ?? '') !== '')<p>{{ $__f['subtitle'] }}</p>@endif
      @include('themes::_kit._btn', ['k_btn' => $__f['button'] ?? [], 'k_cls' => 'btn'])
    </div>
    @if($__pics)
    <div class="cf-band">
      @foreach($__pics as $__i => $__s)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__s['image'] ?? null, 'k_kind' => count($__pics) === 1 ? 'wide' : 'card', 'k_sizes' => count($__pics) === 1 ? '(max-width:768px) 100vw, 1280px' : '(max-width:768px) 80vw, ' . (int) ceil(1300 / count($__pics)) . 'px', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])@if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4"></video>@endif</div>@endforeach
    </div>
    @endif
    @if(count($__slides) > 1)
    <ol class="cf-more n{{ count($__slides) - 1 }}">
      @foreach($__slides as $__i => $__s)
        @continue($__i === 0)
        <li><i aria-hidden="true">{{ $__cn[$__i - 1] }}</i><div><h2>{{ $__s['title'] ?? '' }}</h2>@if(($__s['subtitle'] ?? '') !== '')<p>{{ $__s['subtitle'] }}</p>@endif @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'k-link'])</div></li>
      @endforeach
    </ol>
    @endif
  </div>
</section>
