{{-- 案例没放照片时的线稿：左边原来的样子，右边改过的样子，动过的地方涂上主色；f_i 序号 --}}
<svg class="dr" viewBox="0 0 400 200" aria-hidden="true">
<g class="gw"><path d="M20 30h150v140H20zM230 30h150v140H230z"/></g>
<path class="gr" d="M186 100h26m-8-7 8 7-8 7"/>
@if($f_i % 4 === 0)
<path class="gw" d="M130 30v52M130 118v52"/><path d="M36 80h16v44H36zM66 88h20v28H66z"/><rect class="hot" x="340" y="34" width="36" height="132"/><path class="ds" d="M340 34v132"/><path d="M246 76h16v52h-16zM278 86h24v32h-24zM349 60h18v24h-18zM349 116h18v24h-18z"/>
@elseif($f_i % 4 === 1)
<path class="gw" d="M20 100h44M96 100h74M230 100h150"/><path d="M64 100a32 32 0 0 1 32-32v32M34 44h122v16H34zM244 44h122v16H244z"/><rect class="hot" x="371" y="112" width="14" height="36"/><path d="M371 148a36 36 0 0 1-36-36h36M264 116h34v34h-34z"/>
@elseif($f_i % 4 === 2)
<path d="M20 150h20v-20h20v-20h20V90h20V70h20V50h50M230 150h20v-20h20v-20h20V90h20V70h20V50h50"/><path class="hot" d="M300 166v-62h18V84h18V64h40v102z"/><path d="M316 130h46M322 130v30M356 130v30M340 118h16v12h-16z"/>
@else
<path d="M36 44h30v22H36zM96 44h20v36H96zM130 120h26v36h-26z"/><rect class="hot" x="234" y="34" width="142" height="34"/><path d="M262 34v34M290 34v34M334 34v34M250 104h52v40h-52z"/><circle cx="312" cy="51" r="11"/>
@endif
</svg>
