/** 原型清单（程序生成，勿改）：有这个文件就是原型模式，/api/me 由 hs/proto.ts 按当前角色拼出来。 */
import type { ProtoManifest } from '@/hs/proto';

export const manifest: ProtoManifest = {
    "system": {
        "name": "安全管理系统（PM验收）",
        "slug": "safety-pm"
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
            "key": "hazard_report",
            "title": "隐患上报",
            "path": "/hazard-report",
            "icon": "Edit",
            "permission": "hazard.report"
        },
        {
            "key": "todo",
            "title": "我的待办",
            "path": "/todo",
            "icon": "Finished",
            "permission": "todo.view"
        },
        {
            "key": "hazards",
            "title": "隐患台账",
            "path": "/hazards",
            "icon": "List",
            "permission": "hazard.view"
        },
        {
            "key": "stats",
            "title": "统计看板",
            "path": "/stats",
            "icon": "DataAnalysis",
            "permission": "dashboard.view"
        },
        {
            "key": "worktickets",
            "title": "作业票管理",
            "path": "/worktickets",
            "icon": "Stamp",
            "permission": "workticket.view"
        },
        {
            "key": "settings",
            "title": "基础设置",
            "path": "/settings",
            "icon": "Setting",
            "permission": "settings.manage"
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
                "hazard.accept",
                "hazard.void",
                "hazard.rectify",
                "hazard.review",
                "hazard.delay_apply",
                "hazard.delay_approve",
                "hazard.plan_approve",
                "hazard.supervise",
                "hazard.export",
                "todo.view",
                "dashboard.view",
                "workticket.view",
                "workticket.apply",
                "workticket.approve",
                "risk.manage",
                "settings.manage"
            ],
            "user_name": "张伟",
            "dept_name": "安全环保部"
        },
        {
            "key": "leader",
            "name": "主要负责人/分管领导",
            "level": "admin",
            "data_scope": "all",
            "permissions": [
                "hazard.view",
                "hazard.plan_approve",
                "hazard.supervise",
                "hazard.delay_approve",
                "todo.view",
                "dashboard.view",
                "workticket.view"
            ],
            "user_name": "王建国",
            "dept_name": "综合管理部"
        },
        {
            "key": "rectifier",
            "name": "整改责任人",
            "level": "employee",
            "data_scope": "self",
            "permissions": [
                "hazard.view",
                "hazard.rectify",
                "hazard.delay_apply",
                "todo.view",
                "workticket.view",
                "workticket.apply"
            ],
            "user_name": "刘志强",
            "dept_name": "生产运行部"
        },
        {
            "key": "sys_admin",
            "name": "系统管理员",
            "level": "super_admin",
            "data_scope": "all",
            "permissions": [
                "hazard.view",
                "dashboard.view",
                "workticket.view",
                "settings.manage",
                "risk.manage"
            ],
            "user_name": "李静",
            "dept_name": "信息管理部"
        },
        {
            "key": "reporter",
            "name": "全员上报人",
            "level": "employee",
            "data_scope": "self",
            "permissions": [
                "hazard.report",
                "hazard.view",
                "todo.view",
                "workticket.view",
                "workticket.apply"
            ],
            "user_name": "陈晓芳",
            "dept_name": "综合管理部"
        }
    ],
    "users": [
        {
            "user_id": 1,
            "display_name": "张伟",
            "level": "admin",
            "primary_dept_id": 1,
            "dept_ids": [
                1
            ]
        },
        {
            "user_id": 2,
            "display_name": "王建国",
            "level": "admin",
            "primary_dept_id": 4,
            "dept_ids": [
                4
            ]
        },
        {
            "user_id": 3,
            "display_name": "李静",
            "level": "super_admin",
            "primary_dept_id": 5,
            "dept_ids": [
                5
            ]
        },
        {
            "user_id": 4,
            "display_name": "刘志强",
            "level": "employee",
            "primary_dept_id": 2,
            "dept_ids": [
                2
            ]
        },
        {
            "user_id": 5,
            "display_name": "陈晓芳",
            "level": "employee",
            "primary_dept_id": 4,
            "dept_ids": [
                4
            ]
        },
        {
            "user_id": 6,
            "display_name": "赵磊",
            "level": "employee",
            "primary_dept_id": 3,
            "dept_ids": [
                3
            ]
        },
        {
            "user_id": 7,
            "display_name": "孙艳",
            "level": "employee",
            "primary_dept_id": 1,
            "dept_ids": [
                1
            ]
        },
        {
            "user_id": 8,
            "display_name": "郑丽",
            "level": "employee",
            "primary_dept_id": 8,
            "dept_ids": [
                8
            ]
        },
        {
            "user_id": 9,
            "display_name": "吴海涛",
            "level": "employee",
            "primary_dept_id": 6,
            "dept_ids": [
                6
            ]
        },
        {
            "user_id": 10,
            "display_name": "周明",
            "level": "employee",
            "primary_dept_id": 7,
            "dept_ids": [
                7
            ]
        }
    ],
    "depts": [
        {
            "id": 1,
            "name": "安全环保部"
        },
        {
            "id": 2,
            "name": "生产运行部"
        },
        {
            "id": 3,
            "name": "设备工程部"
        },
        {
            "id": 4,
            "name": "综合管理部"
        },
        {
            "id": 5,
            "name": "信息管理部"
        },
        {
            "id": 6,
            "name": "动力车间"
        },
        {
            "id": 7,
            "name": "电气车间"
        },
        {
            "id": 8,
            "name": "检维修中心"
        }
    ]
};
