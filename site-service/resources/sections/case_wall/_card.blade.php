{{-- 案例卡片（c_it 案例、c_logo 是否显示客户 logo、c_tag 是否显示标签年份） --}}
@php
  $__u = $h->url($c_it['url'] ?? ($c_it['link'] ?? null));
  $__lg = $c_logo ? $h->img($c_it['logo'] ?? null) : null;
@endphp
<article class="s-case">
  <div class="pic">@include('sections::_shared.img', ['i_src' => $c_it['image'] ?? null, 'i_alt' => $c_it['title'] ?? '', 'i_sizes' => '(max-width:768px) 50vw, 360px', 'i_cls' => '', 'i_label' => '项目现场图', 'i_eager' => false])</div>
  <div class="tx">
    @if($__lg)<img class="lg" src="{{ $__lg['src'] }}" alt="{{ $c_it['client'] ?? '' }}" loading="lazy" height="28">@endif
    <h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $c_it['title'] ?? '' }}</a>@else{{ $c_it['title'] ?? '' }}@endif</h3>
    @if($c_tag && (($c_it['year'] ?? '') !== '' || ($c_it['tag'] ?? '') !== '' || ($c_it['client'] ?? '') !== ''))
      <span class="meta">{{ implode(' · ', array_filter([(string) ($c_it['client'] ?? ''), (string) ($c_it['year'] ?? ''), (string) ($c_it['tag'] ?? '')], fn ($x) => $x !== '')) }}</span>
    @endif
  </div>
</article>
