{{-- 胶片 · 首屏：一条胶片，正中一格最大；点旁边的格子，它就走到中间 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
  $__pic = fn ($s, $i, $e) => ['k_src' => $__video ? ($props['poster'] ?? null) : ($s['image'] ?? null), 'k_kind' => 'card', 'k_sizes' => '(max-width:768px) 80vw, 50vw', 'k_alt' => $e ? ($s['image_alt'] ?? '') : '', 'k_eager' => $e && $i === 0, 'k_n' => $i];
@endphp
<section @class(['k-hero', 'fs-hero', 'n1' => $__n < 2]) data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(4, min(10, (int) ($props['interval'] ?? 6))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  <div class="film"><div class="tr">
    @if($__n > 1)<div class="fr gh" aria-hidden="true"><div class="k-pic">@include('themes::_kit._img', $__pic($__slides[$__n - 1], $__n - 1, false))</div></div>@endif
    @foreach($__slides as $__i => $__s)
      <div @class(['fr', 'on' => $__i === 0]) @if($__n > 1) data-slide @endif>
        <div class="k-pic">@include('themes::_kit._img', $__pic($__s, $__i, true))@if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif</div>
        @if($__n > 1)<button type="button" data-dot aria-label="{{ $__s['title'] ?? '' }}"></button>@endif
      </div>
    @endforeach
    @if($__n > 1)<div class="fr gh" aria-hidden="true"><div class="k-pic">@include('themes::_kit._img', $__pic($__slides[0], 0, false))</div></div>@endif
  </div></div>
  <div class="txs">
    @foreach($__slides as $__i => $__s)
      <div class="ti">
        @if($__i === 0)<h1 @class(['s' => mb_strlen((string) ($__s['title'] ?? '')) > 14])>{{ $__s['title'] ?? '' }}</h1>@else<p @class(['h1', 's' => mb_strlen((string) ($__s['title'] ?? '')) > 14])>{{ $__s['title'] ?? '' }}</p>@endif
        <div class="rt">@if(($__s['subtitle'] ?? '') !== '')<p>{{ $__s['subtitle'] }}</p>@endif @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])</div>
      </div>
    @endforeach
  </div>
</section>
