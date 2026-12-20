const __vite__mapDeps=(i,m=__vite__mapDeps,d=(m.f||(m.f=["assets/index-DJUIWtAn.js","assets/vendor-core-DiDbyZ75.js","assets/vendor-core-CqJ-3YyC.css","assets/index-C_IYyk9Q.js","assets/index-BIIygVS8.css"])))=>i.map(i=>d[i]);
import{K as c}from"./index-C_IYyk9Q.js";import{r as w,u as d}from"./xlsx-B6SQ52wx.js";const i=3e5,f=[".txt",".md",".csv",".xlsx",".xls",".docx",".pdf"];function y(t){const e=t.toLowerCase();return f.some(a=>e.endsWith(a))}async function E(t){const e=t.name.toLowerCase();let a="";e.endsWith(".xlsx")||e.endsWith(".xls")?a=await m(t):e.endsWith(".docx")?a=await p(t):e.endsWith(".pdf")?a=await x(t):a=await t.text();const r=_(a);if(!r)throw new Error(`《${t.name}》没有解析出任何文字，可能是扫描件或纯图片文档，请改为粘贴正文`);return{text:r.length>i?r.slice(0,i):r,truncated:r.length>i}}async function m(t){const e=w(await t.arrayBuffer(),{type:"array"});return e.SheetNames.map(a=>{const r=e.Sheets[a];if(!r)return"";const n=d.sheet_to_json(r,{header:1,blankrows:!1,defval:""}).map(l=>l.map(s=>String(s??"").trim()).filter(Boolean).join(" | ")).filter(Boolean).join(`
`);return n?`【工作表：${a}】
${n}`:""}).filter(Boolean).join(`

`)}async function p(t){const e=await c(()=>import("./index-DJUIWtAn.js").then(r=>r.i),__vite__mapDeps([0,1,2,3,4])),{value:a}=await e.extractRawText({arrayBuffer:await t.arrayBuffer()});return a}async function x(t){const e=await c(()=>import("./pdf-BSgMlkCP.js"),[]),a=await c(()=>import("./pdf.worker-rRTVGHQx.js"),[]);e.GlobalWorkerOptions.workerSrc=a.default;const r=await e.getDocument({data:new Uint8Array(await t.arrayBuffer())}).promise,o=[];for(let n=1;n<=r.numPages;n+=1){const s=await(await r.getPage(n)).getTextContent();o.push(s.items.map(u=>"str"in u?u.str:"").join("").trim())}return await r.destroy(),o.filter(Boolean).join(`

`)}function _(t){return t.replace(/\r\n?/g,`
`).replace(/[ \t\u00A0]+/g," ").replace(/\n{3,}/g,`

`).trim()}export{f as A,E as e,y as i};
