{{-- 卷宗 · 经办事项：一排卷宗袋，左上角露出标签 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6)))));
  $__hs = $section['variant'] === 'scroll';
@endphp
<section @class(['cf-files', 'cf-wide', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['hs' => $__hs]) @if($__hs) data-hs @endif>
    <div @class(['hs-track' => $__hs, 'grid' => !$__hs, 'c' . min(5, count($__list)) => !$__hs]) @if($__hs) tabindex="0" aria-label="{{ $props['title'] ?? '' }}" @endif>
      @foreach($__list as $__i => $__it)
        <article data-rv>
          <b class="tab">{{ ($__it['tag'] ?? '') !== '' && ($props['show_tag'] ?? true) ? $__it['tag'] : sprintf('%02d', $__i + 1) }}</b>
          <div class="in">
            @include('themes::case-file._l', ['l_it' => $__it])
            <h3>@include('themes::case-file._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
            <dl>@if(($__it['client'] ?? '') !== '')<div><dt>当事人</dt><dd>{{ $__it['client'] }}</dd></div>@endif @if(($__it['year'] ?? '') !== '')<div><dt>年份</dt><dd>{{ $__it['year'] }}</dd></div>@endif</dl>
            @if($h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 420px', 'k_n' => $__i])</div>@endif
          </div>
        </article>
      @endforeach
    </div>
    @if($__hs)<button class="hs-btn prev" type="button" aria-label="向左滚动">←</button><button class="hs-btn next" type="button" aria-label="向右滚动">→</button>@endif
    </div>
  </div>
</section>
