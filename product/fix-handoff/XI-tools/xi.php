<?php
// 用法：php xi.php  —— 经网关真实请求。环境变量 MODE = old / off / log / enforce（只影响期望值）
$B='/srv/jdy-work/XI'; $mode=getenv('MODE'); $tok=json_decode(file_get_contents("$B/run/tokens.json"),true);
$env=parse_ini_file("$B/run/db.env"); $db=new PDO('mysql:host=127.0.0.1;charset=utf8mb4',$env['DB_USERNAME'],$env['DB_PASSWORD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function req($u,$m,$p,$b=[],$h=['X-System-Id'=>1]){global $tok;$c=curl_init("http://127.0.0.1:23401/api/v1/$p");$hh=['Accept: application/json','Content-Type: application/json','Authorization: Bearer '.$tok[$u]];foreach($h as $k=>$v)$hh[]="$k: $v";curl_setopt_array($c,[CURLOPT_CUSTOMREQUEST=>$m,CURLOPT_HTTPHEADER=>$hh,CURLOPT_RETURNTRANSFER=>1,CURLOPT_TIMEOUT=>60]);if($m!=='GET')curl_setopt($c,CURLOPT_POSTFIELDS,json_encode($b?:new stdClass));$r=curl_exec($c);return [(int)curl_getinfo($c,CURLINFO_HTTP_CODE),json_decode((string)$r,true)??$r];}
$S0=uniqid(); $ok=$bad=0; function t($n,$c,$x=null){global $ok,$bad;$c?$ok++:$bad++;echo ($c?'通过 ':'失败 ').$n.($c?'':'  '.mb_substr(json_encode($x,JSON_UNESCAPED_UNICODE),0,900))."\n";}
$E=$mode==='enforce'; $q=fn($s)=>$db->query($s)->fetchAll(); $I='wrap_XI_c_11.system_1_approval_instances'; $T='wrap_XI_c_11.system_1_approval_tasks';
$f=fn($id,$type,$label,$ss=[],$x=[])=>['id'=>$id,'code'=>'k_'.$id,'key'=>$id,'type'=>$type,'component'=>$type,'label'=>$label,'title'=>$label,'name'=>$label,'props'=>new stdClass,'specialSettings'=>$ss?:new stdClass]+$x;
$dv=fn($t)=>['defaultMode'=>'formula','defaultFormulaText'=>$t];
$fields=[$f('name','input_text','名称'),$f('qty','number','数量'),$f('price','number','单价'),$f('amt','number','合计',['formulaText'=>'{数量}*{单价}']),
 $f('lines','subform','明细'),$f('lq','number','件数',[],['parentId'=>'lines']),$f('lp','number','价格',[],['parentId'=>'lines']),$f('ls','number','小计',$dv('[明细-件数]*[明细-价格]'),['parentId'=>'lines']),
 $f('sum','number','总价',$dv('SUM([明细-小计])')),$f('hid','number','底价'),$f('mix','number','含底价',$dv('[数量]*[底价]')),$f('rnd','number','随机',$dv('RAND()')),$f('day','date_time','今天',$dv('TODAY()'))];
foreach($fields as $i=>&$x)$x['order']=$i+1; unset($x);
file_put_contents("$B/run/schema.json",json_encode($fields));$r=req(101,'PUT','system-apps/1/access-members',['iam_user_ids'=>[1101,1102,1104]]);if($r[0]!==200)echo json_encode($r,256),"\n";
file_put_contents("$B/run/schema.json",json_encode($fields));
$def=[];foreach([10,11] as $c){$r=req(101,'POST','forms/designer/definitions',['system_id'=>1,'column_id'=>$c,'schema'=>['formSchema'=>['title'=>'t'],'fieldSchema'=>$fields]]);$def[$c]=(int)($r[1]['definition_id']??$r[1]['id']??0);if($r[0]>=300)echo json_encode($r,JSON_UNESCAPED_UNICODE),"\n";
 $r=req(101,'PUT',"system-apps/1/columns/$c/publish",['scopes'=>[['data_scope'=>'manage_all','member_scope'=>'all']],'form_key'=>(string)$c,'definition_id'=>$def[$c]]);if($r[0]>=300)echo json_encode($r,JSON_UNESCAPED_UNICODE),"\n";}
$ap=fn($id,$u,$perm=[])=>['id'=>$id,'type'=>'approval','name'=>$id,'approver'=>['mode'=>'member','members'=>[['id'=>$u,'name'=>"u$u",'user_id'=>$u]],'strategy'=>'any'],'buttons'=>array_map(fn($k)=>['key'=>$k,'enabled'=>true],['approve','reject','rollback'])]+($perm?['fields'=>array_map(fn($k,$v)=>['fieldId'=>$k,'visibility'=>$v],array_keys($perm),$perm)]:[]);
$rule=fn($fid,$op,$v,$sub=false)=>['id'=>'r'.$fid.$v,'fieldId'=>$fid,'fieldLabel'=>$fid,'fieldType'=>'number','isSubfield'=>$sub,'operator'=>$op,'value'=>$v,'value2'=>''];
$cond=fn($rules,$gm=101,$mgr=102)=>['id'=>'c1','type'=>'condition','name'=>'金额','branches'=>[['id'=>'big','name'=>'大额','priority'=>1,'isDefault'=>false,'condition'=>['logic'=>'any','rules'=>$rules],'children'=>[$ap('总经理',$gm)]],['id'=>'small','name'=>'其他情况','priority'=>9,'isDefault'=>true,'condition'=>['logic'=>'all','rules'=>[]],'children'=>[$ap('经理',$mgr)]]]];
$first=true; $enable=function($nodes)use(&$first){$b=['system_id'=>1,'column_id'=>11,'flow'=>['nodes'=>$nodes,'settings'=>['revokeRule'=>'any']]];if($first){$r=req(101,'POST','approval-flows',$b);$v=$r[1]['id'];$first=false;}else{$v=req(101,'POST','approval-flows/versions',['system_id'=>1,'column_id'=>11])[1]['id'];req(101,'POST','approval-flows',$b+['id'=>$v]);}$r=req(101,'POST',"approval-flows/$v/enable",['system_id'=>1]);if($r[0]!==200)echo '启用失败 ',json_encode($r,JSON_UNESCAPED_UNICODE),"\n";};
$K=function($a){$o=[];foreach($a as $k=>$v)$o["k_$k"]=$v;return $o;};
$post=fn($c,$root,$lines=[],$mode='submit',$u=104)=>req($u,'POST','forms/instances',['definition_id'=>$def[$c],'submit_mode'=>$mode,'root_values'=>$K($root),'subform_values'=>$lines?['lines'=>array_map($K,$lines)]:[],'system_id'=>1,'column_id'=>$c]);
$patch=fn($c,$id,$root,$lines=null,$mode=null,$u=104)=>req($u,'PATCH','forms/instances',['definition_id'=>$def[$c],'mongo_instance_id'=>$id,'root_values'=>$K($root),'system_id'=>1,'column_id'=>$c]+($mode?['submit_mode'=>$mode]:[])+($lines!==null?['subform_values'=>['lines'=>array_map($K,$lines)]]:[]));
$get=fn($c,$id,$u=101)=>req($u,'GET',"forms/instances/detail?system_id=1&column_id=$c&definition_id={$def[$c]}&mongo_instance_id=$id")[1];
$root=function($d){return $d['root_values']??$d['data']['root_values']??[];}; $mid=fn($r)=>$r[1]['mongo_instance_id']??$r[1]['instance_id']??'';
$at=function($id)use($q,$I){$r=$q("select id,status,current_node_id n,field_map from $I where form_instance_id='$id' order by id desc limit 1");return $r[0]??['id'=>0,'status'=>'','n'=>'','field_map'=>''];};
$task=fn($id)=>(int)($q("select id from $T where instance_id=".$at($id)['id']." and status='pending' order by id desc limit 1")[0]['id']??0);
$act=fn($u,$id,$a,$x=[])=>req($u,'POST',"approval-runtime/tasks/".$task($id)."/actions",['system_id'=>1,'action'=>$a]+$x);

echo "== 普通表单（栏目 10）\n";
$good=['name'=>'a','qty'=>2,'price'=>3.5,'amt'=>7,'sum'=>20,'hid'=>null,'mix'=>0]; $L=[['lq'=>2,'lp'=>5,'ls'=>10],['lq'=>1,'lp'=>10,'ls'=>10]];
$r=$post(10,$good,$L);$id=$mid($r);$v=$root($get(10,$id));t('正常提交原样保存',$r[0]<300&&$v['k_amt']==7&&$v['k_sum']==20,[$r,$v]);
$r=$post(10,['amt'=>1,'sum'=>1]+$good,[['lq'=>2,'lp'=>5,'ls'=>1],$L[1]]);$d=$get(10,$mid($r));$v=$root($d);$ls=$d['subform_values']['lines'][0]['k_ls']??$d['data']['subform_values']['lines'][0]['k_ls']??null;
t('假合计新增：'.($E?'换成服务端的值':'原样收下（现状）'),$r[0]<300&&($E?$v['k_amt']==7&&$v['k_sum']==20&&$ls==10:$v['k_amt']==1&&$v['k_sum']==1&&$ls==1),[$r,$v,$ls]);
$r=$post(10,['amt'=>1]+$good,$L,'draft');$v=$root($get(10,$mid($r)));t('草稿里的假合计：'.($E?'换掉':'收下'),$r[0]<300&&$v['k_amt']==($E?7:1),[$r,$v]);
$r=$patch(10,$id,['amt'=>1]);t('编辑改成假值：'.($E?'拒绝':'收下'),$E?$r[0]===422:$r[0]===200,$r);if($E)echo '     提示：',$r[1]['message']??'',"\n"; if(!$E)$patch(10,$id,['amt'=>7]);
$r=$patch(10,$id,['name'=>'b','qty'=>2,'price'=>3.5,'amt'=>7,'sum'=>20,'mix'=>0],$L);t('编辑不改数，原值放行',$r[0]===200,$r);
$r=$patch(10,$id,['qty'=>4,'amt'=>14,'sum'=>20,'mix'=>0],$L);t('编辑改数量，合计重算放行',$r[0]===200&&$root($get(10,$id))['k_amt']==14,$r);
$r=$patch(10,$id,['sum'=>20],[['lq'=>50,'lp'=>5,'ls'=>10],$L[1]]);t('编辑明细、默认值公式没重算（现有行为）放行',$r[0]===200,$r);
$r=$patch(10,$id,['sum'=>260],[['lq'=>50,'lp'=>5,'ls'=>250],$L[1]]);t('编辑明细、公式是新算的值也放行',$r[0]===200,$r);
$r=$patch(10,$id,['sum'=>260],[['lq'=>50,'lp'=>5,'ls'=>3],$L[1]]);t('编辑明细里的假小计：'.($E?'拒绝':'收下'),$E?$r[0]===422:$r[0]===200,$r);
$r=req(104,'POST','forms/instances/subform-lines',['definition_id'=>$def[10],'mongo_instance_id'=>$id,'subform_field_id'=>'lines','values'=>['k_lq'=>3,'k_lp'=>3,'k_ls'=>1],'system_id'=>1,'column_id'=>10]);$d=$get(10,$id);$n=$d['subform_values']['lines']??$d['data']['subform_values']['lines']??[];t('单独加一行，假小计：'.($E?'换掉':'收下'),$r[0]<300&&end($n)['k_ls']==($E?9:1),[$r,$n]);
echo "== 电脑端、手机端真实程序打包的提交内容\n"; passthru('cd /srv/jdy-work/XI/cmp && node client.mjs'); $lg=fn()=>array_sum(array_map(fn($x)=>count(file($x)),glob("$B/run/formula-*.log"))); $pb=fn()=>array_sum(array_map(fn($x)=>substr_count(file_get_contents($x),'"why":'),glob("$B/run/formula-*.log")));
foreach(json_decode(file_get_contents("$B/run/client.json"),true) as $i=>$c){$n=$pb();$r=req(104,'POST','forms/instances',['definition_id'=>$def[10],'submit_mode'=>'submit','system_id'=>1,'column_id'=>10]+$c['p']);$d=$get(10,$mid($r));$sv=$d['subform_values']??$d['data']['subform_values']??[];$v=$root($d);$x=[];foreach($c['p']['root_values'] as $k=>$w)if(($v[$k]??null)!=$w)$x[$k]=[$w,$v[$k]??null];foreach($c['p']['subform_values']['lines']??[] as $j=>$w)if(($sv['lines'][$j]??null)!=$w)$x["行$j"]=[$w,$sv['lines'][$j]??null];t($c['who'].' 第'.intdiv($i,2).'份：原样保存、核对没有报不一致（合计 '.json_encode($v['k_amt']??null).'，总价 '.json_encode($v['k_sum']??null).'）',$r[0]<300&&!$x&&$pb()===$n,[$r,$x]);}
$r=$post(10,['qty'=>100,'price'=>100,'amt'=>10000]+$good,$L);$id=$mid($r);$d=$get(10,$id);$sv=$d['subform_values']??$d['data']['subform_values']??[];file_put_contents("$B/run/rec.json",json_encode($root($d)+$sv));passthru('cd /srv/jdy-work/XI/cmp && node client-edit.mjs');$ed=json_decode(file_get_contents("$B/run/edit.json"),true);
$ep=fn($p)=>req(104,'PATCH','forms/instances',['definition_id'=>$def[10],'mongo_instance_id'=>$id,'system_id'=>1,'column_id'=>10]+$p);
$r=$ep($ed[0]);t('手机端打开编辑、什么都不改就保存：放行，合计不变',$r[0]===200&&$root($get(10,$id))['k_amt']==10000,[$r,$ed[0]]);
$r=$ep($ed[1]);t('手机端改数量后保存：放行，合计变 20000',$r[0]===200&&$root($get(10,$id))['k_amt']==20000,[$r,$ed[1]]);
$ed[1]['root_values']['k_amt']=3;$r=$ep($ed[1]);t('手机端编辑包里改合计：'.($E?'拒绝':'收下'),$E?$r[0]===422&&str_contains($r[1]['message']??'','「合计」'):$r[0]===200,$r);
echo "== 校验规则\n";
$r=req(101,'POST','forms/rules',['system_id'=>1,'column_id'=>10,'type'=>'range','config'=>['field'=>'k_amt','max'=>['kind'=>'value','value'=>1000]]]);t('建规则 合计不超过 1000',$r[0]<300,$r);$rid=$r[1]['data']['rule']['id']??'';
$r=$post(10,['qty'=>100,'price'=>100,'amt'=>1]+$good);t('假合计绕过校验规则：'.($E?'拦住':'绕过了（现状）'),$E?$r[0]===422&&($r[1]['code']??'')==='FORM_RULE_VIOLATION':$r[0]<300,$r);
$r=$post(10,$good,$L);t('正常数据过规则',$r[0]<300,$r);
$imp=function($rows,$dm='skip',$df=[])use($def){$h=['X-System-Id'=>1];$b=['system_id'=>1,'column_id'=>10,'definition_id'=>$def[10]];$r=req(101,'POST','forms/instances/import/start',$b+['file_name'=>'a.xlsx','total_rows'=>count($rows),'dedupe_mode'=>$dm,'dedupe_fields'=>$df],$h);$j=$r[1]['data']['job_id']??$r[1]['data']['job']['id']??0;$rs=[];foreach($rows as $i=>$v)$rs[]=['row_no'=>$i+2,'values'=>$v];$c=req(101,'POST','forms/instances/import/commit',$b+['job_id'=>$j,'batch_no'=>1,'rows'=>$rs],$h);req(101,'POST','forms/instances/import/finish',$b+['job_id'=>$j],$h);return $j?$c:$r;};
echo "== 导入\n";
$r=$imp([['k_name'=>'导1'.$S0,'k_qty'=>'3','k_hid'=>'5','k_mix'=>'1']]);$x=$r[1]['data']['rows'][0]??$r[1]['data']['results'][0]??[];$iid=$x['instance_id']??'';$v=$root($get(10,$iid));t('导入新增的假公式列：'.($E?'换成服务端的':'收下'),$r[0]===200&&($v['k_mix']??null)==($E?15:1),[$r,$v]);
$r=$imp([['k_name'=>'导1'.$S0,'k_qty'=>'3','k_mix'=>'2']],'update',['k_name']);$x=$r[1]['data']['rows'][0]??$r[1]['data']['results'][0]??[];t('导入更新的假公式列：'.($E?'这一行报错':'收下'),$E?($x['result']??'')==='failed':($x['result']??'')==='updated',$r);if($E)echo '     提示：',$x['errors'][0]['message']??'',"\n";
$r=req(101,'POST','forms/rules',['system_id'=>1,'column_id'=>10,'type'=>'range','config'=>['field'=>'k_rnd','max'=>['kind'=>'value','value'=>5]]]);$r2=$post(10,$good+['rnd'=>0.5],$L);t('规则用到随机数字段：'.($E?'不放行':'照旧'),$E?$r2[0]===422:$r2[0]<300,[$r,$r2]);if($E)echo '     提示：',$r2[1]['message']??'',"\n";

echo "== 审批（栏目 11）\n";
$enable([$cond([$rule('amt','gt','1000'),$rule('sum','gt','1000')])]);
$r=$post(11,['qty'=>100,'price'=>100,'amt'=>10000]+$good,$L);t('真合计一万走总经理',$r[0]<300&&$at($mid($r))['n']==='总经理',[$r,$at($mid($r))]);
$r=$post(11,['qty'=>100,'price'=>100,'amt'=>1]+$good,$L);$id=$mid($r);t('【绕过】合计改成 1：'.($E?'仍走总经理，存的是一万':'走了经理（问题重现）'),$r[0]<300&&$at($id)['n']===($E?'总经理':'经理')&&$root($get(11,$id))['k_amt']==($E?10000:1),[$r,$at($id)]);
$cl=array_slice(json_decode(file_get_contents("$B/run/client.json"),true),0,2); $ids=[];
foreach($cl as $c){$sub=fn($p)=>req(104,'POST','forms/instances',['definition_id'=>$def[11],'submit_mode'=>'submit','system_id'=>1,'column_id'=>11]+$p);
 $r=$sub($c['p']);$ids[$c['who']]=$mid($r);t($c['who'].'真实打包提交审批：合计一万走总经理',$at($mid($r))['n']==='总经理',[$r,$at($mid($r))]);
 $p=$c['p'];$p['root_values']['k_amt']=1;$p['root_values']['k_sum']=1;$r=$sub($p);$x=$at($mid($r));t('【绕过】'.$c['who'].'打包后把合计改成 1：'.($E?'仍走总经理':'走了经理（问题重现）'),$x['n']===($E?'总经理':'经理'),[$r,$x]);}
t('回包里没有服务端的公式数据',!str_contains(json_encode($r),'formula')&&!str_contains(json_encode(req(101,'GET','approval-runtime/instances/'.$at($id)['id'].'?system_id=1')),'_jdy2_formula'),$r);
$r=$post(11,['sum'=>1]+$good,[['lq'=>1000,'lp'=>5,'ls'=>1]]);t('【绕过】明细小计和总价都改：'.($E?'仍走总经理':'走了经理'),$at($mid($r))['n']===($E?'总经理':'经理'),[$r,$at($mid($r))]);
$r=$post(11,$good,$L);t('小额走经理',$at($mid($r))['n']==='经理',[$r,$at($mid($r))]);
$r=$post(11,['qty'=>100,'price'=>100,'amt'=>1]+$good,$L,'draft');$id=$mid($r);$r=$patch(11,$id,['name'=>'x'],null,'submit');t('先存假草稿再提交：'.($E?'仍走总经理':'走了经理'),$r[0]===200&&$at($id)['n']===($E?'总经理':'经理'),[$r,$at($id)]);
$r=$post(11,['qty'=>1,'price'=>1,'amt'=>1]+$good,$L,'draft');$id=$mid($r);$r=$patch(11,$id,['sum'=>20],[['lq'=>1000,'lp'=>5,'ls'=>10],$L[1]],'submit');t('旧总价没重算就提交：放行，条件'.($E?'按新值走总经理':'按旧值走经理'),$r[0]===200&&$at($id)['n']===($E?'总经理':'经理'),[$r,$at($id)]);
$r=$post(11,$good,$L);$id=$mid($r);$a=$act(102,$id,'rollback',['target_node_id'=>'__initiator__','comment'=>'请改']);if($at($id)['status']!=='returned')$a=$act(102,$id,'rollback');$st=$at($id)['status'];
if($st==='returned'){$r=$patch(11,$id,['qty'=>100,'price'=>100,'amt'=>7],null,'submit');$n=$at($id)['n'];t('退回后改数量、合计留旧值重交：条件'.($E?'按新值走总经理':'按旧值走经理'),$r[0]===200&&$n===($E?'总经理':'经理'),[$r,$at($id)]);
 }else t('退回',false,[$a,$at($id)]);
$r=$post(11,$good,$L);$id=$mid($r);req(104,'POST','approval-runtime/instances/'.$at($id)['id'].'/revoke',['system_id'=>1]);$r=$patch(11,$id,['qty'=>100,'price'=>100,'amt'=>3],null,'submit');t('撤回后改成假合计重交：'.($E?'拒绝':'收下走经理'),$E?$r[0]===422:$r[0]===200&&$at($id)['n']==='经理',[$r,$at($id)]);
echo "== 审批人改字段\n";
$enable([$ap('一审',102,['qty'=>'editable','amt'=>'editable','mix'=>'editable','hid'=>'hidden','price'=>'readonly']),$cond([$rule('amt','gt','1000'),$rule('mix','gt','1000')])]);
$g=['qty'=>2,'price'=>100,'amt'=>200,'hid'=>9,'mix'=>18]+$good;
$r=$post(11,$g,$L);$id=$mid($r);$r=$patch(11,$id,['qty'=>50,'amt'=>200],null,null,102);t('审批人改数量、合计没跟着变：能存',$r[0]===200,$r);
$r=$patch(11,$id,['qty'=>50,'amt'=>5],null,null,102);t('审批人交假合计（算式里的字段他都看得到）：'.($E?'拒绝':'收下'),$r[0]===($E?422:200),$r);echo '     结果：',$r[0],' 库里合计 ',$root($get(11,$id))['k_amt'],"\n";
$a=$act(102,$id,'approve');t('审批人同意后按条件走：'.($E?'总经理':'经理'),$at($id)['n']===($E?'总经理':'经理'),[$a,$at($id)]);
$r=$post(11,$g,$L);$id=$mid($r);$r=$patch(11,$id,['qty'=>200,'mix'=>7],null,null,102);$v=$root($get(11,$id))['k_mix'];t('含隐藏底价的公式，审批人交假值：'.($E?'不改存的值、回包不带底价':'收下'),$r[0]===200&&$v==($E?18:7)&&!str_contains(json_encode($r[1]),'k_hid'),[$r,$v]);
$a=$act(102,$id,'approve');t('条件：'.($E?'按含底价的真值走总经理':'经理'),$at($id)['n']===($E?'总经理':'经理'),[$a,$at($id)]);
echo "== 算不了的字段\n";
$enable([$cond([$rule('rnd','gt','0.5')])]);$r=$post(11,$good+['rnd'=>0.1],$L);t('条件用到随机数：'.($E?'提交时讲明原因、不放行':'照旧按提交值走'),$E?str_contains(json_encode($r,JSON_UNESCAPED_UNICODE),'公式'):$at($mid($r))['n']==='经理',[$r,$at($mid($r))]);if($E)echo '     结果：',$r[0],' ',json_encode($r[1]['message']??$r[1]['approval']??$r[1],JSON_UNESCAPED_UNICODE),"\n";
$enable([$ap('一审',102),$cond([$rule('rnd','gt','0.5')])]);$r=$post(11,$good+['rnd'=>0.1],$L);$id=$mid($r);$a=$act(102,$id,'approve');$i=$at($id);t('流转到一半碰到：'.($E?'暂停等管理员':'照旧'),$E?$i['status']==='paused':$i['n']==='经理',[$a,$i]);
echo "合计 $mode 通过 $ok 失败 $bad\n";
