{{-- 起伏 · 首屏：标题按停顿拆成几行，撑满整屏，一行实字一行空心字，照片做成药丸嵌在字旁边 --}}
@php
  $__video = $section['variant'] === 'video';
  $__slides = array_values(array_slice($props['slides'] ?? [], 0, $section['variant'] === 'carousel' ? 6 : 1));
  $__n = count($__slides);
  $__v = $__video ? $h->media($props['video'] ?? null) : null;
  $__cut = function ($t) {
    $o = [];
    foreach (preg_split('/[\s，。、！？；：,.!?;:]+/u', trim((string) $t), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $p) {
      $l = mb_strlen($p); $k = max(1, (int) ceil($l / 8)); $w = (int) ceil($l / $k);
      for ($i = 0; $i < $l; $i += $w) { $o[] = mb_substr($p, $i, $w); }
    }
    return $o;
  };
@endphp
<section class="k-hero bp-hero" data-later @if($__n > 1) data-carousel @if($props['autoplay'] ?? true) data-autoplay @endif data-interval="{{ max(4, min(10, (int) ($props['interval'] ?? 6))) }}" aria-roledescription="carousel" @endif aria-label="首屏">
  @foreach($__slides as $__i => $__s)
    @php
      $__ls = $__cut($__s['title'] ?? ''); $__big = count($__ls) <= 3 && !preg_match('/[A-Za-z0-9]{4,}/', (string) ($__s['title'] ?? ''));
      $__at = count($__ls) > 1 ? 1 : 0;
      $__pic = ['k_src' => $__video ? ($props['poster'] ?? null) : ($__s['image'] ?? null), 'k_kind' => 'wide', 'k_sizes' => $__big ? '(max-width:768px) 100vw, 40vw' : '(max-width:768px) 100vw, 50vw', 'k_alt' => $__s['image_alt'] ?? '', 'k_eager' => $__i === 0, 'k_n' => $__i];
      $__tag = $__i === 0 ? 'h1' : 'p';
    @endphp
    <div @class(['sl', 'c' . ($__i % 3), 'big' => $__big, 'on' => $__i === 0]) data-slide @if($__i > 0) aria-hidden="true" @endif>
      @if($__big)
        <{{ $__tag }} class="h1" aria-label="{{ $__s['title'] ?? '' }}" style="--l:{{ max(1, count($__ls)) }}">
          @foreach($__ls as $__j => $__t)
            <span @class(['ln', 'o' => $__j % 2 === 1, 'im' => $__j === $__at]) style="--c:{{ max(3, mb_strlen($__t)) }}">@if($__j === $__at)<span class="k-pic">@include('themes::_kit._img', $__pic)@if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif</span>@endif<b>{{ $__t }}</b></span>
          @endforeach
        </{{ $__tag }}>
      @else
        <div class="two"><{{ $__tag }} class="h1">{{ $__s['title'] ?? '' }}</{{ $__tag }}><span class="k-pic">@include('themes::_kit._img', $__pic)@if($__v)<video class="k-video" autoplay muted loop playsinline preload="none" aria-hidden="true"><source src="{{ $__v }}" type="video/mp4" media="(min-width:769px)"></video>@endif</span></div>
      @endif
      <div class="nt">
        @if(($__s['subtitle'] ?? '') !== '')<p>{{ $__s['subtitle'] }}</p>@endif
        @include('themes::_kit._btn', ['k_btn' => $__s['button'] ?? [], 'k_cls' => 'btn'])
      </div>
    </div>
  @endforeach
  @if($__n > 1)<div class="pg">@foreach($__slides as $__i => $__s)<button type="button" data-dot @class(['on' => $__i === 0]) aria-label="第 {{ $__i + 1 }} 张"></button>@endforeach</div>@endif
</section>
