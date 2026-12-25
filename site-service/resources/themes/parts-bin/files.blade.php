{{-- 零件柜 · 下载：规格书清单，一行一份 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(50, (int) ($props['limit'] ?? 10)))));
  $__sc = (bool) ($props['show_category'] ?? true); $__sd = (bool) ($props['show_date'] ?? true);
@endphp
<section @class(['pb-files', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ul>
      @forelse($__list as $__it)
        @php $__f = $h->url($__it['file'] ?? ($__it['url'] ?? null)); @endphp
        <li>
          <span class="ct">{{ $__sc ? ($__it['category'] ?? '') : '' }}</span>
          <h3>{{ $__it['title'] ?? '' }}</h3>
          <span class="mt">{{ implode('  ', array_filter([(string) ($__it['size'] ?? ''), $__sd ? $h->date($__it['date'] ?? null, 'Y.m.d') : ''], fn ($x) => $x !== '')) }}</span>
          @if($__f)<a href="{{ $__f }}" download @if($h->isExternal($__f)) target="_blank" rel="noopener" @endif>下载<span class="sr-only">{{ $__it['title'] ?? '' }}</span></a>@endif
        </li>
      @empty
        <li class="empty">暂无文件</li>
      @endforelse
    </ul>
  </div>
</section>
