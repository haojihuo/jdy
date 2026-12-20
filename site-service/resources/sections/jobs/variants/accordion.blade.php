{{-- 招聘列表 · 折叠列表（原生 <details>，无需脚本） --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(50, (int) ($props['limit'] ?? 10))));
  $__of = (bool) ($props['open_first'] ?? true);
@endphp
<section @class(['s-jobs', 'v-accordion', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <div class="s-jobs-list">
      @forelse($__list as $__i => $__it)
        <details class="s-job" @if($__of && $__i === 0) open @endif>
          <summary>
            <h3>{{ $__it['title'] ?? '' }}</h3>
            <span class="meta">{{ implode(' ｜ ', array_filter([(string) ($__it['dept'] ?? ''), (string) ($__it['location'] ?? ''), (string) ($__it['count'] ?? ''), $h->date($__it['date'] ?? null)], fn ($x) => $x !== '')) }}</span>
            <i class="arr" aria-hidden="true"></i>
          </summary>
          @if(($__it['desc'] ?? '') !== '')<div class="desc">{{ $__it['desc'] }}</div>@endif
        </details>
      @empty
        <p class="empty">暂无招聘岗位</p>
      @endforelse
    </div>
    @if(($props['contact_text'] ?? '') !== '')<p class="s-jobs-note">{{ $props['contact_text'] }}</p>@endif
  </div>
</section>
