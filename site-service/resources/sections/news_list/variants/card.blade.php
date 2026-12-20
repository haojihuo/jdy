{{-- 新闻列表 · 卡片 --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))));
  $__sd = (bool) ($props['show_date'] ?? true);
  $__ss = (bool) ($props['show_summary'] ?? true);
  $__si = (bool) ($props['show_image'] ?? true);
@endphp
<section @class(['s-news', 'v-card', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <div class="s-news-cards">
      @foreach($__list as $__it)
        @php($__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)))
        <article class="s-news-card">
          @if($__si)<div class="pic">@include('sections::_shared.img', ['i_src' => $__it['image'] ?? null, 'i_alt' => '', 'i_sizes' => '(max-width:768px) 100vw, 360px', 'i_cls' => '', 'i_label' => '新闻配图', 'i_eager' => false])</div>@endif
          <div class="tx">
            @if($__sd && $h->date($__it['date'] ?? null) !== '')<time datetime="{{ $h->date($__it['date']) }}">{{ $h->date($__it['date']) }}@if(($__it['category'] ?? '') !== '') · {{ $__it['category'] }}@endif</time>@endif
            <h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
            @if($__ss && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 80) }}</p>@endif
          </div>
        </article>
      @endforeach
    </div>
    @include('sections::_shared.more', ['m_btn' => $props['more'] ?? []])
  </div>
</section>
