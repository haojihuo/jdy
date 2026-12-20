<?php
// 自建企业收尾：停用 …06、收回 …07 的管理员（凭证都还在），做法和甲乙一样
require __DIR__.'/lib.php'; [$c,$k]=explode(':',getenv('NEWCO')); $c=(int)$c; $dis=$c*100+6; $rev=$c*100+7;
api($k.'_super','PATCH',"org/members/$rev",['permission_level'=>'employee'],$x); echo "收回 $rev 管理员 [$x]\n"; if($x>=300){ q("company_$c","update iam_user set permission_level='employee' where user_id=$rev"); q('newcube_users',"update user_companies set permission_level='employee' where user_id=$rev"); echo "改用直接改库\n"; }
q("company_$c","update iam_user set employment_status=0 where user_id=$dis"); q('newcube_users',"update user_companies set member_status='disabled' where user_id=$dis and company_id=$c"); echo "停用 $dis\n";
