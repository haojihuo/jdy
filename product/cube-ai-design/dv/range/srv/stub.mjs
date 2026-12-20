// 替身：支付网关（真验请求签名、真签应答）、短信、邮件、大模型、微信、WPS、文档转换，以及「兜底代理」：
// 所有服务的 http(s)_proxy 都指到这里，任何想连外网的请求都会落在这儿并被记下来（run/logs/stub.jsonl），一律不放出去。
import http from 'node:http'; import fs from 'node:fs'; import crypto from 'node:crypto';
const RUN=`/srv/jdy-work/${process.env.R}/run`, C=JSON.parse(fs.readFileSync(RUN+'/range.json')), PK=fs.readFileSync(RUN+'/pay/platform.key'), MP=fs.readFileSync(RUN+'/pay/merchant.pub');
const SF=RUN+'/pay/state.json'; let S={wx:{},rf:{},ali:{},arf:{}}; try{S={...S,...JSON.parse(fs.readFileSync(SF))}}catch{} const save=()=>fs.writeFileSync(SF,JSON.stringify(S));
const sign=d=>crypto.sign('sha256',Buffer.from(d),PK).toString('base64'), ver=(d,s)=>{try{return crypto.verify('sha256',Buffer.from(d),MP,Buffer.from(s,'base64'))}catch{return false}};
const log=o=>fs.appendFile(RUN+'/logs/stub.jsonl',JSON.stringify({t:new Date().toISOString(),...o})+'\n',()=>{});
import { answer } from './dxllm.mjs'; const LQ=[],LL=[],LC={};
const srv=http.createServer((q,r)=>{const bs=[];q.on('data',b=>bs.push(b));q.on('end',()=>{const buf=Buffer.concat(bs),raw=buf.toString('utf8');let u;try{u=new URL(q.url,'http://127.0.0.1')}catch{r.writeHead(400);return r.end()}
 const own=u.host==='127.0.0.1'||u.host===`127.0.0.1:${C.stub}`, p=u.pathname;
 const js=(d,c=200,h={})=>{r.writeHead(c,{'Content-Type':'application/json',...h});r.end(JSON.stringify(d))};
 if(!own){log({out:q.method+' '+u.origin+p});return js({error:'靶场不放外网请求'},502)}
 let b={};try{b=JSON.parse(raw)}catch{} log({m:q.method,p:q.url.slice(0,300),b:raw.slice(0,p.startsWith('/sms')?400:200)});
 if(p.startsWith('/wx/')){const pp=q.url.slice(3),a=/mchid="([^"]+)",nonce_str="([^"]+)",signature="([^"]+)",timestamp="(\d+)"/.exec(q.headers.authorization||'');
  if(!a||!ver(`${q.method}\n${pp}\n${a[4]}\n${a[2]}\n${raw}\n`,a[3]))return js({code:'SIGN_ERROR'},401);
  const wx=(d,c=200)=>{const t=String(Math.floor(Date.now()/1000)),x=d===null?'':JSON.stringify(d);r.writeHead(c,{'Wechatpay-Serial':'PUB_KEY_ID_0119000001092024','Wechatpay-Timestamp':t,'Wechatpay-Nonce':'n1','Wechatpay-Signature':sign(`${t}\nn1\n${x}\n`),'Content-Type':'application/json'});r.end(x)};
  if(pp.endsWith('/native')){S.wx[b.out_trade_no]={state:'NOTPAY',total:b.amount.total,mchid:b.mchid,appid:b.appid};save();return wx({code_url:'weixin://range?pr='+b.out_trade_no})}
  let m=/\/out-trade-no\/([^/?]+)(\/close)?/.exec(pp);if(m){const t=S.wx[m[1]];if(!t)return js({code:'ORDER_NOT_EXIST'},404);if(m[2]){if(t.state==='NOTPAY')t.state='CLOSED';save();return wx(null,204)}return wx({mchid:t.mchid,appid:t.appid,out_trade_no:m[1],trade_state:t.state,transaction_id:'42000'+m[1].slice(-8),amount:{total:t.total,currency:'CNY'}})}
  if(q.method==='POST'){S.rf[b.out_refund_no]={t:b.out_trade_no,refund:b.amount?.refund,total:b.amount?.total};save()}
  const no=b.out_refund_no||u.pathname.split('/').pop(),x=S.rf[no];return x?wx({out_refund_no:no,status:'SUCCESS',amount:{refund:x.refund,total:x.total}}):js({code:'RESOURCE_NOT_EXISTS'},404)}
 if(p.startsWith('/alipay')){const f=Object.fromEntries(new URLSearchParams(raw)),s=f.sign;delete f.sign;const c=Object.keys(f).filter(k=>f[k]!=='').sort().map(k=>k+'='+f[k]).join('&'),node=(f.method||'x').replaceAll('.','_')+'_response';
  const out=d=>{const j=JSON.stringify(d);r.writeHead(200,{'Content-Type':'application/json'});r.end(`{"${node}":${j},"sign":"${sign(j)}"}`)};if(!s||!ver(c,s))return out({code:'40002',sub_code:'isv.invalid-signature'});
  const z=JSON.parse(f.biz_content||'{}'),no=z.out_trade_no;switch(f.method){case 'alipay.trade.precreate':S.ali[no]={total:z.total_amount,status:null};save();return out({code:'10000',out_trade_no:no,qr_code:'https://qr.invalid/'+no});
  case 'alipay.trade.refund':S.arf[z.out_request_no]=z.refund_amount;save();return out({code:'10000',fund_change:'Y',out_trade_no:no});case 'alipay.trade.fastpay.refund.query':return out(S.arf[z.out_request_no]?{code:'10000',out_request_no:z.out_request_no,refund_status:'REFUND_SUCCESS'}:{code:'10000'});
  default:{const t=S.ali[no];return out(t?.status?{code:'10000',out_trade_no:no,trade_no:'A'+no,trade_status:t.status,total_amount:t.total}:{code:'40004',sub_code:'ACQ.TRADE_NOT_EXIST'})}}}
 if(p==='/_paid'){const no=u.searchParams.get('no');if(S.wx[no])S.wx[no].state='SUCCESS';if(S.ali[no])S.ali[no].status='TRADE_SUCCESS';save();return js({ok:!!(S.wx[no]||S.ali[no])})}   // 测试用：把某笔单标成已付款
 if(p.startsWith('/sms')){r.writeHead(200);return r.end('0')}
 // 可编程大模型：POST /_llm/next 排队指定后面几次返回什么；GET /_llm/log 看最近收到的请求；DELETE /_llm/next 清空。写法见 README
 if(p==='/_llm/next'){if(q.method==='DELETE'){LQ.length=0;return js({ok:true,queue:0})}if(q.method==='POST'){const a=Array.isArray(b)?b:(b.replies||[b]);LQ.push(...a)}return js({ok:true,queue:LQ.length,next:LQ.slice(0,5)})}
 if(p==='/_llm/log')return js({ok:true,items:LL.slice(-(+(u.searchParams.get('n')||5)))});
 if(p.startsWith('/llm')&&!p.includes('embedding')&&!p.includes('files')){LL.push({t:new Date().toISOString(),path:p,body:b});if(LL.length>50)LL.shift();const all=JSON.stringify(b.messages||b),i=LQ.findIndex(x=>!x.match||all.includes(x.match));
  if(i>=0){const x=LQ[i];if(x.times>1)x.times--;else if(x.times!==0)LQ.splice(i,1);const ct=x.json!==undefined?JSON.stringify(x.json):(x.content??''),tc=x.tool_calls?.map((t,k)=>({index:k,id:t.id||'call_'+k,type:'function',function:{name:t.name||t.function?.name,arguments:typeof(t.arguments??t.function?.arguments)==='string'?(t.arguments??t.function?.arguments):JSON.stringify(t.arguments??t.function?.arguments??{})}})),us=x.usage||{prompt_tokens:10,completion_tokens:10,total_tokens:20},fin=tc?'tool_calls':(x.finish||'stop');
   return setTimeout(()=>{if(x.status&&x.status>=400)return js(x.json||{error:{message:ct||'靶场指定的报错'}},x.status);
    if(b.stream){r.writeHead(200,{'Content-Type':'text/event-stream'});const e=(d,f=null,U=null)=>r.write('data: '+JSON.stringify({id:'r',object:'chat.completion.chunk',model:b.model,choices:[{index:0,delta:d,finish_reason:f}],usage:U})+'\n\n');if(x.reasoning)e({role:'assistant',reasoning_content:x.reasoning});if(ct)e({role:'assistant',content:ct});if(tc)e({role:'assistant',tool_calls:tc});e({},fin,us);return r.end('data: [DONE]\n\n')}
    js({id:'r',object:'chat.completion',model:b.model,choices:[{index:0,message:{role:'assistant',content:ct||null,...(x.reasoning?{reasoning_content:x.reasoning}:{}),...(tc?{tool_calls:tc.map(({index,...t})=>t)}:{})},finish_reason:fin}],usage:us})},x.delay_ms||0)}}
 if(p.startsWith('/llm')&&p.includes('completions')){const [kind,ans]=answer(b);log({llm:kind});LC[kind.split(':')[0]]=(LC[kind.split(':')[0]]??0)+1;if(ans){const ct=JSON.stringify(ans),us={prompt_tokens:3000,completion_tokens:Math.ceil(ct.length/2),total_tokens:3000+Math.ceil(ct.length/2)},d=+(process.env.DX_LLM_MS||1200);
  return setTimeout(()=>{if(b.stream){r.writeHead(200,{'Content-Type':'text/event-stream'});const e=(x,f=null)=>r.write('data: '+JSON.stringify({id:'r',object:'chat.completion.chunk',model:b.model,choices:[{index:0,delta:x,finish_reason:f}],usage:f?us:null})+'\n\n');for(let i=0;i<ct.length;i+=400)e({role:'assistant',content:ct.slice(i,i+400)});e({},'stop');return r.end('data: [DONE]\n\n')}
   js({id:'r',object:'chat.completion',model:b.model,choices:[{index:0,message:{role:'assistant',content:ct},finish_reason:'stop'}],usage:us})},d)}}
 if(p==='/_llm/count')return js(LC);
 if(p.startsWith('/llm')){if(p.includes('embedding'))return js({data:[].concat(b.input??'').map((_,i)=>({index:i,embedding:Array(1024).fill(0.01)})),usage:{total_tokens:1}});
  const want=JSON.stringify(b.response_format||'').includes('json'),txt=want?'{"ok":true,"reply":"靶场替身","title":"靶场"}':'这是靶场大模型替身的回答。',us={prompt_tokens:10,completion_tokens:10,total_tokens:20};
  if(b.stream){r.writeHead(200,{'Content-Type':'text/event-stream'});const e=(d,f=null)=>r.write('data: '+JSON.stringify({id:'r',object:'chat.completion.chunk',model:b.model,choices:[{index:0,delta:d,finish_reason:f}],usage:f?us:null})+'\n\n');e({role:'assistant',content:txt});e({},'stop');return r.end('data: [DONE]\n\n')}
  if(p.includes('files'))return js({id:'file-range',status:'ok',content:'靶场文件内容'});return js({id:'r',object:'chat.completion',model:b.model,choices:[{index:0,message:{role:'assistant',content:txt},finish_reason:'stop'}],usage:us})}
 if(/^\/(weixin|cgi-bin|sns)\b/.test(p)){const f=http.request({host:'127.0.0.1',port:C.stub+1,path:q.url.replace(/^http:\/\/[^/]+/,''),method:q.method,headers:{'content-type':'application/json'}},x=>{r.writeHead(x.statusCode,x.headers);x.pipe(r)});f.on('error',()=>js({errcode:-1,errmsg:'假微信没起'},502));return f.end(buf)}   // 微信：转给可编程假微信（fake-weixin.mjs，替身端口 +1）
 if(p.startsWith('/weixin-old'))return js({errcode:0,errmsg:'ok',access_token:'range-token',component_access_token:'range-token',expires_in:7200,openid:'orange1',unionid:'uorange1',ticket:'t',url:'http://127.0.0.1/q',menu:{button:[]},selfmenu_info:{button:[]},is_menu_open:1,template_list:[],media_id:'m1',total:0,count:0,data:{openid:[]}});
 if(p.startsWith('/wps-cloud'))return js({code:0,msg:'ok',result:0,data:{link:'https://wps.invalid/x',task_id:'t1',status:'success'}});
 if(p.startsWith('/forms/')){r.writeHead(200,{'Content-Type':'application/pdf'});return r.end('%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF')}
 js({code:'OK',ok:true,message:'靶场替身',data:{items:[],list:[],ok:true}})})});
srv.on('connect',(q,s)=>{log({out:'CONNECT '+q.url});s.end('HTTP/1.1 502 range-no-egress\r\n\r\n')});srv.on('clientError',(e,s)=>s.destroy());srv.listen(C.stub,'127.0.0.1');
