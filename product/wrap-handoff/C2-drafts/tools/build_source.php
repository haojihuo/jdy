<?php
// 草稿 → 平台企业 1 里的源系统（在 ai-service 里跑，走它的真实发布器）。用法：php build_source.php jxc [...]
require __DIR__.'/lib.php'; laravel('src/ai-service');
use App\Domain\Generation\Contract\{FieldNormalizer,FormDocumentFactory}; use App\Domain\Generation\Artifacts\PrintTemplateBuilder; use App\Publish\{BlueprintImporter,TenantWriter};
$out=is_file(W.'/run/sources.json')?json_decode(file_get_contents(W.'/run/sources.json'),true):[]; $samples=[12,13,14];
foreach(array_slice($argv,1) as $slug){ try{
 $d=json_decode(file_get_contents(W."/drafts/systems/$slug.json"),true); $cols=[];$forms=[];$flat=[];$notes=[]; $byKey=array_column($d['columns'],null,'key');
 $role=[]; foreach($d['roles'] as $i=>$r) $role[$r['key']]=['key'=>$r['key'],'name'=>$r['name'],'members'=>[$samples[$i]]];
 $lab=function($fs)use(&$lab){$m=[];foreach($fs as $f){$m[$f['code']]=$f['label'];}return $m;};
 $conv=function($fs)use(&$conv,$byKey,$lab){return array_map(function($f)use($conv,$byKey,$lab){$n=$f+['key'=>$f['code']]; if($f['type']==='select_data'){$L=$lab($byKey[$f['source']]['fields']);$n['relation']=['targetFormKey'=>$f['source'],'displayFields'=>array_map(fn($c)=>$L[$c],$f['display']),'fillMappings'=>array_map(fn($a,$b)=>['from'=>$a,'to'=>$b],array_keys($f['map']??[]),array_values($f['map']??[]))];} if(isset($f['children']))$n['children']=$conv($f['children']); return $n;},$fs);};
 foreach($d['columns'] as $c){ $cols[]=['key'=>$c['key'],'name'=>$c['name'],'node_type'=>$c['type'],'parent_key'=>$c['parent']??null];
  if(empty($c['fields']))continue; $r=(new FieldNormalizer)->normalize($conv($c['fields'])); $flat[$c['key']]=$r['fields']; foreach($r['notes'] as $n)$notes[]=$c['name'].'：'.$n['message']; }
 $find=function($key,$code,$pid=null,$any=false)use(&$flat){foreach($flat[$key] as $f)if($f['code']===$code&&($any||$f['parentId']===$pid))return $f;return null;};
 // 关联字段落真实字段 id
 foreach($flat as $k=>&$fs) foreach($fs as &$f){ $s=&$f['specialSettings']; if(isset($s['__targetFormKey'])){ $t=$s['__targetFormKey']; $rules=[]; foreach($s['__mappingRules']??[] as $i=>$m){$a=$find($t,$m['from']);$b=$find($k,$m['to'],$f['parentId']); if(!$a||!$b){$notes[]="映射断 $k.$m[from]->$m[to]";continue;} $rules[]=['id'=>'map_'.($i+1).'_'.substr(md5($a['id'].$b['id']),0,6),'sourceFieldId'=>$a['id'],'sourceDisplayPath'=>$a['label'],'sourceType'=>$a['type'],'targetFieldId'=>$b['id'],'targetFieldLabel'=>$b['label']];}
   $s['sourceFormName']=$byKey[$t]['name'];$s['mappingRules']=$rules;$s['processConfigured']=$rules!==[];unset($s['__mappingRules']);} unset($s); } unset($fs,$f);
 $bp=['app'=>['name'=>$d['system'],'description'=>$d['description']??null],'columns'=>$cols,'forms'=>[],'print_templates'=>[],'approval_flows'=>[],'dashboards'=>[]];
 $src=fn($mode,$members=[])=>['mode'=>$mode,'members'=>$members,'roles'=>[],'memberFieldId'=>'','memberFieldLabel'=>'','memberFieldMulti'=>false,'deptLeaderLevel'=>1];
 $mem=fn($rk)=>array_map(fn($i)=>['id'=>$i,'name'=>$role[$rk]['name']],$role[$rk]['members']);
 foreach($d['columns'] as $c){ $k=$c['key'];
  if(isset($flat[$k])) $bp['forms'][$k]=FormDocumentFactory::make($c['name'],$flat[$k]);
  if(!empty($c['approval'])){ $later=array_values(array_filter(array_column($c['approval'],'role')))[0]??($d['roles'][0]['key']??null); $nodes=[];
   foreach($c['approval'] as $i=>$a){ $fb=$a['mode']==='deptLeader'?$later:null; $nodes[]=['id'=>'appr_'.($i+1),'type'=>'approval','name'=>$a['name'],'approver'=>($a['mode']==='role'?$src('member',$mem($a['role'])):$src('deptLeader'))+['strategy'=>'any'],'cc'=>$src('member'),'fields'=>[],
    'buttons'=>[['key'=>'approve','name'=>'同意','label'=>'同意','enabled'=>true],['key'=>'reject','name'=>'拒绝','label'=>'拒绝','enabled'=>true],['key'=>'transfer','name'=>'转交','label'=>'转交','enabled'=>true]],
    'advanced'=>['autoApprove'=>['initiator','adjacent'],'emptyPolicy'=>$fb?'toMember':'pause','emptyPolicyMembers'=>$fb?$mem($fb):[]],'signature'=>['enabled'=>false,'required'=>false]]; }
   $bp['approval_flows'][]=['__columnKey'=>$k,'flow'=>['nodes'=>$nodes,'settings'=>['revokeRule'=>'before_approve']]]; }
  if(!empty($c['print'])){ $p=$c['print']; $sub=$p['subform']??null; $long=array_values(array_filter($p['fields'],fn($x)=>($find($k,$x)['type']??'')==='textarea')); $head=array_values(array_diff($p['fields'],$long));
   $blocks=[['type'=>'title'],['type'=>'header_pairs','columns'=>2]]; if($sub)$blocks[]=['type'=>'subform_table']; if($long)$blocks[]=['type'=>'footer_block']; $blocks[]=['type'=>'signature_row','labels'=>$p['sign']];
   $subCols=$sub?array_values(array_map(fn($f)=>$f['code'],array_filter(array_column($c['fields'],null,'code')[$sub]['children'],fn($f)=>$f['type']!=='select_data'))):[];
   $r=(new PrintTemplateBuilder)->build(['skeleton'=>['cols'=>[110,230,110,230],'blocks'=>$blocks]],['titleText'=>$p['name'],'headerFieldKeys'=>$head,'footerFieldKeys'=>$long,'subformFieldKey'=>$sub,'subformColumnKeys'=>$subCols],$flat[$k],$c['name']); foreach($r['notes'] as $n)$notes[]='打印 '.$p['name'].'：'.$n['message'];
   $bp['print_templates'][]=['name'=>$p['name'],'__columnKey'=>$k,'data'=>$r['data']]; }
  if($c['type']==='dashboard'){ $ws=[];$m=count(array_filter($c['widgets'],fn($w)=>$w['type']==='metric'));$y=$m?12:0;$mi=0;$ci=0; $ref=function($s,$code)use($find,&$flat){$f=$find($s,$code); if(!$f)throw new Exception("看板字段找不到 $s.$code 现有：".implode(',',array_column($flat[$s],'code')));return ['code'=>$f['code'],'label'=>$f['label']];};
   foreach($c['widgets'] as $w){ if($w['type']==='metric'){$pos=['x'=>intdiv(60,$m)*$mi++,'y'=>0,'w'=>intdiv(60,$m),'h'=>12];}elseif($w['type']==='table'){ if($ci%2){$ci++;$y+=32;} $pos=['x'=>0,'y'=>$y,'w'=>60,'h'=>36];$y+=36;}else{$pos=['x'=>$ci%2?30:0,'y'=>$y,'w'=>30,'h'=>32]; if($ci++%2)$y+=32;}
    $x=['kind'=>$w['type'],'column_key'=>$w['source'],'title'=>$w['title'],'position'=>$pos]; if(isset($w['by']))$x['dimension']=$ref($w['source'],$w['by']); if(isset($w['field']))$x['metric']=$ref($w['source'],$w['field'])+['aggregation'=>$w['agg'],'alias'=>$w['agg']==='count'?'数量':$ref($w['source'],$w['field'])['label']]; if(isset($w['fields']))$x['fields']=array_map(fn($f)=>$ref($w['source'],$f),$w['fields']); $ws[]=$x; }
   $bp['dashboards'][]=['__columnKey'=>$k,'name'=>$c['name'],'widgets'=>$ws]; }
 }
 // 配置里的「谁能用」在建表单之前先写（importer 只给没有发布记录的表单写默认）—— 栏目号要先有，所以建完再覆盖
 $wr=new TenantWriter(1,1); $oc=(new BlueprintImporter)->import($wr,$bp,[],fn()=>null,['skip_data_flows'=>true]); $im=$oc->idMap; $sys=(int)$im['app']['id']; if(!empty($out[$slug]['system_id']))gw(1,'DELETE','system-apps/'.$out[$slug]['system_id']); ok(1,'PUT',"system-apps/$sys/access-members",['iam_user_ids'=>[11,12,13,14]],'系统成员');
 foreach($d['columns'] as $c){ if(!in_array($c['type'],['form','flow_form','dashboard']))continue; $col=(int)$im['columns'][$c['key']]; $rk=$c['roles']??[]; $ids=array_merge([],...array_map(fn($x)=>$role[$x]['members'],$rk));
  $mg=$ids?:array_merge(...array_column($role,'members')); $sc=[['name'=>'管理全部数据','data_scope'=>'manage_all','member_scope'=>'custom','iam_user_ids'=>$mg,'sort_order'=>0]];
  if(!$rk&&$c['type']!=='dashboard')$sc[]=['name'=>'全员填写、看自己的','data_scope'=>'manage_own','member_scope'=>'all','sort_order'=>1];
  $r=gw(1,'PUT',"system-apps/$sys/columns/$col/publish",['form_key'=>(string)$col,'scopes'=>$sc],$code); if($code!==200)$notes[]="发布范围 {$c['name']} $code ".cut($r,200); }
 $out[$slug]=['system_id'=>$sys,'roles'=>array_values($role),'columns'=>$im['columns']]; echo "== $slug system=$sys status={$oc->status} ",json_encode($oc->errors,JSON_UNESCAPED_UNICODE),"\n"; foreach(array_unique($notes) as $n)echo "  - $n\n";
 file_put_contents(W.'/run/sources.json',json_encode($out,JSON_UNESCAPED_UNICODE));
 }catch(Throwable $e){ echo "== $slug 失败 ",$e->getMessage(),' @',$e->getLine(),"\n"; } }
file_put_contents(W.'/run/sources.json',json_encode($out,JSON_UNESCAPED_UNICODE));
