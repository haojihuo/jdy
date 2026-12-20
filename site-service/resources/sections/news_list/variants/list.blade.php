{{-- 新闻列表 · 图文列表 --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))));
  $__sd = (bool) ($props['show_date'] ?? true);
  $__ss = (bool) ($props['show_summary'] ?? true);
  $__si = (bool) ($props['show_image'] ?? true);
@endphp
<section @class(['s-news', 'v-list', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <ul class="s-news-list">
      @foreach($__list as $__it)
        @php($__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)))
        <li @class(['noimg' => !$__si])>
          @if($__si)<div class="pic">@include('sections::_shared.img', ['i_src' => $__it['image'] ?? null, 'i_alt' => '', 'i_sizes' => '(max-width:768px) 34vw, 240px', 'i_cls' => '', 'i_label' => '新闻配图', 'i_eager' => false])</div>@endif
          <div class="tx">
            <h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
            @if($__ss && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 110) }}</p>@endif
            @if($__sd && $h->date($__it['date'] ?? null) !== '')<time datetime="{{ $h->date($__it['date']) }}">{{ $h->date($__it['date']) }}</time>@endif
          </div>
        </li>
      @endforeach
    </ul>
    @include('sections::_shared.more', ['m_btn' => $props['more'] ?? []])
  </div>
</section>
