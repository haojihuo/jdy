{{-- 账页 · 文章：第一条占左半页，其余排在右边 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
<section @class(['lg-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <ul @class(['one' => count($__list) < 2]) style="--r:{{ max(1, count($__list) - 1) }}">
      @foreach($__list as $__i => $__it)
        @php $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null) : ''; $__im = ($props['show_image'] ?? true) && $h->img($__it['image'] ?? null) !== null; @endphp
        <li data-rv="fade" @class(['im' => $__im])>
          @if($__im)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_kind' => $__i ? 'card' : 'wide', 'k_sizes' => $__i ? '140px' : '(max-width:768px) 100vw, 620px', 'k_n' => $__i])</div>@endif
          <div><p class="mt">@if($__d !== '')<time datetime="{{ $__d }}">{{ $h->date($__it['date'], 'Y.m.d') }}</time>@endif @if(($__it['category'] ?? '') !== '')<b>{{ $__it['category'] }}</b>@endif</p>
          <h3>@include('themes::ledger._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], $__i ? 70 : 160) }}</p>@endif</div>
        </li>
      @endforeach
    </ul>
  </div>
</section>
