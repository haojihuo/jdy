{{-- 子页面模板 · 详情页（新闻/案例/公示/招聘的单条记录）
     传入：$page、$crumbs、$record = {title, date, category, cover, body（富文本，S1 已过滤）, meta[[label,value]], attachments[{title,url}], prev{title,url}, next{title,url}, back{title,url}} --}}
@php
  $__r = is_array($record ?? null) ? $record : [];
  $__meta = array_slice(is_array($__r['meta'] ?? null) ? $__r['meta'] : [], 0, 12);
  $__att = array_slice(is_array($__r['attachments'] ?? null) ? $__r['attachments'] : [], 0, 20);
  $__back = $__r['back'] ?? [];
  $__bu = $h->url($__back['url'] ?? null);
@endphp
@include('site-pages::_banner')
<div class="s-detail s-pad">
  <div class="wrap">
    <article class="s-article">
      <header>
        <h2>{{ $__r['title'] ?? '' }}</h2>
        <p class="meta">
          @if($h->date($__r['date'] ?? null) !== '')<time datetime="{{ $h->date($__r['date']) }}">{{ $h->date($__r['date']) }}</time>@endif
          @if(($__r['category'] ?? '') !== '')<span>{{ $__r['category'] }}</span>@endif
        </p>
      </header>
      @if($__meta)
        <dl class="kv">
          @foreach($__meta as $__m)<div><dt>{{ $__m[0] ?? '' }}</dt><dd>{{ is_scalar($__m[1] ?? null) ? $__m[1] : '' }}</dd></div>@endforeach
        </dl>
      @endif
      @if($h->img($__r['cover'] ?? null))<div class="cover">@include('sections::_shared.img', ['i_src' => $__r['cover'], 'i_alt' => $__r['title'] ?? '', 'i_sizes' => '(max-width:860px) 100vw, 820px', 'i_cls' => '', 'i_label' => '', 'i_eager' => true])</div>@endif
      <div class="rich">{!! $h->rich($__r['body'] ?? '') !!}</div>
      @if($__att)
        <ul class="att">
          @foreach($__att as $__a)
            @php($__au = $h->url($__a['url'] ?? null))
            @if($__au)<li>@include('sections::_shared.icon', ['ic_name' => 'download'])<a href="{{ $__au }}" download @if($h->isExternal($__au)) target="_blank" rel="noopener" @endif>{{ $__a['title'] ?? '附件' }}</a></li>@endif
          @endforeach
        </ul>
      @endif
      <nav class="pn" aria-label="上一篇下一篇">
        @php($__pu = $h->url($__r['prev']['url'] ?? null))
        @php($__nu = $h->url($__r['next']['url'] ?? null))
        <span>上一篇：@if($__pu)<a href="{{ $__pu }}">{{ $__r['prev']['title'] ?? '' }}</a>@else没有了@endif</span>
        <span>下一篇：@if($__nu)<a href="{{ $__nu }}">{{ $__r['next']['title'] ?? '' }}</a>@else没有了@endif</span>
      </nav>
      @if($__bu)<p class="back"><a class="btn-o" href="{{ $__bu }}">返回{{ $__back['title'] ?? '列表' }}</a></p>@endif
    </article>
  </div>
</div>
