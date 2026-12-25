{{-- 子页面页头横幅：$page['title']、$page['banner'] = {subtitle, image}；面包屑 $crumbs = [{title, url}]（不含首页，自动加） --}}
@php
  $__bn = $page['banner'] ?? [];
  $__bimg = $h->img($__bn['image'] ?? null);
  $__crumbs = array_slice(is_array($crumbs ?? null) ? $crumbs : [], 0, 5);
@endphp
<section @class(['s-banner', 'has-img' => $__bimg !== null])>
  @if(!empty($__bimg['mobile']))<picture><source media="(max-width:768px)" srcset="{{ $__bimg['mobile'] }}"><img class="s-banner-bg" src="{{ $__bimg['src'] }}" alt="" fetchpriority="high"></picture>@elseif($__bimg)<img class="s-banner-bg" src="{{ $__bimg['src'] }}"@if($__bimg['srcset']) srcset="{{ $__bimg['srcset'] }}" sizes="100vw"@endif alt="" fetchpriority="high">@endif
  <div class="wrap">
    <h1>{{ $page['title'] ?? '' }}</h1>
    @if(($__bn['subtitle'] ?? '') !== '')<p>{{ $__bn['subtitle'] }}</p>@endif
  </div>
</section>
<nav class="s-crumb" aria-label="当前位置">
  <div class="wrap">
    <ol>
      <li><a href="{{ $h->url('page:home') }}">首页</a></li>
      @foreach($__crumbs as $__c)
        @php($__cu = $h->url($__c['url'] ?? null))
        <li>@if($__cu && !$loop->last)<a href="{{ $__cu }}">{{ $__c['title'] ?? '' }}</a>@else<span aria-current="page">{{ $__c['title'] ?? '' }}</span>@endif</li>
      @endforeach
    </ol>
  </div>
</nav>
