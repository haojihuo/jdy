{{-- 公示 · 下载：文件名大字，右边一个看得清的下载按钮 --}}
@php $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(50, (int) ($props['limit'] ?? 10)))); @endphp
<section @class(['nb-dl', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ul>
      @forelse($__list as $__it)
        @php
          $__f = $h->url($__it['file'] ?? ($__it['url'] ?? null));
          $__m = implode('　', array_filter([($props['show_category'] ?? true) ? (string) ($__it['category'] ?? '') : '', ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null) : '', (string) ($__it['size'] ?? '')], fn ($x) => $x !== ''));
        @endphp
        <li><div><h3>{{ $__it['title'] ?? '' }}</h3>@if($__m !== '')<p>{{ $__m }}</p>@endif</div>
          @if($__f)<a href="{{ $__f }}" download @if($h->isExternal($__f)) target="_blank" rel="noopener" @endif>下载<span class="sr-only">{{ $__it['title'] ?? '' }}</span></a>@endif</li>
      @empty<li>暂无文件</li>@endforelse
    </ul>
  </div>
</section>
