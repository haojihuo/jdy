{{-- 站点公共交互脚本（内联、无依赖、渐进增强：没有脚本时页面内容仍完整可读）。
     处理：手机菜单 [data-burger]、透明导航 [data-nav-overlay]、轮播 [data-carousel]、横向滚动 [data-hs]、
          图片放大 [data-lightbox]、表格分页 [data-pager]、留言提交 [data-lead] --}}
<script>
(function(){
var d=document,A=function(s,r){return Array.prototype.slice.call((r||d).querySelectorAll(s))};
A('[data-burger]').forEach(function(b){b.addEventListener('click',function(){var n=b.closest('.s-nav'),o=n.classList.toggle('open');b.setAttribute('aria-expanded',o?'true':'false')})});
A('[data-nav-overlay]').forEach(function(n){var x=n.nextElementSibling;if(x&&x.tagName==='MAIN')x=x.firstElementChild;var ok=x&&(x.matches('.s-hero,.s-banner')||x.querySelector(':scope>.s-hero,:scope>.s-banner'));if(!ok){n.classList.add('solid','static');return}var f=function(){n.classList.toggle('solid',window.scrollY>40)};f();window.addEventListener('scroll',f,{passive:true})});
var rm=window.matchMedia&&matchMedia('(prefers-reduced-motion: reduce)').matches;
A('[data-carousel]').forEach(function(c){var s=A('[data-slide]',c),dt=A('[data-dot]',c),n=s.length,i=0,t,ms=(+c.getAttribute('data-interval')||5)*1000;if(n<2)return;
function go(k){s[i].classList.remove('on');s[i].setAttribute('aria-hidden','true');dt[i]&&dt[i].classList.remove('on');i=(k+n)%n;s[i].classList.add('on');s[i].removeAttribute('aria-hidden');dt[i]&&dt[i].classList.add('on')}
function play(){clearInterval(t);if(c.hasAttribute('data-autoplay')&&!rm)t=setInterval(function(){go(i+1)},ms)}
dt.forEach(function(b,k){b.addEventListener('click',function(){go(k);play()})});
A('[data-prev]',c).forEach(function(b){b.addEventListener('click',function(){go(i-1);play()})});A('[data-next]',c).forEach(function(b){b.addEventListener('click',function(){go(i+1);play()})});
c.addEventListener('mouseenter',function(){clearInterval(t)});c.addEventListener('mouseleave',play);play()});
A('[data-hs]').forEach(function(h){var tr=h.querySelector('.hs-track');if(!tr)return;A('.hs-btn',h).forEach(function(b){b.addEventListener('click',function(){tr.scrollBy({left:(b.classList.contains('prev')?-1:1)*tr.clientWidth*.8,behavior:rm?'auto':'smooth'})})})});
A('[data-lightbox]').forEach(function(a){a.addEventListener('click',function(e){e.preventDefault();var o=d.createElement('div'),im=d.createElement('img');o.className='lb';o.setAttribute('role','dialog');o.setAttribute('aria-label',a.getAttribute('aria-label')||'');im.src=a.getAttribute('href');im.alt=a.getAttribute('aria-label')||'';o.appendChild(im);var close=function(){o.remove();d.removeEventListener('keydown',k)},k=function(ev){if(ev.key==='Escape')close()};o.addEventListener('click',close);d.addEventListener('keydown',k);d.body.appendChild(o)})});
A('[data-pager]').forEach(function(w){var rows=A('tbody tr',w),size=+w.getAttribute('data-pager')||10,pages=Math.ceil(rows.length/size),nav=w.querySelector('.pager'),p=0;if(pages<2||!nav)return;
function show(k){p=k;rows.forEach(function(r,j){r.hidden=Math.floor(j/size)!==k});A('button',nav).forEach(function(b,j){b.classList.toggle('on',j===k);b.setAttribute('aria-current',j===k?'page':'false')})}
for(var j=0;j<pages;j++){var b=d.createElement('button');b.type='button';b.textContent=j+1;(function(k){b.addEventListener('click',function(){show(k)})})(j);nav.appendChild(b)}show(0)});
A('form[data-lead]').forEach(function(f){var er0=f.querySelector('[data-err]'),d0=er0?er0.textContent:'';f.addEventListener('submit',function(e){if(!window.fetch||!window.FormData)return;e.preventDefault();var btn=f.querySelector('[type=submit]'),ok=f.parentNode.querySelector('[data-ok]'),er=er0,fl=f.querySelector('[data-fail]');btn&&(btn.disabled=true);er&&(er.hidden=true,er.textContent=d0);fl&&(fl.hidden=true);
A('[data-fe]',f).forEach(function(x){x.hidden=true;x.textContent='';var i=x.parentNode.querySelector('input,textarea');i&&i.removeAttribute('aria-invalid')});
function fail(){if(fl)fl.hidden=false;else if(er)er.hidden=false}function msg(t){if(er){er.textContent=t;er.hidden=false}else fail()}
fetch(f.action,{method:'POST',body:new FormData(f),headers:{'Accept':'application/json'},credentials:'omit'}).then(function(r){return r.json().catch(function(){return null}).then(function(b){return{r:r,b:b||{}}})}).then(function(x){var r=x.r,b=x.b,c=b.code||'';
if(r.ok&&!(b.data&&b.data.status==='failed')){f.hidden=true;ok&&(ok.hidden=false);return}
if(r.status===422&&c!=='SITE_LEAD_NOT_DELIVERED'){var es=(b.data&&b.data.errors)||[],n=0,first=null;es.forEach(function(it){var k=String(it.path||'').replace(/^fields\./,''),s=f.querySelector('[data-fe="'+k+'"]');if(!s)return;s.textContent=it.message||'填写有误';s.hidden=false;n++;var i=s.parentNode.querySelector('input,textarea');if(i){i.setAttribute('aria-invalid','true');first=first||i}});if(n<es.length||!n)msg(b.message||'填写有误，请检查后再提交');first&&first.focus();return}
if(r.status===429){msg(b.message||'提交太频繁，请稍后再试');return}
fail()}).catch(fail).then(function(){btn&&(btn.disabled=false)})})});
})();
</script>
