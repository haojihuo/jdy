{{-- S1 兜底详情页：S2 的 resources/views/site-pages/detail.blade.php 没交付时用 --}}
<section id="{{ $section['anchor'] }}" class="sec sec-detail">
  <div class="site-wrap">
    <p><a href="{{ $url('page:'.$page['key']) }}">&larr; 返回{{ $page['title'] }}</a></p>
    <h1>{{ $item['title'] ?? '' }}</h1>
    @if (!empty($item['date']))<p class="sec-detail-date">{{ $item['date'] }}</p>@endif
    @if (!empty($item['image']))<p><img src="{{ $img($item['image'], 960) }}" alt="{{ $item['title'] ?? '' }}"></p>@endif
    @if (!empty($item['body']))<div class="sec-detail-body">{!! $h->rich($item['body']) !!}</div>
    @elseif (!empty($item['summary']))<p>{{ $item['summary'] }}</p>@endif
  </div>
</section>
