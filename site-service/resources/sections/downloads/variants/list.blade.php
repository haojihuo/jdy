{{-- 下载/法规文件 · 列表 --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(50, (int) ($props['limit'] ?? 10))));
  $__sc = (bool) ($props['show_category'] ?? true);
  $__sd = (bool) ($props['show_date'] ?? true);
@endphp
<section @class(['s-dl', 'v-list', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <ul class="s-dl-list">
      @forelse($__list as $__it)
        @php($__f = $h->url($__it['file'] ?? ($__it['url'] ?? null)))
        <li>
          <i class="ic">@include('sections::_shared.icon', ['ic_name' => 'doc'])</i>
          <div class="tx">
            <h3>{{ $__it['title'] ?? '' }}</h3>
            <span class="meta">{{ implode(' · ', array_filter([$__sc ? (string) ($__it['category'] ?? '') : '', $__sd ? $h->date($__it['date'] ?? null) : '', (string) ($__it['size'] ?? '')], fn ($x) => $x !== '')) }}</span>
          </div>
          @if($__f)<a class="btn-o" href="{{ $__f }}" download @if($h->isExternal($__f)) target="_blank" rel="noopener" @endif>下载<span class="sr-only">{{ $__it['title'] ?? '' }}</span></a>@endif
        </li>
      @empty
        <li class="empty">暂无文件</li>
      @endforelse
    </ul>
  </div>
</section>
