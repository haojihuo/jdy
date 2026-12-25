{{-- 户型 · 首屏：左边一张平面图，每张幻灯片是一个房间；点房间，右边换图，下面换字 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
  $__sh = !array_filter($__slides, fn ($s) => mb_strlen((string) ($s['title'] ?? '')) > 11 || mb_strlen((string) ($s['subtitle'] ?? '')) > 60);
  $__nm = function ($t, $i) { $p = preg_split('/[\s，。、！？：,.!?:]+/u', trim((string) $t), 2)[0] ?? ''; return $p !== '' && mb_strlen($p) <= 5 ? $p : '第 ' . ($i + 1) . ' 间'; };
@endphp
<section @class(['k-hero', 'fp-hero', 'n1' => $__n < 2, 'sh' => $__sh]) data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(4, min(10, (int) ($props['interval'] ?? 6))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  @if($__n > 1)
  <div class="plan"><div class="rm r{{ $__n }}">
    @foreach($__slides as $__i => $__s)
      <button type="button" data-dot @class(['on' => $__i === 0]) aria-label="{{ $__s['title'] ?? '' }}"><svg viewBox="0 0 100 100" aria-hidden="true">@include('themes::floor-plan._art', ['f_t' => (string) ($__s['title'] ?? '')])</svg><span>{{ $__nm($__s['title'] ?? '', $__i) }}</span></button>
    @endforeach
  </div></div>
  @endif
  @foreach($__slides as $__i => $__s)
    <div @class(['sl', 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
      <div class="k-pic">
        @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'card', 'k_sizes' => '(max-width:768px) 100vw, 54vw', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
        @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
      </div>
      <div class="tx">
        @if($__i === 0)<h1 @class(['s' => mb_strlen((string) ($__s['title'] ?? '')) > 16])>{{ $__s['title'] ?? '' }}</h1>@else<p @class(['h1', 's' => mb_strlen((string) ($__s['title'] ?? '')) > 16])>{{ $__s['title'] ?? '' }}</p>@endif
        @if(($__s['subtitle'] ?? '') !== '')<p>{{ $__s['subtitle'] }}</p>@endif
        @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
      </div>
    </div>
  @endforeach
</section>
