{{-- 发布 · 文章：一整块白板里一行一条，像收件箱 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
<section @class(['rn-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <ul>
      @foreach($__list as $__i => $__it)
        @php $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null) : ''; @endphp
        <li data-rv="fade">
          @if(($props['show_image'] ?? true) && $h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_sizes' => '160px', 'k_n' => $__i])</div>@endif
          @if(($__it['category'] ?? '') !== '')<em class="q{{ $__i % 4 }}">{{ $__it['category'] }}</em>@endif
          <div><h3>@include('themes::release-note._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>@if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 90) }}</p>@endif</div>
          @if($__d !== '')<time datetime="{{ $__d }}">{{ $h->date($__it['date'], 'n 月 j 日') }}</time>@endif
        </li>
      @endforeach
    </ul>
  </div>
</section>
