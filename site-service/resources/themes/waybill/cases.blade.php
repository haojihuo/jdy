{{-- 运单 · 案例：一排可以横着滑的车票，左边照片，右边撕线后面是票根 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 8))))); $__n = count($__list); @endphp
<section @class(['wb-ticket', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">@include('themes::_kit._title', ['k_more' => $props['more'] ?? []])</div>
  <div class="hs" data-hs>
    <div class="hs-track" tabindex="0" aria-label="{{ ($props['title'] ?? '') !== '' ? $props['title'] : '案例' }}">
      @foreach($__list as $__i => $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); @endphp
        <article class="k-zoom">
          <div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => '(max-width:768px) 82vw, 440px', 'k_n' => $__i])@php $__lg = ($props['show_logo'] ?? false) ? $h->img($__it['logo'] ?? null) : null; @endphp @if($__lg)<img class="lg" src="{{ $__lg['src'] }}" alt="{{ $__it['client'] ?? '' }}" loading="lazy" height="28">@endif</div>
          <div class="tx">
            <h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
            @if($props['show_tag'] ?? true)<dl>@foreach(['client', 'tag', 'year'] as $__f)@if(($__it[$__f] ?? '') !== '')<dd>{{ $__it[$__f] }}</dd>@endif @endforeach</dl>@endif
          </div>
        </article>
      @endforeach
    </div>
    @if($__n > 2)<div class="wrap ctl"><button class="hs-btn prev" type="button" aria-label="向左滚动"><svg viewBox="0 0 24 24"><path d="M20 12H5M11 6l-6 6 6 6"/></svg></button><button class="hs-btn next" type="button" aria-label="向右滚动"><svg viewBox="0 0 24 24"><path d="M4 12h15M13 6l6 6-6 6"/></svg></button></div>@endif
  </div>
</section>
