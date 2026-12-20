<?php
// DV 开发服冒烟（API 部分）：测试企业 24「E2E-E01-企业甲PRO」的超管（用户 53），不用口令，现场签一个会话凭证，不输出凭证
// 用法：php smoke-dev.php [企业 用户]；建的系统最后删掉
$co=(int)($argv[1]??24); $uid=(int)($argv[2]??53); umask(0077);
$root='/opt/jdy2/newcube/services/users-service'; require "$root/vendor/autoload.php"; $app=require "$root/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$u=App\Models\User::findOrFail($uid); $m=App\Models\UserCompany::query()->where('user_id',$uid)->where('company_id',$co)->firstOrFail();
$TK=$app->make(App\Domain\Auth\AuthService::class)->issueCompanySessionToken($u,$co,$m)['token'];
$fail=0; $base=getenv('BASE')?:'http://127.0.0.1:5174/api/v1/';
function call($m,$p,$b=null,&$code=null){ global $TK,$base; $c=curl_init($base.ltrim($p,'/')); $h=['Accept: application/json','Authorization: Bearer '.$TK]; if($b!==null){$h[]='Content-Type: application/json'; curl_setopt($c,CURLOPT_POSTFIELDS,json_encode($b,JSON_UNESCAPED_UNICODE));}
 curl_setopt_array($c,[CURLOPT_CUSTOMREQUEST=>$m,CURLOPT_RETURNTRANSFER=>1,CURLOPT_HTTPHEADER=>$h,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>60]); $r=curl_exec($c); $code=curl_getinfo($c,CURLINFO_RESPONSE_CODE); $j=json_decode((string)$r,true); return is_array($j)?($j['data']??$j):['_raw'=>substr((string)$r,0,200)]; }
function t($what,$m,$p,$b=null){ global $fail; $r=call($m,$p,$b,$c); $ok=$c>=200&&$c<300; if(!$ok)$fail++; echo ($ok?'过  ':'败  ')."[$c] $what  $m $p".($ok?'':'  '.mb_substr(json_encode($r,JSON_UNESCAPED_UNICODE),0,300))."\n"; return $ok?$r:null; }
function idof($r){ return $r['index_id']??$r['id']??$r['definition_id']??$r['definition']['id']??$r['instance_id']??$r['instance']['id']??$r['flow']['id']??0; }
$me=t('登录（我是谁）','GET','auth/me'); echo '    企业 ',$co,'，身份 ',$m->permission_level,"\n";
$st=call('GET','ai-generator/cube-build/status',null,$c); echo "    AI 搭建状态 [$c] ",json_encode(['enabled'=>$st['enabled']??null,'can_use'=>$st['can_use']??null,'reason'=>$st['reason']??null],JSON_UNESCAPED_UNICODE),"\n";
$name='DV冒烟-'.date('His'); $s=t('建系统','POST','system-apps',['name'=>$name,'description'=>'DV 冒烟，测完删除']); $sid=idof($s); if(!$sid){ echo "建系统失败，停\n"; exit(1); }
$col=t('加流程表单栏目','POST',"system-apps/$sid/columns",['node_type'=>'flow_form','name'=>'冒烟申请单']); $cid=idof($col);
$schema=['formSchema'=>['title'=>'冒烟申请单','labelWidth'=>100],'fieldSchema'=>[['id'=>'f1','code'=>'f1','type'=>'input_number','label'=>'数量','props'=>(object)[]],['id'=>'f2','code'=>'f2','type'=>'textarea','label'=>'说明','props'=>(object)[]],['id'=>'f3','code'=>'f3','type'=>'input','label'=>'名称','props'=>(object)[]]],'runtimeState'=>(object)[]];
$d=t('手工保存表单（设计器接口）','POST','forms/designer/definitions',['system_id'=>$sid,'column_id'=>$cid,'schema'=>$schema]); $did=idof($d);
t('发布表单','PUT',"system-apps/$sid/columns/$cid/publish",['definition_id'=>$did,'scopes'=>[['name'=>'全员','data_scope'=>'manage_all','member_scope'=>'all']]]);
$flow=['nodes'=>[['id'=>'start','type'=>'start','name'=>'开始'],['id'=>'n1','type'=>'approval','name'=>'主管审批','approver'=>['mode'=>'member','members'=>[['user_id'=>$uid,'iam_user_id'=>$uid,'name'=>$u->name]]]],['id'=>'end','type'=>'end','name'=>'结束']]];
$f=t('保存审批流程（草稿）','POST','approval-flows',['system_id'=>$sid,'column_id'=>$cid,'flow'=>$flow]); $fid=idof($f);
t('启用审批','POST',"approval-flows/$fid/enable",['system_id'=>$sid,'column_id'=>$cid]);
t('系统成员','PUT',"system-apps/$sid/access-members",['iam_user_ids'=>[$uid],'member_ids'=>[$uid],'user_ids'=>[$uid]]);
$i=t('填单提交','POST','forms/instances',['definition_id'=>$did,'submit_mode'=>'submit','root_values'=>['f1'=>3,'f2'=>'DV 冒烟','f3'=>'冒烟单 1'],'system_id'=>$sid,'column_id'=>$cid]);
$l=t('再打开数据还在','GET',"forms/instances?definition_id=$did&system_id=$sid&column_id=$cid"); echo '    记录 ',count($l['items']??[])," 条\n";
$k=t('我的待办','GET',"approval-runtime/tasks/mine?system_ids=$sid"); echo '    待办 ',count($k['items']??$k??[])," 条\n";
call('DELETE',"system-apps/$sid",null,$c); echo ($c<300?'过  ':'注  ')."[$c] 删冒烟系统 $sid\n";
echo "失败 $fail\n"; exit($fail?1:0);
