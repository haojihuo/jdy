{{-- 新闻列表 · 左大右小（第一条做头条大图，其余右侧日期块列表） --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))));
  $__sd = (bool) ($props['show_date'] ?? true);
  $__ss = (bool) ($props['show_summary'] ?? true);
  $__si = (bool) ($props['show_image'] ?? true);
@endphp
@php
  $__top = $__list[0] ?? null;
  $__rest = array_slice($__list, 1);
@endphp
<section @class(['s-news', 'v-feature', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <div class="s-news-ft">
      @if($__top)
        @php($__tu = $h->url($__top['url'] ?? ($__top['link'] ?? null)))
        <article class="big">
          @if($__si)<div class="pic">@include('sections::_shared.img', ['i_src' => $__top['image'] ?? null, 'i_alt' => '', 'i_sizes' => '(max-width:768px) 100vw, 600px', 'i_cls' => '', 'i_label' => '新闻配图', 'i_eager' => false])</div>@endif
          <h3>@if($__tu)<a href="{{ $__tu }}">{{ $__top['title'] ?? '' }}</a>@else{{ $__top['title'] ?? '' }}@endif</h3>
          @if($__ss && ($__top['summary'] ?? '') !== '')<p>{{ $h->text($__top['summary'], 120) }}</p>@endif
        </article>
      @endif
      <ul>
        @foreach($__rest as $__it)
          @php($__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)))
          <li>
            @if($__sd && $h->date($__it['date'] ?? null) !== '')<time datetime="{{ $h->date($__it['date']) }}"><b>{{ $h->date($__it['date'], 'd') }}</b>{{ $h->date($__it['date'], 'Y-m') }}</time>@endif
            <div>
              <h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
              @if($__ss && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 60) }}</p>@endif
            </div>
          </li>
        @endforeach
      </ul>
    </div>
    @include('sections::_shared.more', ['m_btn' => $props['more'] ?? []])
  </div>
</section>
