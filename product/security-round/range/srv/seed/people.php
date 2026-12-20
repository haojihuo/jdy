<?php
// 靶场身份（product/38 第 2 节）。编号固定，谁都可以照着用。l=角色 s=可搭建范围：all 全部系统 / A 只管 A 系统 / none；m=有没有勾「表单设计维护」
$P=[
 1=>['c'=>1,'n'=>'平台超管','k'=>'plat_super','l'=>'super_admin'], 2=>['c'=>1,'n'=>'平台普通管理员','k'=>'plat_admin','l'=>'admin','s'=>'all','m'=>1], 3=>['c'=>1,'n'=>'平台审核人','k'=>'plat_reviewer','l'=>'admin','s'=>'none'], 4=>['c'=>1,'n'=>'平台普通员工','k'=>'plat_emp','l'=>'employee'], 5=>['c'=>1,'n'=>'平台超管二号','k'=>'plat_super2','l'=>'super_admin'],
 // 6、7、8 故意不登记成平台员工，4 也没登记：测「对照表里查不到就拒绝」。9 登记了但已停用
 6=>['c'=>1,'n'=>'平台未登记超管','k'=>'plat_unreg_super','l'=>'super_admin'], 7=>['c'=>1,'n'=>'平台未登记超管二号','k'=>'plat_unreg_super2','l'=>'super_admin'], 8=>['c'=>1,'n'=>'平台未登记管理员','k'=>'plat_unreg_admin','l'=>'admin','s'=>'all','m'=>1], 9=>['c'=>1,'n'=>'平台已停用员工','k'=>'plat_staff_off','l'=>'super_admin'],
 // 10、11 是同一个人（张三）的两个账号，被登记成了两位员工：测「一个人走完双审」
 10=>['c'=>1,'n'=>'张三','k'=>'plat_twin1','l'=>'super_admin'], 11=>['c'=>1,'n'=>'张三','k'=>'plat_twin2','l'=>'super_admin'],
 101=>['c'=>11,'n'=>'甲超管','k'=>'a_super','l'=>'super_admin'], 102=>['c'=>11,'n'=>'甲全范围管理员','k'=>'a_admin','l'=>'admin','s'=>'all','m'=>1], 103=>['c'=>11,'n'=>'甲只管A系统管理员','k'=>'a_admin_a','l'=>'admin','s'=>'A','m'=>1], 104=>['c'=>11,'n'=>'甲没勾维护管理员','k'=>'a_admin_nomaint','l'=>'admin','s'=>'all'], 105=>['c'=>11,'n'=>'甲普通员工','k'=>'a_emp','l'=>'employee'], 106=>['c'=>11,'n'=>'甲停用员工','k'=>'a_disabled','l'=>'employee'], 107=>['c'=>11,'n'=>'甲刚被收回权限','k'=>'a_revoked','l'=>'admin','s'=>'all','m'=>1], 108=>['c'=>11,'n'=>'甲员工二号','k'=>'a_emp2','l'=>'employee'],
 201=>['c'=>12,'n'=>'乙超管','k'=>'b_super','l'=>'super_admin'], 202=>['c'=>12,'n'=>'乙全范围管理员','k'=>'b_admin','l'=>'admin','s'=>'all','m'=>1], 203=>['c'=>12,'n'=>'乙只管A系统管理员','k'=>'b_admin_a','l'=>'admin','s'=>'A','m'=>1], 204=>['c'=>12,'n'=>'乙没勾维护管理员','k'=>'b_admin_nomaint','l'=>'admin','s'=>'all'], 205=>['c'=>12,'n'=>'乙普通员工','k'=>'b_emp','l'=>'employee'], 206=>['c'=>12,'n'=>'乙停用员工','k'=>'b_disabled','l'=>'employee'], 207=>['c'=>12,'n'=>'乙刚被收回权限','k'=>'b_revoked','l'=>'admin','s'=>'all','m'=>1],
 301=>['c'=>21,'n'=>'服务商超管','k'=>'p_super','l'=>'super_admin'], 302=>['c'=>21,'n'=>'服务商员工','k'=>'p_emp','l'=>'employee'], 303=>['c'=>21,'n'=>'被委托的服务商员工','k'=>'p_delegate','l'=>'admin','s'=>'all','m'=>1],
];
// 复测人员自己的企业（range.sh newco）：照甲的 8 个身份另造一套，用户编号 = 企业编号*100+1…8
if($n=getenv('NEWCO')){ [$c,$k]=explode(':',$n); $c=(int)$c; $o=[]; if(str_starts_with($k,'s10')) $P+=[109=>['c'=>11,'n'=>'甲AI编辑一','k'=>'a_ai1','l'=>'employee'],110=>['c'=>11,'n'=>'甲AI编辑二','k'=>'a_ai2','l'=>'employee'],111=>['c'=>11,'n'=>'甲只看本人','k'=>'a_own','l'=>'employee'],112=>['c'=>11,'n'=>'甲看不到隐藏列','k'=>'a_nohide','l'=>'employee'],113=>['c'=>11,'n'=>'甲没有系统权限','k'=>'a_noacc','l'=>'employee']]; foreach($P as $id=>$u) if($u['c']===11){ $u['c']=$c; $u['k']=$k.substr($u['k'],1); $u['n']=str_replace('甲',strtoupper($k).' ',$u['n']); $o[$c*100+$id-100]=$u; } return $o; }
return $P;
