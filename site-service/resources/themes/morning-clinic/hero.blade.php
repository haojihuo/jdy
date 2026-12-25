{{-- 晨诊 · 首屏：左边说清楚，右边一张大圆角图，图上压一张看诊信息卡（时间、电话、地址） --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
  $__c = $site['contact'] ?? [];
  $__tel = $h->tel($__c['phone'] ?? null);
@endphp
<section @class(['k-hero', 'mc-hero', 'mid' => ($props['align'] ?? 'left') === 'center']) data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(5, min(10, (int) ($props['interval'] ?? 6))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  <div class="wrap">
    <div class="mc-stage">
    @foreach($__slides as $__i => $__s)
      <div @class(['mc-slide', 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
        <div class="tx">
          @if($__i === 0)<h1>{{ $__s['title'] ?? '' }}</h1>@else<p class="h1">{{ $__s['title'] ?? '' }}</p>@endif
          @if(($__s['subtitle'] ?? '') !== '')<p class="sub">{{ $__s['subtitle'] }}</p>@endif
          <div class="go">@include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])</div>
        </div>
        <div class="k-pic">
          @include('themes::_kit._img', ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_sizes' => '(max-width:768px) 100vw, 700px', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i])
          @if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif
        </div>
      </div>
    @endforeach
    @if($__n > 1)<div class="mc-pg">@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) aria-label="第 {{ $__i + 1 }} 张"></button>@endforeach</div>@endif
    </div>
    @if(($__c['hours'] ?? '') !== '' || $__tel || ($__c['address'] ?? '') !== '')
    <dl class="mc-info">
      @if($__tel)<div class="t"><dt>预约电话</dt><dd><a href="{{ $__tel }}">{{ $__c['phone'] }}</a></dd></div>@endif
      @if(($__c['hours'] ?? '') !== '')<div><dt>开门时间</dt><dd>{{ $__c['hours'] }}</dd></div>@endif
      @if(($__c['address'] ?? '') !== '')<div><dt>地址</dt><dd>{{ $__c['address'] }}</dd></div>@endif
    </dl>
    @endif
  </div>
</section>
