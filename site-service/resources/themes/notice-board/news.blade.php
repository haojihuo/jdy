{{-- 公示 · 通知公告：标题大、日期靠右，一屏能看到很多条 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
<section @class(['nb-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <ul>
      @foreach($__list as $__i => $__it)
        @php $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null) : ''; $__im = ($props['show_image'] ?? true) && $h->img($__it['image'] ?? null) !== null; @endphp
        <li @class(['im' => $__im])>
          @if($__im)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_sizes' => '180px', 'k_n' => $__i])</div>@endif
          <div>@if(($__it['category'] ?? '') !== '')<em>{{ $__it['category'] }}</em>@endif<h3>@include('themes::notice-board._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 90) }}</p>@endif</div>
          @if($__d !== '')<time datetime="{{ $__d }}">{{ $h->date($__it['date'], 'Y-m-d') }}</time>@endif
        </li>
      @endforeach
    </ul>
  </div>
</section>
