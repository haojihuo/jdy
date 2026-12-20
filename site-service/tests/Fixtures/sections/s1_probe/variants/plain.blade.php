{{-- S1 自测区块 --}}
@php($__list = is_array($items ?? null) ? $items : [])
<section class="s-probe">
  <h2 class="probe-title">{{ $props['title'] ?? '' }}</h2>
  <div class="probe-body">{!! $h->rich($props['body'] ?? '') !!}</div>
  @php($__u = $h->url($props['link'] ?? null))
  @if($__u)<a class="probe-link" href="{{ $__u }}">link</a>@endif
  @php($__im = $h->img($props['image'] ?? null))
  @if($__im)<img class="probe-img" src="{{ $__im['src'] }}" alt="">@endif
  <ul class="probe-items">
  @foreach($__list as $__it)
    <li data-id="{{ $__it['id'] ?? '' }}">@if(!empty($__it['url']))<a href="{{ $__it['url'] }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</li>
  @endforeach
  </ul>
</section>
