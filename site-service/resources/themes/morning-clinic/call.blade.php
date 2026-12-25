{{-- 晨诊 · 号召：电话号码写得很大 --}}
@php $__ph = $site['contact']['phone'] ?? ''; $__tel = $h->tel($__ph); @endphp
<section class="mc-call">
  <div class="wrap"><div class="box">
    <div class="tx" data-rv>
      <h2>{{ $props['title'] ?? '' }}</h2>
      @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
      @if($__tel)<a class="num" href="{{ $__tel }}">{{ $__ph }}</a>@endif
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
    </div>
    <div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'] ?? null, 'k_n' => 1, 'k_sizes' => '(max-width:768px) 100vw, 560px'])</div>
  </div></div>
</section>
