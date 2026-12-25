{{-- 窗景 · 新闻：两栏短讯，日期写得又细又大 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4)))));
  $__sd = (bool) ($props['show_date'] ?? true); $__si = (bool) ($props['show_image'] ?? true);
@endphp
<section @class(['aw-notes', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['gd', 'one' => count($__list) === 1])>
      @foreach($__list as $__it)
        <article data-rv>
          @if($__sd && $h->date($__it['date'] ?? null) !== '')<time datetime="{{ $h->date($__it['date']) }}">{{ $h->date($__it['date'], 'n.j') }}</time>@endif
          <div class="tx"><h3>@include('themes::arch-window._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 90) }}</p>@endif @if(($__it['category'] ?? '') !== '')<em>{{ $__it['category'] }}</em>@endif</div>
          @if($__si && $h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_sizes' => '120px'])</div>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
