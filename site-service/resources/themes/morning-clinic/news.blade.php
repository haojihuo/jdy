{{-- 晨诊 · 通知：分类、标题、日期一行看完 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
<section @class(['mc-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="hd" data-rv>
      @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
      @if(($props['subtitle'] ?? '') !== '')<p class="st">{{ $props['subtitle'] }}</p>@endif
      @if(($props['intro'] ?? '') !== '')<p>{{ $props['intro'] }}</p>@endif
      @include('themes::_kit._btn', ['k_btn' => $props['more'] ?? [], 'k_cls' => 'k-link'])
    </div>
    <ul>
      @foreach($__list as $__it)
        @php $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null) : ''; @endphp
        <li data-rv>
          @if(($props['show_image'] ?? true) && $h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_sizes' => '(max-width:768px) 100vw, 220px'])</div>@endif
          @if(($__it['category'] ?? '') !== '')<em>{{ $__it['category'] }}</em>@endif
          <h3>@include('themes::morning-clinic._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 100) }}</p>@endif
          @if($__d !== '')<time datetime="{{ $__d }}">{{ $h->date($__it['date'], 'Y-m-d') }}</time>@endif
        </li>
      @endforeach
    </ul>
  </div>
</section>
