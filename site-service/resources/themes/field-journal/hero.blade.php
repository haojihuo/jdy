{{-- 田野志 · 首屏：右边竖幅大照片，竖排宋体标题压在照片边上，左下角放说明和下一张 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
  // 短标题竖排，按标点分列；长标题横排
  $__cols = fn ($t) => preg_split('/[，。、,\s]+/u', trim((string) $t), -1, PREG_SPLIT_NO_EMPTY) ?: [];
  $__vert = function ($t) use ($__cols) { $c = $__cols($t); return $c !== [] && count($c) <= 3 && max(array_map('mb_strlen', $c)) <= 8 && preg_match('/[A-Za-z0-9]{2,}/', (string) $t) !== 1; };
@endphp
<section class="k-hero fj-hero" data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(5, min(10, (int) ($props['interval'] ?? 7))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  @foreach($__slides as $__i => $__s)
    <div @class(['fj-slide', 'on' => $__i === 0, 'vert' => $__vert($__s['title'] ?? '')]) data-slide @if($__i > 0) aria-hidden="true" @endif>
      <div class="k-pic">
        @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'wide', 'k_sizes' => '(max-width:768px) 100vw, 66vw', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
        @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
      </div>
      <div class="tt">
        @if($__i === 0)<h1 aria-label="{{ $__s['title'] ?? '' }}">@else<p class="h1" aria-label="{{ $__s['title'] ?? '' }}">@endif
        @if($__vert($__s['title'] ?? ''))@foreach($__cols($__s['title']) as $__c)<span>{{ $__c }}</span>@endforeach @else{{ $__s['title'] ?? '' }}@endif
        @if($__i === 0)</h1>@else</p>@endif
      </div>
      <div class="nt">
        @if(($__s['subtitle'] ?? '') !== '')<p class="sub">{{ $__s['subtitle'] }}</p>@endif
        @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
      </div>
    </div>
  @endforeach
  @if($__n > 1)
    <div class="fj-pg">@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) aria-label="第 {{ $__i + 1 }} 张"></button>@endforeach</div>
  @endif
</section>
