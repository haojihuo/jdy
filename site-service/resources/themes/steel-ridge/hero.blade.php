{{-- 钢脊 · 首屏：全屏大图，标题压左下角，底部一排页签切换 --}}
@php
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, 6));
  $__ov = max(0, min(80, (int) ($props['overlay'] ?? 35)));
  $__al = ($props['align'] ?? 'left') === 'center' ? 'center' : 'left';
  $__v = $section['variant'] === 'video' ? $h->media($props['video'] ?? null) : null;
  $__one = $section['variant'] !== 'carousel';
  if ($__one) { $__slides = array_slice($__slides, 0, 1); }
@endphp
<section class="k-hero sr-hero align-{{ $__al }}" data-over data-later style="--ov:{{ $__ov / 100 }}" @if(!$__one) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(3, min(10, (int) ($props['interval'] ?? 5))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  @foreach($__slides as $__i => $__s)
    @php
      $__src = $__v || $section['variant'] === 'video' ? ($props['poster'] ?? null) : ($__s['image'] ?? null);
      $__im = $h->img($__src);
      $__tc = $__s['text_color'] ?? 'auto';
      $__dark = $__im && ($__tc === 'dark' || ($__tc !== 'light' && ($__im['text'] ?? '') === 'dark'));
    @endphp
    <div @class(['sr-slide', 'on' => $__i === 0, 'tx-dark' => $__dark]) data-slide @if($__i > 0) aria-hidden="true" @endif>
      <div class="sr-bg">
        @include('themes::_kit._img', ['k_src' => $__src, 'k_kind' => 'wide', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
        @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
      </div>
      <div class="wrap">
        <div class="sr-tx">
          @if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif
          @if(($__s['subtitle'] ?? '') !== '')<p class="sub">{{ $__s['subtitle'] }}</p>@endif
          @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
        </div>
      </div>
    </div>
  @endforeach
  @if(count($__slides) > 1)
    <div class="sr-tabs"><div class="wrap">
      @foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) aria-label="第 {{ $__i + 1 }} 张"><b>{{ sprintf('%02d', $__i + 1) }}</b><span>{{ $__s['title'] ?? '' }}</span></button>@endforeach
    </div></div>
  @endif
</section>
