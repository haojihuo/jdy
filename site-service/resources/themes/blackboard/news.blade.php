{{-- 板书 · 通知：日期像撕下来的日历页 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
<section @class(['bb-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <ul @class(['one' => count($__list) < 2])>
      @foreach($__list as $__i => $__it)
        @php $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null) : ''; @endphp
        <li data-rv @class(['nd' => $__d === ''])>
          @if($__d !== '')<time datetime="{{ $__d }}"><i>{{ $h->date($__it['date'], 'Y.n') }}</i><b>{{ $h->date($__it['date'], 'j') }}</b></time>@endif
          <div>@if(($props['show_image'] ?? true) && $h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_sizes' => '(max-width:768px) 80vw, 480px', 'k_n' => $__i])</div>@endif @if(($__it['category'] ?? '') !== '')<em>{{ $__it['category'] }}</em>@endif<h3>@include('themes::blackboard._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 100) }}</p>@endif</div>
        </li>
      @endforeach
    </ul>
  </div>
</section>
