<?php
namespace app\unit\controllers;

use H2O\web\Controller;
use app\unit\models\ProtocolGateway;
use app\unit\models\protocol\ProtocolSchema;
use app\unit\models\protocol\ProtocolType;

/**
 * 通用协议 HTTP API（JSON）
 * 路由示例： /Protocolapi.schemas 、 /Protocolapi.invoke （相对站点入口 script 的路径段）
 */
class Protocolapi extends Controller
{
    public function __construct()
    {
        require_once dirname(__DIR__, 3) . '/configs/jdy2_guard.php'; // jdy2-audit: R2-01 protocol api closed
        jdy2_protocol_gate();
        parent::__construct();
        $this->clearLayout();
        header('Access-Control-Allow-Origin:*');
        header('Access-Control-Allow-Methods:GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers:DNT, X-Mx-ReqToken, Keep-Alive, User-Agent, X-Requested-With, If-Modified-Since, Cache-Control, Content-Type, Accept-Language, Origin, Accept-Encoding, Authorization, X-Protocol-Api-Token');
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }

    /**
     * GET：返回全部协议类型、操作列表与各 Profile 字段说明
     */
    public function actSchemas()
    {
        if (!$this->_apiEnabled()) {
            $this->_jsonOut(array('ok' => false, 'error' => 'protocol_api_disabled'), 503);
            return;
        }
        if (!$this->_checkToken()) {
            $this->_jsonOut(array('ok' => false, 'error' => 'unauthorized'), 401);
            return;
        }
        $this->_jsonOut(array(
            'ok' => true,
            'protocols' => ProtocolType::all(),
            'schemas' => ProtocolSchema::getAllSchemas(),
        ));
    }

    /**
     * POST JSON：{ "protocol": "tcp_client", "operation": "send_receive", "payload": { ... } }
     */
    public function actInvoke()
    {
        if (!$this->_apiEnabled()) {
            $this->_jsonOut(array('ok' => false, 'error' => 'protocol_api_disabled'), 503);
            return;
        }
        if (!$this->_checkToken()) {
            $this->_jsonOut(array('ok' => false, 'error' => 'unauthorized'), 401);
            return;
        }
        $raw = file_get_contents('php://input');
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $this->_jsonOut(array('ok' => false, 'error' => 'invalid_json'), 400);
            return;
        }
        $protocol = isset($body['protocol']) ? $body['protocol'] : '';
        $operation = isset($body['operation']) ? $body['operation'] : '';
        $payload = isset($body['payload']) && is_array($body['payload']) ? $body['payload'] : array();
        if ($protocol === '' || $operation === '') {
            $this->_jsonOut(array('ok' => false, 'error' => 'missing_protocol_or_operation'), 400);
            return;
        }
        try {
            $gw = new ProtocolGateway();
            $result = $gw->invoke($protocol, $operation, $payload);
            $code = !empty($result['ok']) ? 200 : 400;
            $this->_jsonOut($result, $code);
        } catch (\Exception $e) {
            $this->_jsonOut(array('ok' => false, 'error' => 'exception', 'message' => $e->getMessage()), 500);
        }
    }

    /**
     * GET：健康检查
     */
    public function actPing()
    {
        $this->_jsonOut(array('ok' => true, 'service' => 'protocol_gateway', 'time' => date('c')));
    }

    protected function _apiEnabled()
    {
        $root = dirname(dirname(dirname(__DIR__)));
        $path = $root . DIRECTORY_SEPARATOR . 'configs' . DIRECTORY_SEPARATOR . 'protocol_api.php';
        if (!file_exists($path)) {
            return false;
        }
        $cfg = include $path;
        return !empty($cfg['enabled']);
    }

    protected function _checkToken()
    {
        $root = dirname(dirname(dirname(__DIR__)));
        $path = $root . DIRECTORY_SEPARATOR . 'configs' . DIRECTORY_SEPARATOR . 'protocol_api.php';
        $cfg = file_exists($path) ? include $path : array();
        if (empty($cfg['require_token'])) {
            return true;
        }
        $expected = isset($cfg['token']) ? $cfg['token'] : '';
        if ($expected === '') {
            return false;
        }
        $hdr = '';
        if (function_exists('getallheaders')) {
            $h = getallheaders();
            if (isset($h['X-Protocol-Api-Token'])) {
                $hdr = $h['X-Protocol-Api-Token'];
            } elseif (isset($h['x-protocol-api-token'])) {
                $hdr = $h['x-protocol-api-token'];
            }
        }
        if ($hdr === '' && isset($_SERVER['HTTP_X_PROTOCOL_API_TOKEN'])) {
            $hdr = $_SERVER['HTTP_X_PROTOCOL_API_TOKEN'];
        }
        return $hdr !== '' && $expected === $hdr;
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
