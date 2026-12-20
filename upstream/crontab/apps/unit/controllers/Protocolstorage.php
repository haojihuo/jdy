<?php
namespace app\unit\controllers;

use H2O\web\Controller;
use app\unit\models\ProtocolConfigStore;
use app\unit\models\protocol\ProtocolType;

/**
 * 协议配置 CRUD API（供 Vue 前端调用）
 * 鉴权：请求中携带 cid + admin_id（query / JSON / form）
 * 路由示例：Protocolstorage.protocolcfglist?cid=12&admin_id=1&protocol=tcp_client
 */
class Protocolstorage extends Controller
{
    public function __construct()
    {
        require_once dirname(__DIR__, 3) . '/configs/jdy2_guard.php'; // jdy2-audit: R2-01 protocol storage closed
        jdy2_protocol_gate();
        parent::__construct();
        $this->clearLayout();
        header('Access-Control-Allow-Origin:*');
        header('Access-Control-Allow-Methods:GET, POST, OPTIONS, DELETE');
        header('Access-Control-Allow-Headers:DNT, X-Mx-ReqToken, Keep-Alive, User-Agent, X-Requested-With, If-Modified-Since, Cache-Control, Content-Type, Accept-Language, Origin, Accept-Encoding, Authorization, ATJ-Token');
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }

    /**
     * GET protocol=tcp_client 列出当前账号该协议下全部配置
     */
    public function actProtocolcfglist()
    {
        $res = $this->_guardStore();
        if (empty($res['ok'])) {
            $this->_jsonOut($res, 401);
            return;
        }
        /** @var ProtocolConfigStore $store */
        $store = $res['store'];
        $adminId = $res['admin_id'];
        $protocol = $this->_input('protocol');
        if ($protocol === '' || !in_array($protocol, ProtocolType::all(), true)) {
            $this->_jsonOut(array('ok' => false, 'error' => 'invalid_protocol'), 400);
            return;
        }
        try {
            $list = $store->listProfiles($adminId, $protocol);
            $rows = array();
            foreach ($list as $row) {
                $decoded = null;
                if (!empty($row['payload_json'])) {
                    $decoded = json_decode($row['payload_json'], true);
                }
                $rows[] = array(
                    'cfg_id' => $row['cfg_id'],
                    'cfg_name' => $row['cfg_name'],
                    'protocol' => $row['protocol'],
                    'remark' => $row['remark'],
                    'payload' => $decoded !== null ? $decoded : $row['payload_json'],
                    'created_at' => $row['created_at'],
                    'updated_at' => $row['updated_at'],
                );
            }
            $this->_jsonOut(array(
                'ok' => true,
                'protocol' => $protocol,
                'table' => $store->tableName($adminId, $protocol),
                'list' => $rows,
            ));
        } catch (\Exception $e) {
            $this->_jsonOut(array('ok' => false, 'error' => $e->getMessage()), 500);
        }
    }

    /**
     * GET protocol= cfg_id=
     */
    public function actProtocolcfgget()
    {
        $res = $this->_guardStore();
        if (empty($res['ok'])) {
            $this->_jsonOut($res, 401);
            return;
        }
        /** @var ProtocolConfigStore $store */
        $store = $res['store'];
        $adminId = $res['admin_id'];
        $protocol = $this->_input('protocol');
        $cfgId = $this->_input('cfg_id');
        if ($protocol === '' || $cfgId === '' || !in_array($protocol, ProtocolType::all(), true)) {
            $this->_jsonOut(array('ok' => false, 'error' => 'missing_protocol_or_cfg_id_or_invalid_protocol'), 400);
            return;
        }
        try {
            $row = $store->getProfile($adminId, $protocol, $cfgId);
            if (empty($row)) {
                $this->_jsonOut(array('ok' => false, 'error' => 'not_found'), 404);
                return;
            }
            $decoded = json_decode($row['payload_json'], true);
            $this->_jsonOut(array(
                'ok' => true,
                'table' => $store->tableName($adminId, $protocol),
                'data' => array(
                    'cfg_id' => $row['cfg_id'],
                    'cfg_name' => $row['cfg_name'],
                    'protocol' => $row['protocol'],
                    'remark' => $row['remark'],
                    'payload' => $decoded !== null ? $decoded : $row['payload_json'],
                    'created_at' => $row['created_at'],
                    'updated_at' => $row['updated_at'],
                ),
            ));
        } catch (\Exception $e) {
            $this->_jsonOut(array('ok' => false, 'error' => $e->getMessage()), 500);
        }
    }

    /**
     * POST：新增或更新 cfg_id、protocol、cfg_name、payload(JSON 对象)、remark
     */
    public function actProtocolcfgsave()
    {
        $res = $this->_guardStore();
        if (empty($res['ok'])) {
            $this->_jsonOut($res, 401);
            return;
        }
        /** @var ProtocolConfigStore $store */
        $store = $res['store'];
        $adminId = $res['admin_id'];
        $post = $this->_allInput();
        $protocol = isset($post['protocol']) ? $post['protocol'] : '';
        if ($protocol === '' || !in_array($protocol, ProtocolType::all(), true)) {
            $this->_jsonOut(array('ok' => false, 'error' => 'invalid_protocol'), 400);
            return;
        }
        $payload = isset($post['payload']) ? $post['payload'] : null;
        if ($payload === null && isset($post['payload_json'])) {
            $payload = $post['payload_json'];
        }
        if (is_string($payload)) {
            $tmp = json_decode($payload, true);
            $payload = ($tmp === null && $payload !== 'null') ? $payload : $tmp;
        }
        $data = array(
            'cfg_id' => isset($post['cfg_id']) ? $post['cfg_id'] : null,
            'cfg_name' => isset($post['cfg_name']) ? $post['cfg_name'] : '',
            'payload_json' => $payload !== null ? $payload : '',
            'remark' => isset($post['remark']) ? $post['remark'] : '',
        );
        try {
            $result = $store->saveProfile($adminId, $protocol, $data);
            if (isset($data['cfg_id']) && $data['cfg_id']) {
                $this->_jsonOut(array(
                    'ok' => true,
                    'table' => $store->tableName($adminId, $protocol),
                    'updated' => (bool)$result,
                ));
            } else {
                $this->_jsonOut(array(
                    'ok' => true,
                    'table' => $store->tableName($adminId, $protocol),
                    'cfg_id' => $result,
                ));
            }
        } catch (\Exception $e) {
            $this->_jsonOut(array('ok' => false, 'error' => $e->getMessage()), 500);
        }
    }

    /**
     * POST：protocol、cfg_id 软删除
     */
    public function actProtocolcfgdelete()
    {
        $res = $this->_guardStore();
        if (empty($res['ok'])) {
            $this->_jsonOut($res, 401);
            return;
        }
        /** @var ProtocolConfigStore $store */
        $store = $res['store'];
        $adminId = $res['admin_id'];
        $post = $this->_allInput();
        $protocol = isset($post['protocol']) ? $post['protocol'] : '';
        $cfgId = isset($post['cfg_id']) ? $post['cfg_id'] : '';
        if ($protocol === '' || $cfgId === '' || !in_array($protocol, ProtocolType::all(), true)) {
            $this->_jsonOut(array('ok' => false, 'error' => 'missing_protocol_or_cfg_id_or_invalid_protocol'), 400);
            return;
        }
        try {
            $result = $store->softDeleteProfile($adminId, $protocol, $cfgId);
            $this->_jsonOut(array('ok' => true, 'table' => $store->tableName($adminId, $protocol), 'deleted' => (bool)$result));
        } catch (\Exception $e) {
            $this->_jsonOut(array('ok' => false, 'error' => $e->getMessage()), 500);
        }
    }

    /**
     * GET 返回支持的协议类型列表（便于前端下拉）
     */
    public function actProtocoltypes()
    {
        $res = $this->_guardStore();
        if (empty($res['ok'])) {
            $this->_jsonOut($res, 401);
            return;
        }
        $this->_jsonOut(array('ok' => true, 'protocols' => ProtocolType::all()));
    }

    /**
     * @return array { ok: bool, store?: ProtocolConfigStore, admin_id?: int, company_id?: mixed, error?: string }
     */
    protected function _guardStore()
    {
        $input = $this->_allInput();
        $company_id = isset($input['cid']) ? $input['cid'] : (isset($input['company_id']) ? $input['company_id'] : '');
        $admin_id = isset($input['admin_id']) ? $input['admin_id'] : (isset($input['adminid']) ? $input['adminid'] : '');
        if ($company_id === '' || !is_numeric($company_id) || intval($company_id) <= 0) {
            return array('ok' => false, 'error' => 'cid_required');
        }
        if ($admin_id === '' || !is_numeric($admin_id)) {
            return array('ok' => false, 'error' => 'admin_id_required');
        }
        try {
            $store = new ProtocolConfigStore($company_id);
        } catch (\Exception $e) {
            $msg = $e->getMessage();
            if (strpos($msg, 'company_db_not_found:') === 0) {
                $dbname = substr($msg, strlen('company_db_not_found:'));
                return array(
                    'ok' => false,
                    'error' => 'company_db_not_found',
                    'detail' => '企业库 ' . $dbname . ' 不存在，不会自动创建',
                );
            }
            return array('ok' => false, 'error' => 'store_init_failed', 'detail' => $msg);
        }
        return array(
            'ok' => true,
            'store' => $store,
            'admin_id' => (int)$admin_id,
            'company_id' => intval($company_id),
        );
    }

    protected function _input($key, $default = '')
    {
        $all = $this->_allInput();
        return isset($all[$key]) ? $all[$key] : $default;
    }

    protected function _allInput()
    {
        $res = array();
        $get = $this->request()->get();
        if (is_array($get)) {
            $res = array_merge($res, $get);
        }
        $post = $this->request()->post();
        if (is_array($post)) {
            $res = array_merge($res, $post);
        }
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);
        if (is_array($json)) {
            $res = array_merge($res, $json);
        }
        return $res;
    }

    protected function _jsonOut(array $data, $status = 200)
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code($status);
        }
        echo json_encode($data);
    }
}
