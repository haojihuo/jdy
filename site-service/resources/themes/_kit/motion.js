/* 官网模板动效（平台自写，无依赖）。只给屏幕下方的元素加隐藏，出错就全部放开：没有脚本时内容照样完整 */
(function(){
var w=window,d=document;
function all(s){return Array.prototype.slice.call(d.querySelectorAll(s))}
function run(){
  var calm=w.matchMedia&&matchMedia('(prefers-reduced-motion: reduce)').matches,phone=w.matchMedia&&matchMedia('(max-width:768px)').matches;
  var nav=d.querySelector('[data-knav]');
  if(nav){var onNav=function(){nav.classList.toggle('solid',w.scrollY>60)};onNav();w.addEventListener('scroll',onNav,{passive:true})}
  /* 轮播后面几张等首屏加载完再取图 */
  var ready=function(){setTimeout(function(){all('[data-later]').forEach(function(x){x.classList.add('k-ready')})},600)};
  d.readyState==='complete'?ready():w.addEventListener('load',ready);
  /* 页签：没有脚本时所有面板都显示，有脚本才收起来 */
  all('[data-tabs]').forEach(function(t){var own=function(s){return Array.prototype.filter.call(t.querySelectorAll(s),function(x){return x.closest('[data-tabs]')===t})},bs=own('[data-tab]'),ps=own('[data-pane]');if(bs.length<2||bs.length!==ps.length)return;
    var pick=function(i){bs.forEach(function(b,j){b.classList.toggle('on',i===j);b.setAttribute('aria-pressed',i===j?'true':'false')});ps.forEach(function(p,j){p.classList.toggle('on',i===j)})};
    bs.forEach(function(b,i){b.addEventListener('click',function(){pick(i)});if(t.getAttribute('data-tabs')==='hover')b.addEventListener('mouseenter',function(){pick(i)})});
    pick(0);t.classList.add('k-on')});
  if(calm||!('IntersectionObserver' in w))return;
  var h=w.innerHeight,wait=all('[data-rv]').filter(function(x){return x.getBoundingClientRect().top>h*.94});
  var show=function(x){x.classList.remove('rv-wait')};
  var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){show(e.target);io.unobserve(e.target)}})},{rootMargin:'0px 0px -7% 0px'});
  wait.forEach(function(x){
    var sib=x.parentNode?Array.prototype.filter.call(x.parentNode.children,function(c){return c.hasAttribute('data-rv')}):[x];
    x.style.setProperty('--rvd',Math.min(sib.indexOf(x),5)*90+'ms');
    x.classList.add('rv-wait');io.observe(x)});
  w.addEventListener('beforeprint',function(){wait.forEach(show)});
  /* 数字滚动：只处理纯数字，最后写回原文 */
  var num=new IntersectionObserver(function(es){es.forEach(function(e){if(!e.isIntersecting)return;num.unobserve(e.target);
    var x=e.target,raw=x.textContent,m=/^(\d{1,3}(?:,\d{3})+|\d+)(\.\d+)?$/.exec(raw.trim());if(!m)return;
    var end=parseFloat(raw.replace(/,/g,'')),dp=m[2]?m[2].length-1:0,comma=raw.indexOf(',')>0,t0=null,ms=1400;
    if(!(end>0)||(!comma&&/^(19|20)\d\d$/.test(raw.trim())))return;
    var step=function(t){t0=t0||t;var k=Math.min(1,(t-t0)/ms),v=end*(1-Math.pow(1-k,4));
      x.textContent=k<1?(comma?Math.round(v).toLocaleString('en-US'):v.toFixed(dp)):raw;k<1&&requestAnimationFrame(step)};
    requestAnimationFrame(step)})},{threshold:.6});
  all('[data-count]').forEach(function(x){num.observe(x)});
  /* 视差：最多 40 像素，手机不做 */
  var plx=phone?[]:all('[data-plx]').slice(0,2),tick=false;
  if(plx.length){var move=function(){tick=false;var vh=w.innerHeight;plx.forEach(function(x){var r=x.parentNode.getBoundingClientRect();if(r.bottom<0||r.top>vh)return;
    var k=(r.top+r.height/2-vh/2)/(vh/2+r.height/2);x.style.transform='translate3d(0,'+(-40*Math.max(-1,Math.min(1,k))).toFixed(1)+'px,0)'})};
    move();w.addEventListener('scroll',function(){if(!tick){tick=true;requestAnimationFrame(move)}},{passive:true})}
  /* 滚动进度：把 0 到 1 写进 --k，样子由模板的 css 决定；手机、减少动态、没有脚本时不写，css 要写成 var(--k,1) */
  var pg=phone?[]:all('[data-prog]').slice(0,4),pt=false;
  if(pg.length){var prog=function(){pt=false;var vh=w.innerHeight;pg.forEach(function(x){var r=x.getBoundingClientRect(),pin=x.getAttribute('data-prog')==='pin';
    var k=pin?-r.top/Math.max(1,r.height-vh):(vh-r.top)/(vh*.6+r.height);x.style.setProperty('--k',Math.max(0,Math.min(1,k)).toFixed(3))})};
    prog();w.addEventListener('scroll',function(){if(!pt){pt=true;requestAnimationFrame(prog)}},{passive:true})}
  /* 鼠标光斑：把鼠标位置写进 --mx --my */
  if(w.matchMedia('(hover:hover) and (pointer:fine)').matches)all('[data-spot]').slice(0,24).forEach(function(x){x.addEventListener('pointermove',function(e){var r=x.getBoundingClientRect();x.style.setProperty('--mx',Math.round(e.clientX-r.left)+'px');x.style.setProperty('--my',Math.round(e.clientY-r.top)+'px')},{passive:true})});
}
function safe(){try{run()}catch(e){all('.rv-wait').forEach(function(x){x.classList.remove('rv-wait')})}}
d.readyState==='loading'?d.addEventListener('DOMContentLoaded',safe):safe();
})();
