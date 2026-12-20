{{-- 查看更多按钮（m_btn {text, link}）—— 案例/新闻/公示共用写法 --}}
@php($__mh = $h->url($m_btn['link'] ?? null))
@if(($m_btn['text'] ?? '') !== '' && $__mh)<div class="s-more"><a class="btn-o" href="{{ $__mh }}">{{ $m_btn['text'] }} <span aria-hidden="true">→</span></a></div>@endif
