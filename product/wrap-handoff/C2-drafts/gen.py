import json,os,sys
OUT=sys.argv[1]
def f(code,type,label,req=0,**k):
    d=dict(code=code,type=type,label=label)
    if req: d['required']=True
    d.update(k); return d
no=lambda c,l:f(c,'serial_number',l)
T=lambda c,l,r=0,**k:f(c,'input_text',l,r,**({'maxLength':100}|k))
A=lambda c,l,r=0,**k:f(c,'textarea',l,r,**k)
N=lambda c,l,r=0,**k:f(c,'number',l,r,**k)
M=lambda c,l,r=0,**k:f(c,'number',l,r,semantic='money',precision=2,**k)
D=lambda c,l,r=0,**k:f(c,'date_time',l,r,**({'format':'YYYY-MM-DD'}|k))
S=lambda c,l,o,r=0,**k:f(c,'select',l,r,options=o.split('/'),**k)
R=lambda c,l,o,r=0,**k:f(c,'radio',l,r,options=o.split('/'),**k)
P=lambda c,l,r=0,**k:f(c,'member_picker',l,r,**k)
DP=lambda c,l,r=0,**k:f(c,'department_picker',l,r,**k)
FILE=lambda c='files',l='附件':f(c,'attachment',l)
IMG=lambda c,l,r=0:f(c,'image_upload',l,r)
# 平台的选择弹窗只取「显示的列」，没显示的列带不出值，所以要带出的列一律显示
L=lambda c,l,src,disp,r=0,**m:f(c,'select_data',l,r,source=src,display=disp.split('/')+[x for x in m if x not in disp.split('/')],**({'map':m} if m else {}))
SUB=lambda c,l,*ch:f(c,'subform',l,1,children=list(ch))
def col(key,type,name,*fields,**k):
    d=dict(key=key,type=type,name=name)
    for x in('parent','publish','roles'):
        if x in k: d[x]=k.pop(x)
    if fields: d['fields']=list(fields)
    d.update(k); return d
form=lambda k,n,*a,**kw:col(k,'form',n,*a,**kw)
flow=lambda k,n,*a,**kw:col(k,'flow_form',n,*a,**kw)
grp=lambda k,n:col(k,'group',n)
lead=lambda n='部门负责人审批':dict(name=n,mode='deptLeader')
role=lambda n,r:dict(name=n,mode='role',role='role:'+r)
pr=lambda name,fields,sign,sub=None:dict(name=name,fields=fields.split('/'),sign=sign.split('/'),**({'subform':sub} if sub else {}))
only=lambda *r:dict(publish='roles',roles=['role:'+x for x in r])
def cnt(t,s,fl): return dict(type='metric',title=t,source=s,field=fl,agg='count')
def tot(t,s,fl): return dict(type='metric',title=t,source=s,field=fl,agg='sum')
def ch(k,t,s,by,fl,agg='count'): return dict(type=k,title=t,source=s,by=by,field=fl,agg=agg)
def tb(t,s,fs): return dict(type='table',title=t,source=s,fields=fs.split('/'))
board=lambda n,*w,**k:col('board','dashboard',n,widgets=list(w),**k)
def sysm(slug,name,roles,*cols):
    b=dict(system=name,roles=[dict(key='role:'+k,name=v) for k,v in roles],columns=list(cols))
    json.dump(b,open(os.path.join(OUT,slug+'.json'),'w'),ensure_ascii=False,indent=1); open(os.path.join(OUT,slug+'.json'),'a').write('\n')

UNIT='个/件/箱/套/台/千克/米'
# 进销存：库存 = 出入库登记的「数量变动」合计（入库为正、出库为负）。采购 / 销售单不会自动改库存，界面和介绍都写明。
sysm('jxc','进销存',[('warehouse','仓管员'),('finance','财务')],
 grp('g_base','基础资料'),
 form('goods','商品档案',no('sku_no','商品编号'),T('goods_name','商品名称',1),T('spec','规格型号'),S('unit','单位',UNIT,1),M('price','参考单价'),N('safe_qty','最低库存',description='低于这个数量时请安排采购'),A('remark','备注'),parent='g_base'),
 form('supplier','供应商',no('sup_no','供应商编号'),T('sup_name','供应商名称',1),T('contact','联系人'),T('contact_way','联系方式'),A('remark','备注'),parent='g_base'),
 flow('purchase','采购单',no('po_no','采购单号'),T('title','采购说明',1),L('supplier','供应商','supplier','sup_name/contact',1,sup_name='sup_name'),T('sup_name','供应商名称'),D('in_date','预计到货日期',1),
  SUB('items','采购明细',L('goods','商品','goods','sku_no/goods_name/spec',1,goods_name='goods_name',price='price'),T('goods_name','商品名称'),N('qty','数量',1,precision=2),M('price','单价',1),M('line_amount','小计',formula='[qty]*[price]')),
  M('amount','采购金额',formula='SUM([line_amount])'),A('remark','备注'),FILE(),
  **only('warehouse','finance'),
  approval=[lead(),role('仓管确认','warehouse'),role('财务审核','finance')],print=pr('采购单','po_no/in_date/sup_name/amount/title','制单人/仓管员/财务','items')),
 flow('sales','销售单',no('so_no','销售单号'),T('title','销售说明',1),T('cust_name','客户名称',1),D('out_date','发货日期',1),
  SUB('items','销售明细',L('goods','商品','goods','sku_no/goods_name/spec',1,goods_name='goods_name',price='price'),T('goods_name','商品名称'),N('qty','数量',1,precision=2),M('price','单价',1),M('line_amount','小计',formula='[qty]*[price]')),
  M('amount','销售金额',formula='SUM([line_amount])'),A('remark','备注'),
  approval=[lead(),role('仓管发货','warehouse')],print=pr('销售出库单','so_no/out_date/cust_name/amount/title','制单人/仓管员/客户签收','items')),
 form('stock','出入库登记',no('st_no','登记编号'),R('kind','类型','入库/出库',1),S('reason','原因','采购入库/销售出库/退货/盘盈/盘亏/其他',1),D('st_date','日期',1,default='@now'),
  L('goods','商品','goods','sku_no/goods_name/spec',1,goods_name='goods_name'),T('goods_name','商品名称'),N('qty','数量',1,precision=2,description='填正数，出库也填正数'),N('change','数量变动',precision=2,formula='IF([kind]="入库",[qty],0-[qty])',description='自动计算：入库为正，出库为负'),T('bill_no','关联单号'),P('operator','经办人',default='@me'),**only('warehouse')),
 board('库存看板',tot('当前库存总量','stock','change'),tot('采购金额合计','purchase','amount'),tot('销售金额合计','sales','amount'),cnt('商品种类','goods','sku_no'),
  ch('bar','各商品当前库存','stock','goods_name','change','sum'),ch('bar','采购金额按供应商','purchase','sup_name','amount','sum'),tb('出入库明细','stock','st_no/kind/reason/st_date/goods_name/qty')))

LV='A 重点/B 普通/C 一般'
sysm('crm','客户管理',[('sales_manager','销售经理')],
 form('customer','客户档案',no('cust_no','客户编号'),T('cust_name','客户名称',1),S('level','客户等级',LV,1,default='B 普通'),S('source_from','客户来源','转介绍/网络/展会/电话/其他',1),T('industry','所属行业'),T('contact','联系人',1),T('contact_way','联系方式'),P('owner','负责人',1,default='@me'),A('remark','备注')),
 form('followup','跟进记录',L('customer','客户','customer','cust_no/cust_name/level',1,cust_name='cust_name'),T('cust_name','客户名称'),R('way','跟进方式','电话/拜访/微信/会议',1),D('follow_date','跟进日期',1,default='@now'),A('content','跟进内容',1),D('next_date','下次跟进日期'),P('follower','跟进人',1,default='@me')),
 flow('opportunity','商机',no('op_no','商机编号'),T('title','商机名称',1),L('customer','客户','customer','cust_no/cust_name/level',1,cust_name='cust_name'),T('cust_name','客户名称'),M('amount','预计金额',1),S('stage','阶段','初步接触/方案报价/谈判/赢单/输单',1,default='初步接触'),D('close_date','预计成交日期'),P('owner','负责人',1,default='@me'),A('remark','需求说明'),FILE(),
  approval=[role('销售经理确认','sales_manager')],print=pr('商机报备单','op_no/title/cust_name/amount/stage/close_date/remark','报备人/销售经理')),
 board('销售看板',cnt('客户总数','customer','cust_no'),cnt('跟进次数','followup','way'),cnt('商机数量','opportunity','op_no'),tot('商机预计金额','opportunity','amount'),
  ch('bar','商机金额按阶段','opportunity','stage','amount','sum'),ch('pie','客户等级分布','customer','level','cust_no'),ch('bar','跟进方式分布','followup','way','way'),ch('pie','客户来源分布','customer','source_from','cust_no'),tb('商机明细','opportunity','op_no/title/cust_name/amount/stage/close_date')))

sysm('oa-approval','OA 审批',[('hr','人事专员'),('admin','行政专员')],
 flow('leave','请假申请',no('lv_no','申请编号'),P('applicant','申请人',1,default='@me'),DP('dept','所在部门',default='@dept'),S('leave_type','请假类型','事假/病假/年假/调休/婚假/产假/其他',1),D('start','开始时间',1,format='YYYY-MM-DD HH:mm'),D('end','结束时间',1,format='YYYY-MM-DD HH:mm'),N('days','请假天数',1,precision=1,description='半天填 0.5'),A('reason','请假事由',1),FILE(),
  approval=[lead('直属领导审批'),role('人事备案','hr')],print=pr('请假单','lv_no/applicant/leave_type/days/start/end/reason','申请人/直属领导/人事')),
 flow('trip','出差申请',no('tr_no','申请编号'),P('applicant','出差人',1,default='@me'),T('dest','目的地',1),D('start','出发日期',1),D('end','返回日期',1),N('days','出差天数',1,precision=1),S('vehicle','交通工具','高铁/飞机/汽车/其他',1),M('budget','费用预算'),A('reason','出差事由',1),
  approval=[lead('直属领导审批')],print=pr('出差申请单','tr_no/applicant/dest/vehicle/start/end/days/budget/reason','出差人/直属领导')),
 flow('seal','用印申请',no('sl_no','申请编号'),P('applicant','申请人',1,default='@me'),T('doc','文件名称',1),S('seal_type','印章类型','公章/合同章/财务章/法人章',1),N('copies','盖章份数',1,default='1'),T('receiver','文件送达单位'),A('reason','用印事由',1),FILE('files','待盖章文件'),
  approval=[lead('直属领导审批'),role('行政用印','admin')],print=pr('用印申请单','sl_no/applicant/doc/seal_type/copies/receiver/reason','申请人/直属领导/行政')),
 board('审批概览',cnt('请假单数','leave','lv_no'),tot('请假总天数','leave','days'),cnt('出差单数','trip','tr_no'),cnt('用印单数','seal','sl_no'),ch('pie','请假类型分布','leave','leave_type','days','sum'),ch('bar','印章使用次数','seal','seal_type','sl_no'),tb('请假明细','leave','lv_no/applicant/leave_type/start/end/days')))

ST='试用/正式/离职'
sysm('hr-roster','人事花名册',[('hr','人事专员')],
 form('employee','员工档案',no('emp_no','工号'),T('emp_name','姓名',1),R('gender','性别','男/女',1),P('member','系统账号',description='员工已开通账号时选择'),DP('dept','部门',1),T('post','岗位',1),D('join_date','入职日期',1),S('edu','学历','高中及以下/大专/本科/硕士及以上'),S('emp_status','状态',ST,1,default='试用'),D('contract_end','合同到期日'),FILE('files','证件与合同'),A('remark','备注'),**only('hr')),
 flow('regular','转正申请',no('rg_no','申请编号'),T('emp_name','姓名',1),T('post','岗位',1),D('join_date','入职日期',1),D('regular_date','拟转正日期',1),A('summary','试用期总结',1),FILE(),
  approval=[lead(),role('人事审核','hr')],print=pr('转正审批表','rg_no/emp_name/post/join_date/regular_date/summary','本人/部门负责人/人事')),
 flow('resign','离职申请',no('rs_no','申请编号'),T('emp_name','姓名',1),T('post','岗位',1),D('last_day','最后工作日',1),S('kind','离职类型','个人原因/合同到期/协商解除/其他',1),A('reason','离职原因',1),A('handover','工作交接说明',1),P('receiver','交接人'),
  approval=[lead(),role('人事审核','hr')],print=pr('离职审批表','rs_no/emp_name/post/last_day/kind/reason/handover','本人/部门负责人/人事')),
 board('人事看板',cnt('档案总数','employee','emp_no'),cnt('转正申请数','regular','rg_no'),cnt('离职申请数','resign','rs_no'),ch('pie','人员状态分布','employee','emp_status','emp_no'),ch('bar','学历分布','employee','edu','emp_no'),ch('bar','离职类型分布','resign','kind','rs_no'),**only('hr')))

CAT='差旅/交通/招待/办公/通讯/其他'
sysm('expense','报销费控',[('finance','财务')],
 form('budget','费用预算',T('dept_name','预算部门',1),N('year','年度',1),S('category','费用类型',CAT,1),M('amount','预算金额',1),A('remark','备注'),**only('finance')),
 flow('claim','费用报销',no('cl_no','报销单号'),P('applicant','报销人',1,default='@me'),T('dept_name','报销部门',1),T('title','报销事由',1),
  SUB('items','费用明细',S('category','费用类型',CAT,1),D('occur','发生日期',1),M('amount','金额',1),T('note','说明')),
  M('total','报销合计',formula='SUM([amount])'),S('main_cat','主要费用类型',CAT,1,description='用于看板统计'),FILE('files','发票与凭证'),A('remark','备注'),
  approval=[lead(),role('财务审核','finance')],print=pr('费用报销单','cl_no/applicant/dept_name/total/title','报销人/部门负责人/财务','items')),
 flow('loan','借款申请',no('ln_no','借款单号'),P('applicant','借款人',1,default='@me'),T('dept_name','借款部门',1),T('title','借款事由',1),M('amount','借款金额',1),D('repay','预计还款日',1),A('remark','备注'),
  approval=[lead(),role('财务审核','finance')],print=pr('借款单','ln_no/applicant/dept_name/amount/repay/title','借款人/部门负责人/财务')),
 board('费用看板',tot('预算合计','budget','amount'),tot('报销合计','claim','total'),tot('借款合计','loan','amount'),cnt('报销单数','claim','cl_no'),ch('bar','各部门预算','budget','dept_name','amount','sum'),ch('bar','各部门报销','claim','dept_name','total','sum'),ch('pie','报销按费用类型','claim','main_cat','total','sum'),tb('报销明细','claim','cl_no/applicant/dept_name/title/main_cat/total'),**only('finance')))

sysm('equipment-inspection','设备巡检',[('inspector','巡检员'),('maintainer','维修负责人')],
 form('device','设备台账',no('dev_no','设备编号'),T('dev_name','设备名称',1),T('model','规格型号'),T('location','安装位置',1),S('cycle','巡检周期','每日/每周/每月',1),D('use_date','投用日期'),S('dev_status','设备状态','运行/停用/维修中',1,default='运行'),P('keeper','责任人'),IMG('photo','设备照片'),A('remark','备注')),
 form('inspect','巡检记录',no('ins_no','记录编号'),L('device','设备','device','dev_no/dev_name/location',1,dev_name='dev_name',location='location'),T('dev_name','设备名称'),T('location','安装位置'),D('inspect_date','巡检时间',1,default='@now',format='YYYY-MM-DD HH:mm'),P('inspector','巡检人',1,default='@me'),R('look','外观与清洁','正常/异常',1),R('run','运行声音与振动','正常/异常',1),R('safe','安全防护装置','正常/异常',1),R('result','巡检结论','正常/异常',1),A('problem','异常说明'),IMG('photo','现场照片'),**only('inspector')),
 flow('repair','报修单',no('rp_no','报修单号'),L('device','设备','device','dev_no/dev_name/location',1,dev_name='dev_name',location='location'),T('dev_name','设备名称'),T('location','安装位置'),A('fault','故障描述',1),S('urgency','紧急程度','一般/紧急/停机',1,default='一般'),P('reporter','报修人',1,default='@me'),M('cost','预计维修费用'),IMG('photo','故障照片'),
  approval=[role('维修负责人派单','maintainer')],print=pr('设备维修单','rp_no/dev_name/location/urgency/reporter/cost/fault','报修人/维修负责人/验收人')),
 board('设备看板',cnt('设备总数','device','dev_no'),cnt('巡检次数','inspect','ins_no'),cnt('报修次数','repair','rp_no'),tot('预计维修费用','repair','cost'),ch('pie','巡检结论分布','inspect','result','ins_no'),ch('bar','报修按紧急程度','repair','urgency','rp_no'),ch('pie','设备状态分布','device','dev_status','dev_no'),ch('bar','报修次数按设备','repair','dev_name','rp_no'),tb('报修明细','repair','rp_no/dev_name/location/urgency/reporter/cost')))

sysm('contract','合同管理',[('legal','法务'),('finance','财务')],
 form('party','相对方',no('party_no','编号'),T('party_name','相对方名称',1),S('party_type','类型','客户/供应商/其他',1),T('contact','联系人'),T('contact_way','联系方式'),A('remark','备注')),
 flow('contract','合同审批',no('ct_no','合同编号'),T('title','合同名称',1),R('direction','收付方向','收款/付款',1),L('party','相对方','party','party_no/party_name/party_type',1,party_name='party_name'),T('party_name','相对方名称'),M('amount','合同金额',1),D('sign_date','拟签订日期',1),D('end_date','到期日期',1),P('owner','经办人',1,default='@me'),A('summary','主要条款',1),FILE('files','合同文本'),
  approval=[lead(),role('法务审核','legal'),role('财务审核','finance')],print=pr('合同审批单','ct_no/title/party_name/direction/amount/owner/sign_date/end_date/summary','经办人/法务/财务')),
 form('receipt','收付款记录',no('rc_no','记录编号'),L('contract','合同','contract','ct_no/title/party_name',1,title='contract_title',direction='direction'),T('contract_title','合同名称'),R('direction','收付方向','收款/付款',1),M('amount','金额',1),D('pay_date','日期',1,default='@now'),S('way','方式','银行转账/承兑/现金/其他',1),A('remark','备注'),**only('finance')),
 board('合同看板',cnt('合同数量','contract','ct_no'),tot('合同总金额','contract','amount'),tot('已收付金额','receipt','amount'),ch('bar','合同金额按收付方向','contract','direction','amount','sum'),ch('bar','已收付金额按方向','receipt','direction','amount','sum'),ch('bar','合同金额按相对方','contract','party_name','amount','sum'),tb('合同到期清单','contract','ct_no/title/party_name/amount/sign_date/end_date'),**only('legal','finance')))

sysm('project','项目管理',[('pm','项目经理')],
 flow('project','立项申请',no('proj_no','项目编号'),T('proj_name','项目名称',1),S('proj_type','项目类型','客户项目/内部项目/研发项目',1),P('manager','项目经理',1),M('budget','项目预算',1),D('start','开始日期',1),D('end','计划完成日期',1),A('goal','项目目标',1),FILE(),
  approval=[lead()],print=pr('立项审批单','proj_no/proj_name/proj_type/manager/budget/start/end/goal','申请人/部门负责人')),
 form('task','任务',no('task_no','任务编号'),L('project','所属项目','project','proj_no/proj_name/manager',1,proj_name='proj_name'),T('proj_name','项目名称'),T('task_name','任务名称',1),P('owner','负责人',1),S('priority','优先级','高/中/低',1,default='中'),S('task_status','状态','未开始/进行中/已完成/已暂停',1,default='未开始'),D('due','截止日期',1),N('hours','工时（小时）',precision=1),A('remark','任务说明'),**only('pm')),
 form('weekly','项目周报',L('project','项目','project','proj_no/proj_name/manager',1,proj_name='proj_name'),T('proj_name','项目名称'),D('report_date','汇报日期',1,default='@now'),N('progress','完成进度（%）',1,description='填 0 到 100'),A('done','本周完成',1),A('plan','下周计划',1),S('risk_level','风险程度','无风险/一般/较高',1,default='无风险'),A('risk','风险与需要的支持')),
 board('项目看板',cnt('项目数量','project','proj_no'),tot('预算合计','project','budget'),cnt('任务数量','task','task_no'),tot('投入工时','task','hours'),ch('pie','任务状态分布','task','task_status','task_no'),ch('bar','各项目工时','task','proj_name','hours','sum'),ch('bar','各项目任务数','task','proj_name','task_no'),ch('pie','周报风险程度','weekly','risk_level','progress'),tb('任务清单','task','task_no/proj_name/task_name/owner/task_status/due')))

sysm('workorder','售后工单',[('dispatcher','派单员'),('engineer','服务工程师')],
 form('client','客户档案',no('client_no','客户编号'),T('client_name','客户名称',1),T('contact','联系人',1),T('phone_hint','联系方式'),T('address','服务地址'),A('remark','备注')),
 flow('ticket','服务工单',no('tk_no','工单编号'),L('client','客户','client','client_no/client_name/contact',1,client_name='client_name',address='address'),T('client_name','客户名称'),T('address','服务地址'),T('title','问题概述',1),A('detail','问题描述',1),S('kind','服务类型','安装/维修/保养/咨询/投诉',1),S('priority','优先级','低/中/高',1,default='中'),D('expect','期望上门时间',format='YYYY-MM-DD HH:mm'),M('fee','服务费'),IMG('photo','现场照片'),
  **only('dispatcher','engineer'),
  approval=[role('派单','dispatcher'),role('工程师处理','engineer')],print=pr('服务确认单','tk_no/client_name/address/kind/priority/fee/title/detail','工程师/客户签字')),
 form('visit','回访记录',L('ticket','工单','ticket','tk_no/title/client_name',1,title='ticket_title',client_name='client_name'),T('ticket_title','问题概述'),T('client_name','客户名称'),D('visit_date','回访日期',1,default='@now'),R('solved','问题是否解决','已解决/未解决',1),R('score','满意度','满意/一般/不满意',1),A('advice','客户意见'),**only('dispatcher','engineer')),
 board('工单看板',cnt('工单总数','ticket','tk_no'),tot('服务费合计','ticket','fee'),cnt('回访次数','visit','score'),ch('bar','工单按服务类型','ticket','kind','tk_no'),ch('pie','工单按优先级','ticket','priority','tk_no'),ch('pie','满意度分布','visit','score','score'),ch('bar','工单按客户','ticket','client_name','tk_no'),tb('工单明细','ticket','tk_no/client_name/title/kind/priority/fee')))

sysm('visitor','访客登记',[('reception','前台')],
 flow('visit','访客预约',no('vs_no','预约编号'),T('visitor','访客姓名',1),T('org','来访单位',1),N('people','来访人数',1,default='1'),P('host','被访人',1,default='@me'),D('visit_date','来访时间',1,format='YYYY-MM-DD HH:mm'),S('purpose','来访事由','商务洽谈/面试/送货/施工维修/其他',1),T('car_no','车牌号'),A('remark','备注'),
  approval=[lead('被访部门确认')],print=pr('访客单','vs_no/visitor/org/people/host/visit_date/purpose/car_no','被访人/前台')),
 form('signin','到访签到',no('si_no','签到编号'),L('visit','预约','visit','vs_no/visitor/org',0,visitor='visitor',org='org',purpose='purpose'),T('visitor','访客姓名',1),T('org','来访单位'),S('purpose','来访事由','商务洽谈/面试/送货/施工维修/其他',1),D('in_time','到访时间',1,default='@now',format='YYYY-MM-DD HH:mm'),D('out_time','离开时间',format='YYYY-MM-DD HH:mm'),T('badge','访客牌号'),A('remark','备注'),**only('reception')),
 board('访客统计',cnt('预约次数','visit','vs_no'),tot('预约人数','visit','people'),cnt('到访次数','signin','si_no'),ch('pie','到访按事由','signin','purpose','si_no'),ch('bar','预约按事由','visit','purpose','vs_no'),tb('到访明细','signin','si_no/visitor/org/purpose/in_time/out_time')))

sysm('asset','固定资产',[('asset_admin','资产管理员')],
 form('asset','资产台账',no('asset_no','资产编号'),T('asset_name','资产名称',1),S('category','类别','电子设备/办公家具/机器设备/车辆/其他',1),T('model','规格型号'),M('value','原值',1),D('buy_date','购入日期',1),T('location','存放地点',1),P('keeper','保管人'),S('asset_status','状态','在用/闲置/维修中/已报废',1,default='闲置'),IMG('photo','资产照片'),A('remark','备注'),**only('asset_admin')),
 flow('borrow','领用申请',no('bo_no','申请编号'),P('applicant','领用人',1,default='@me'),T('asset_name','资产名称',1),T('asset_no','资产编号',description='由资产管理员发放时核对'),D('use_date','领用日期',1,default='@now'),D('return_date','预计归还日期'),A('reason','用途',1),
  approval=[lead(),role('资产管理员发放','asset_admin')],print=pr('资产领用单','bo_no/applicant/asset_name/asset_no/use_date/return_date/reason','领用人/部门负责人/资产管理员')),
 flow('scrap','报废申请',no('sc_no','申请编号'),T('asset_name','资产名称',1),T('asset_no','资产编号',1),S('kind','报废原因','损坏无法修复/超过使用年限/技术淘汰/丢失/其他',1),A('reason','情况说明',1),M('residual','预计残值'),IMG('photo','资产照片'),
  approval=[lead(),role('资产管理员确认','asset_admin')],print=pr('资产报废单','sc_no/asset_name/asset_no/kind/residual/reason','申请人/部门负责人/资产管理员')),
 board('资产看板',cnt('资产数量','asset','asset_no'),tot('资产原值合计','asset','value'),cnt('领用申请数','borrow','bo_no'),cnt('报废申请数','scrap','sc_no'),ch('bar','原值按类别','asset','category','value','sum'),ch('pie','资产状态分布','asset','asset_status','asset_no'),ch('bar','报废原因分布','scrap','kind','sc_no'),tb('资产清单','asset','asset_no/asset_name/category/value/location/asset_status'),**only('asset_admin')))

sysm('safety-hazard','安全隐患排查',[('safety','安全员'),('director','安全总监')],
 form('area','区域档案',no('area_code','区域编号'),T('area_name','区域名称',1),P('manager','区域负责人',1),A('remark','主要风险说明')),
 flow('hazard','隐患登记',no('hz_no','隐患编号'),T('title','隐患概述',1),L('area','所在区域','area','area_code/area_name',1,area_name='area_name'),T('area_name','区域名称'),S('category','隐患类别','设备设施/用电/消防/作业行为/环境/管理/其他',1),S('level','隐患等级','一般/较大/重大',1,default='一般'),D('find_date','发现日期',1,default='@now'),P('finder','发现人',1,default='@me'),A('detail','隐患描述',1),IMG('photo','隐患照片'),A('measure','整改措施',1),P('fixer','整改责任人',1),D('deadline','整改期限',1),M('cost','预计整改费用'),
  **only('safety','director'),
  approval=[role('安全员复核','safety'),role('安全总监审批','director')],print=pr('隐患整改通知书','hz_no/area_name/category/level/find_date/finder/fixer/deadline/cost/title/detail/measure','安全员/安全总监/整改责任人')),
 form('accept','整改验收',no('ac_no','验收编号'),L('hazard','隐患','hazard','hz_no/title/area_name',1,title='hazard_title',area_name='area_name'),T('hazard_title','隐患概述'),T('area_name','区域名称'),D('accept_date','验收日期',1,default='@now'),P('checker','验收人',1,default='@me'),R('result','验收结论','通过/不通过',1),A('opinion','验收意见',1),IMG('photo','整改后照片'),**only('safety')),
 board('安全看板',cnt('隐患总数','hazard','hz_no'),cnt('验收次数','accept','ac_no'),tot('预计整改费用','hazard','cost'),ch('pie','隐患等级分布','hazard','level','hz_no'),ch('bar','隐患按类别','hazard','category','hz_no'),ch('bar','隐患按区域','hazard','area_name','hz_no'),ch('pie','验收结论分布','accept','result','ac_no'),tb('隐患清单','hazard','hz_no/title/area_name/level/fixer/deadline')))

sysm('purchase-request','采购申请',[('buyer','采购员'),('finance','财务')],
 flow('request','采购申请',no('req_no','申请编号'),P('applicant','申请人',1,default='@me'),T('dept_name','申请部门',1),S('category','采购类别','办公用品/生产物料/设备/服务/其他',1),D('need_date','需要日期',1),
  SUB('items','采购明细',T('item','物品名称',1),T('spec','规格型号'),S('unit','单位',UNIT,1),N('qty','数量',1,precision=2),M('price','预估单价',1),M('line_amount','小计',formula='[qty]*[price]')),
  M('budget','预算金额',formula='SUM([line_amount])'),A('reason','采购理由',1),FILE(),
  approval=[lead(),role('采购员确认','buyer'),role('财务审核','finance')],print=pr('采购申请单','req_no/applicant/dept_name/category/need_date/budget/reason','申请人/采购员/财务','items')),
 form('quote','比价记录',no('qt_no','比价编号'),L('request','采购申请','request','req_no/dept_name/budget',1,category='category'),S('category','采购类别','办公用品/生产物料/设备/服务/其他'),T('item','比价物品',1),T('vendor','供应商',1),M('price','报价',1),N('lead_days','交货天数'),D('quote_date','报价日期',1,default='@now'),R('chosen','是否选用','选用/未选用',1,default='未选用'),FILE('files','报价单'),A('remark','备注'),**only('buyer')),
 board('采购看板',cnt('申请单数','request','req_no'),tot('申请预算合计','request','budget'),cnt('报价条数','quote','qt_no'),ch('bar','预算按部门','request','dept_name','budget','sum'),ch('pie','预算按类别','request','category','budget','sum'),ch('pie','报价选用情况','quote','chosen','qt_no'),tb('采购申请明细','request','req_no/applicant/dept_name/category/budget/need_date')))
