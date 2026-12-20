<?php

namespace Jdy2\TenantKit\Tests\Support;

use Jdy2\TenantKit\Store\Db;

/** 单测用：在 SQLite 里建与线上同名同列（类型从简）的租户表 */
final class SqliteTenant
{
    public static function create(Db $db): void
    {
        $ddl = [
            'CREATE TABLE system_apps (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, icon TEXT, code TEXT, created_by_user_id INTEGER, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE system_columns (id INTEGER PRIMARY KEY AUTOINCREMENT, system_app_id INTEGER NOT NULL, parent_id INTEGER, node_type TEXT NOT NULL, name TEXT NOT NULL, sort_no REAL DEFAULT 0, code TEXT, status TEXT DEFAULT \'draft\', client_node_id TEXT, created_by_user_id INTEGER, updated_by_user_id INTEGER, version INTEGER DEFAULT 1, deleted_at TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE form_designer_definitions (id INTEGER PRIMARY KEY AUTOINCREMENT, system_id INTEGER, column_id INTEGER, mongo_object_id TEXT, form_key TEXT, title TEXT, version INTEGER DEFAULT 1, status TEXT DEFAULT \'draft\', created_by INTEGER, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE form_instances_index (id INTEGER PRIMARY KEY AUTOINCREMENT, definition_id INTEGER, mongo_instance_id TEXT, system_id INTEGER, column_id INTEGER, status TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE form_publish (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, system_app_id INTEGER, column_id INTEGER, definition_id INTEGER, form_key TEXT, status INTEGER DEFAULT 1, version INTEGER DEFAULT 1, published_by INTEGER, published_at TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE form_publish_scope (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, publish_id INTEGER, system_app_id INTEGER, column_id INTEGER, data_scope TEXT, member_scope TEXT, sort_order INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT, name TEXT)',
            'CREATE TABLE form_publish_scope_member (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, scope_id INTEGER, publish_id INTEGER, system_app_id INTEGER, iam_user_id INTEGER, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE dashboard_definitions (id INTEGER PRIMARY KEY AUTOINCREMENT, system_app_id INTEGER, column_id INTEGER, version INTEGER, schema_json TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE aggregate_definitions (id INTEGER PRIMARY KEY AUTOINCREMENT, system_app_id INTEGER, column_id INTEGER, version INTEGER, schema_json TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT)',
        ];
        foreach ($ddl as $sql) {
            $db->exec($sql);
        }
    }

    public static function createAppTables(Db $db, int $app, string $kind = 'both'): void
    {
        if (in_array($kind, ['both', 'flows'], true) && ! $db->hasTable('system_'.$app.'_approval_flows')) {
            $db->exec('CREATE TABLE system_'.$app.'_approval_flows (id INTEGER PRIMARY KEY AUTOINCREMENT, system_id INTEGER, column_id INTEGER, version INTEGER DEFAULT 1, status TEXT DEFAULT \'draft\', flow_json TEXT, node_count INTEGER DEFAULT 0, created_by INTEGER, published_by INTEGER, published_at TEXT, created_at TEXT, updated_at TEXT)');
        }
        if (in_array($kind, ['both', 'prints'], true) && ! $db->hasTable('system_'.$app.'_print_templates')) {
            $db->exec('CREATE TABLE system_'.$app.'_print_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, system_id INTEGER, column_id INTEGER, name TEXT, mongo_object_id TEXT, is_default INTEGER DEFAULT 0, created_by INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        }
    }
}
