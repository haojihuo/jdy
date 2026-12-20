<?php
namespace app\unit\models;

use app\unit\models\protocol\ProtocolType;

/**
 * 协议配置企业库存储：按 admin_id + 协议类型分表
 * 表名：protocolcfg_{protocol}_{admin_id} 例 protocolcfg_tcp_client_15
 */
class ProtocolConfigStore extends Company
{
    public function __construct($company_id, $tagname = 'db')
    {
        parent::__construct($company_id);
    }

    /**
     * @param int $adminId
     * @param string $protocolType ProtocolType 常量
     * @return string 物理表名
     */
    public function tableName($adminId, $protocolType)
    {
        $adminId = (int)$adminId;
        if ($adminId < 1) {
            throw new \InvalidArgumentException('invalid_admin_id');
        }
        if (!in_array($protocolType, ProtocolType::all(), true)) {
            throw new \InvalidArgumentException('invalid_protocol');
        }
        return 'protocolcfg_' . $protocolType . '_' . $adminId;
    }

    /**
     * 创建分表（不存在则建）
     *
     * @param int $adminId
     * @param string $protocolType
     * @return string 表名
     */
    public function ensureTable($adminId, $protocolType)
    {
        $table = $this->tableName($adminId, $protocolType);
        $sql = "CREATE TABLE IF NOT EXISTS `" . $table . "` (
          `cfg_id` int(11) NOT NULL AUTO_INCREMENT COMMENT '主键',
          `cfg_name` varchar(100) DEFAULT NULL COMMENT '配置名称',
          `protocol` varchar(64) NOT NULL DEFAULT '' COMMENT '协议类型',
          `payload_json` longtext COMMENT '常用字段 JSON',
          `remark` varchar(255) DEFAULT NULL COMMENT '备注',
          `isdel` tinyint(1) NOT NULL DEFAULT '0',
          `created_at` datetime DEFAULT NULL,
          `updated_at` datetime DEFAULT NULL,
          PRIMARY KEY (`cfg_id`),
          KEY `idx_isdel` (`isdel`),
          KEY `idx_updated` (`updated_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='协议配置分表';";
        $this->setSql($sql)->execute();
        return $table;
    }

    /**
     * @return array
     */
    public function listProfiles($adminId, $protocolType)
    {
        $table = $this->ensureTable($adminId, $protocolType);
        return $this->gettablelist($table, array("isdel = '0'"), 'cfg_id desc');
    }

    /**
     * @param int $cfgId
     * @return array|false
     */
    public function getProfile($adminId, $protocolType, $cfgId)
    {
        $table = $this->ensureTable($adminId, $protocolType);
        return $this->gettablebywhere($table, array('cfg_id = ' . (int)$cfgId, "isdel = '0'"));
    }

    /**
     * 新增或更新
     *
     * @param array $data cfg_id 可选；payload_json 可为数组或 JSON 字符串
     * @return int 受影响行数或新 cfg_id（插入时）
     */
    public function saveProfile($adminId, $protocolType, array $data)
    {
        $table = $this->ensureTable($adminId, $protocolType);
        $now = date('Y-m-d H:i:s');
        $payload = isset($data['payload_json']) ? $data['payload_json'] : '';
        if (is_array($payload)) {
            $payload = json_encode($payload, JSON_UNESCAPED_UNICODE);
        }
        $row = array(
            'cfg_name' => isset($data['cfg_name']) ? $data['cfg_name'] : '',
            'protocol' => $protocolType,
            'payload_json' => $payload,
            'remark' => isset($data['remark']) ? $data['remark'] : '',
            'updated_at' => $now,
        );
        if (!empty($data['cfg_id'])) {
            $id = (int)$data['cfg_id'];
            return $this->edittable($table, $row, array('cfg_id = ' . $id, "isdel = '0'"));
        }
        $row['created_at'] = $now;
        $row['isdel'] = '0';
        $this->insert($table, $row)->execute();
        return (int)$this->lastInsertId();
    }

    /**
     * @return mixed
     */
    public function softDeleteProfile($adminId, $protocolType, $cfgId)
    {
        $table = $this->ensureTable($adminId, $protocolType);
        return $this->deltable($table, array('cfg_id = ' . (int)$cfgId));
    }
}
