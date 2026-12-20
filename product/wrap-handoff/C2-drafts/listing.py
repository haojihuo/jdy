import json,sys
D=sys.argv[1]
I=[ # 编号,slug,标题,一句话,适合谁,现价分,建议分,理由
(1,'jxc','进销存','采购、销售带明细和审批，出入库登记一笔，库存自动汇总','商品种类不多、一个仓库的贸易和零售小团队',199900,159900,'能管采购、销售和库存汇总，但没有多仓、批次、成本核算，也不会由单据自动扣库存，建议比原价低一档'),
(2,'crm','客户管理','客户、跟进、商机放在一处，销售进展一眼看清','3 到 30 人的销售团队',159900,129900,'客户、跟进、商机三张表，没有自动分配和公海，建议低于进销存'),
(3,'oa-approval','OA 审批','请假、出差、用印三张常用单子，装上就能走审批','刚开始用线上审批的企业',0,0,'用来带新客户上手，保持免费'),
(4,'hr-roster','人事花名册','员工档案、转正、离职一套管好','没有专门人事软件的中小企业',99900,69900,'一张档案加两张审批单，内容最少的付费应用之一'),
(5,'expense','报销费控','报销带费用明细自动合计，预算、借款一起看','每月报销单较多、想看清花在哪的企业',129900,129900,'报销、借款、预算齐全，保持原价；预算只对比，不会自动拦截超支'),
(6,'equipment-inspection','设备巡检','设备台账、巡检、报修连起来，异常有记录','有设备要定期检查的工厂和物业',129900,99900,'没有到期自动提醒和扫码巡检，建议先低一档'),
(7,'contract','合同管理','合同过部门、法务、财务三级审批，收付款有账','合同较多、需要法务或财务把关的企业',159900,159900,'三级审批加收付款记录，保持原价；没有到期自动提醒'),
(8,'project','项目管理','立项审批、任务、周报、工时都在一个系统','同时跟几个项目的服务和研发团队',159900,129900,'没有甘特图和任务依赖，建议低一档'),
(9,'workorder','售后工单','报修、派单、处理、回访一条线走完','有上门安装、维修服务的企业',129900,129900,'派单到回访完整，保持原价'),
(10,'visitor','访客登记','访客先预约、部门确认，前台签到留记录','有前台的办公楼、园区和工厂',0,0,'用来带新客户上手，保持免费'),
(11,'asset','固定资产','资产台账、领用、报废都有审批和单据','电脑、家具、设备较多的企业',99900,99900,'台账加两个流程，保持原价；没有折旧计算'),
(12,'safety-hazard','安全隐患排查','隐患登记、两级审批、整改通知、验收留痕','需要留存隐患整改记录的工厂和工地',129900,None,'已有免费在售的「安全隐患随手拍」，功能更全。两个同时卖会让客户困惑，建议先不上架'),
(13,'purchase-request','采购申请','采购申请带明细和预算，三级审批加比价记录','没有上进销存、只想管住采购的企业',69900,69900,'单一流程，保持最低付费价')]
CAP={'form':'打开「{0}」列表并停在一条填好的记录，说明：字段都配好了，装上就能填','flow_form':'打开「{0}」单据和右侧审批进度，说明：谁批、批到哪一步都看得到','dashboard':'打开「{0}」，先录 10 条左右示例数据，说明：数字随单据自动更新'}
NOTE={'jxc':'请注意：采购单和销售单不会自动增减库存。库存由仓管员填「出入库登记」后自动汇总到看板。适合一个仓库，没有批次和成本核算。',
 'expense':'请注意：预算只用来对比，超支不会自动拦截。','contract':'请注意：合同到期不会自动提醒，请看看板上的到期清单。',
 'equipment-inspection':'请注意：巡检到期不会自动提醒。'}
out=[];TYPE={'form':'表单','flow_form':'审批单'}
cat={p['code']:p for p in json.load(open('/Users/apple/Desktop/claude-project/low-code/market-service/app/Modules/Seed/Data/first-batch.json'))['products']}
for n,s,t,one,who,old,new,why in I:
    b=json.load(open(f'{D}/systems/{s}.json')); C=b['columns']; q=lambda k:[c['name'] for c in C if c['type']==k]
    fm,fl,bd=q('form'),q('flow_form'),q('dashboard'); pt=[c['print']['name'] for c in C if 'print' in c]
    first=next(c for c in C if c['type'] in('flow_form',))
    f2=next((c for c in C if c['type']=='form'),None) or [c for c in C if c['type']=='flow_form'][1]
    p=cat['com.platform.'+s]
    out.append(dict(id=n,code='com.platform.'+s,title=t,subtitle=one,audience=who,**({'notice':NOTE[s]} if s in NOTE else {}),
      includes=dict(forms=fm,approval_forms=fl,dashboards=bd,prints=pt,roles=[r['name'] for r in b['roles']],fields=sum(len(c.get('fields',[]))+sum(len(f.get('children',[])) for f in c.get('fields',[])) for c in C)),
      screenshots=[CAP[c['type']].format(c['name']) for c in (first,f2,[c for c in C if c['type']=='dashboard'][0])],
      front_categories=p['front_categories'],tags=p['tags'],
      required_plan='企业专业版（BASIC）或更高；占 1 个系统名额',current_price_cents=old,suggested_price_cents=new,price_reason=why))
out.append(dict(id=14,code='com.platform.bundle-jxc-crm',title='进销存 + 客户管理 组合',subtitle='客户和进销存一次装齐，比分开买便宜',audience='既要管客户又要管货的小企业',includes=dict(children=['com.platform.jxc','com.platform.crm']),screenshots=['组合包含的两个系统并排展示','进销存库存看板','客户管理销售看板'],required_plan='企业专业版（BASIC）或更高；占 2 个系统名额',current_price_cents=289900,suggested_price_cents=229900,price_reason='按建议单价合计 2898 元，组合 2299 元，约省 21%，在 40% 上限内；两个子商品先上架，组合才能上架'))
json.dump(out,open(D+'/listing.json','w'),ensure_ascii=False,indent=1)
y=lambda c:'—' if c is None else ('免费' if c==0 else f'{c//100} 元')
for o in out:
    i=o['includes']; a=f"{len(i['forms'])} / {len(i['approval_forms'])} / {len(i['dashboards'])} / {len(i['prints'])}" if 'forms' in i else '两个子商品'
    print(f"| {o['id']} {o['title']} | 不能，没有安装包 | {a} | {o['required_plan'].split('；')[1]} | {y(o['current_price_cents'])} | {'暂不上架' if o['suggested_price_cents'] is None else y(o['suggested_price_cents'])} | {o['price_reason']} |")
