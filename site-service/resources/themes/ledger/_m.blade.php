{{-- 服务条目的「了解更多」文字：有链接、客户又填了文字才出；整块已经可以点，这里只是文字 --}}
@if(($props['link_text'] ?? '') !== '' && $h->url($m_it['url'] ?? ($m_it['link'] ?? null)))<span class="more">{{ $props['link_text'] }}</span>@endif
