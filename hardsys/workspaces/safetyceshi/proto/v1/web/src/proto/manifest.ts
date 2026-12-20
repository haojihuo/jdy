/** 原型清单（程序生成，勿改）：有这个文件就是原型模式，/api/me 由 hs/proto.ts 按当前角色拼出来。 */
import type { ProtoManifest } from '@/hs/proto';

export const manifest: ProtoManifest = {
    "system": {
        "name": "安全管理系统（人工测试）",
        "slug": "safetyceshi"
    },
    "menus": [
        {
            "key": "dashboard",
            "title": "安全工作台",
            "path": "/dashboard",
            "icon": "Odometer",
            "permission": "hazard.view"
        },
        {
            "key": "risks",
            "title": "风险管控",
            "path": "/risks",
            "icon": "Aim",
            "permission": "risk.edit"
        },
        {
            "key": "inspections",
            "title": "排查管理",
            "path": "/inspections",
            "icon": "Calendar",
            "permission": "task.exec"
        },
        {
            "key": "hazards",
            "title": "隐患管理",
            "path": "/hazards",
            "icon": "Warning",
            "permission": "hazard.view"
        },
        {
            "key": "permits",
            "title": "作业票",
            "path": "/permits",
            "icon": "Stamp",
            "permission": "permit.apply"
        },
        {
            "key": "equipment",
            "title": "设备管理",
            "path": "/equipment",
            "icon": "Box",
            "permission": "equip.maint"
        },
        {
            "key": "training",
            "title": "培训管理",
            "path": "/training",
            "icon": "School",
            "permission": "hazard.view"
        },
        {
            "key": "emergency",
            "title": "应急管理",
            "path": "/emergency",
            "icon": "FirstAidKit",
            "permission": "hazard.view"
        },
        {
            "key": "accidents",
            "title": "事故管理",
            "path": "/accidents",
            "icon": "Histogram",
            "permission": "hazard.view"
        },
        {
            "key": "docs",
            "title": "制度文档与法规库",
            "path": "/docs",
            "icon": "Files",
            "permission": "hazard.view"
        },
        {
            "key": "duty",
            "title": "责任制与考核",
            "path": "/duty",
            "icon": "Briefcase",
            "permission": "hazard.view"
        },
        {
            "key": "compliance",
            "title": "符合性核对",
            "path": "/compliance",
            "icon": "Checked",
            "permission": "self.eval"
        },
        {
            "key": "reports",
            "title": "统计报表",
            "path": "/reports",
            "icon": "DataAnalysis",
            "permission": "report.export"
        },
        {
            "key": "system",
            "title": "系统管理",
            "path": "/system",
            "icon": "Setting",
            "permission": "sys.config"
        }
    ],
    "roles": [
        {
            "key": "safety_admin",
            "name": "安全管理员",
            "level": "admin",
            "data_scope": "all",
            "permissions": [
                "hazard.view",
                "hazard.report",
                "hazard.level",
                "hazard.verify",
                "risk.edit",
                "task.config",
                "task.exec",
                "permit.apply",
                "permit.sign",
                "equip.maint",
                "train.mgmt",
                "emergency.mgmt",
                "accident.handle",
                "doc.mgmt",
                "duty.mgmt",
                "self.eval",
                "report.export",
                "sys.config",
                "audit.view"
            ],
            "user_name": "李海峰",
            "dept_name": "综合办公室"
        },
        {
            "key": "dept_head",
            "name": "车间/部门负责人",
            "level": "admin",
            "data_scope": "dept",
            "permissions": [
                "hazard.view",
                "hazard.verify",
                "permit.sign",
                "duty.mgmt",
                "report.export"
            ],
            "user_name": "王建国",
            "dept_name": "生产部"
        },
        {
            "key": "worker",
            "name": "岗位员工/班组长",
            "level": "employee",
            "data_scope": "self",
            "permissions": [
                "hazard.view",
                "hazard.report",
                "task.exec",
                "permit.apply"
            ],
            "user_name": "刘晓燕",
            "dept_name": "生产部"
        },
        {
            "key": "equip_admin",
            "name": "设备管理员",
            "level": "admin",
            "data_scope": "dept",
            "permissions": [
                "hazard.view",
                "hazard.report",
                "equip.maint"
            ],
            "user_name": "赵国栋",
            "dept_name": "生产部"
        },
        {
            "key": "verifier",
            "name": "验收人",
            "level": "admin",
            "data_scope": "dept",
            "permissions": [
                "hazard.view",
                "hazard.verify"
            ],
            "user_name": "吴桂英",
            "dept_name": "生产部"
        },
        {
            "key": "director",
            "name": "主要负责人（厂长）",
            "level": "super_admin",
            "data_scope": "all",
            "permissions": [],
            "user_name": "张伟",
            "dept_name": "综合办公室"
        }
    ],
    "users": [
        {
            "user_id": 1,
            "display_name": "张伟",
            "level": "super_admin",
            "primary_dept_id": 3,
            "dept_ids": [
                3
            ]
        },
        {
            "user_id": 2,
            "display_name": "李海峰",
            "level": "admin",
            "primary_dept_id": 3,
            "dept_ids": [
                3
            ]
        },
        {
            "user_id": 3,
            "display_name": "王建国",
            "level": "admin",
            "primary_dept_id": 1,
            "dept_ids": [
                1
            ]
        },
        {
            "user_id": 4,
            "display_name": "刘晓燕",
            "level": "employee",
            "primary_dept_id": 1,
            "dept_ids": [
                1
            ]
        },
        {
            "user_id": 5,
            "display_name": "陈志强",
            "level": "employee",
            "primary_dept_id": 2,
            "dept_ids": [
                2
            ]
        },
        {
            "user_id": 6,
            "display_name": "吴桂英",
            "level": "admin",
            "primary_dept_id": 1,
            "dept_ids": [
                1
            ]
        },
        {
            "user_id": 7,
            "display_name": "赵国栋",
            "level": "admin",
            "primary_dept_id": 1,
            "dept_ids": [
                1
            ]
        },
        {
            "user_id": 8,
            "display_name": "孙丽",
            "level": "employee",
            "primary_dept_id": 3,
            "dept_ids": [
                3
            ]
        }
    ],
    "depts": [
        {
            "id": 1,
            "name": "生产部"
        },
        {
            "id": 2,
            "name": "仓储部"
        },
        {
            "id": 3,
            "name": "综合办公室"
        }
    ]
};
