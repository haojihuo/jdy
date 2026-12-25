{{-- 画册 · 新闻：头一条带大图，其余几条是一列小字 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4)))));
  $__sd = (bool) ($props['show_date'] ?? true); $__ss = (bool) ($props['show_summary'] ?? true); $__si = (bool) ($props['show_image'] ?? true);
  $__f = $__si && $h->img($__list[0]['image'] ?? null) !== null;
@endphp
<section @class(['lk-no', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['gd', 'f' => $__f])>
      @foreach($__list as $__i => $__it)
        <article @class(['k-zoom', 'hd' => $__f && $__i === 0]) data-rv>
          @if($__si && $h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_kind' => $__i === 0 ? 'wide' : 'card', 'k_sizes' => $__i === 0 ? '(max-width:768px) 100vw, 46vw' : '110px'])</div>@endif
          <div class="tx">
            <p class="mt">@if($__sd && $h->date($__it['date'] ?? null) !== '')<time datetime="{{ $h->date($__it['date']) }}">{{ $h->date($__it['date'], 'Y.m.d') }}</time>@endif @if(($__it['category'] ?? '') !== '')<em>{{ $__it['category'] }}</em>@endif</p>
            <h3>@include('themes::lookbook._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
            @if($__ss && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 100) }}</p>@endif
          </div>
        </article>
      @endforeach
    </div>
  </div>
</section>
