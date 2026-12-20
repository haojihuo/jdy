import { createRequire } from 'node:module'; import fs from 'node:fs';
const { chromium } = createRequire('/opt/jdy2-e2e/pw/')('playwright');
export const R='/srv/jdy-work/C2', OUT=R+'/shots', S='http://127.0.0.1:21670'; fs.mkdirSync(OUT,{recursive:true});
const TK=JSON.parse(fs.readFileSync(R+'/run/tokens.json'));
export const browser=await chromium.launch({executablePath:'/opt/jdy2-e2e/browsers/chromium_headless_shell-1148/chrome-linux/headless_shell'});
export async function page(u,vp={width:1440,height:900}){const c=await browser.newContext({viewport:vp,locale:'zh-CN'});await c.addInitScript(t=>localStorage.setItem('SOY_token',JSON.stringify(t)),TK[u]);const p=await c.newPage();p.errs=[];p.bad=[];p.on('pageerror',e=>p.errs.push(e.message.slice(0,200)));p.on('response',async r=>{if(r.status()>=400&&r.url().includes('/api/')){let b='';try{b=(await r.text()).slice(0,200)}catch{}p.bad.push(r.status()+' '+r.request().method()+' '+r.url().replace(S,'')+' '+b)}});return p;}
export const txt=p=>p.evaluate(()=>document.body.innerText);
export const shot=async(p,n)=>{await p.waitForTimeout(700);await p.screenshot({path:`${OUT}/${n}.png`})};
