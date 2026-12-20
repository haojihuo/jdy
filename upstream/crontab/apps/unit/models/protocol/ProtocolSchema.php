<?php
namespace app\unit\models\protocol;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ProtocolStructures.php';

/**
 * 各协议字段说明（供 API 文档 / Schema 输出）
 */
class ProtocolSchema
{
    /**
     * @return array
     */
    public static function getAllSchemas()
    {
        return array(
            ProtocolType::TCP_SERVER => array(
                'description' => 'TCP 服务端：Web 请求内仅支持短时 listen+accept 一次；常驻服务请用独立守护进程。',
                'operations'  => array('listen_once', 'describe'),
                'profile'     => self::_reflect('app\unit\models\protocol\TcpServerProfile'),
            ),
            ProtocolType::TCP_CLIENT => array(
                'description' => 'TCP 客户端：连接、可选发送 base64 载荷、可选读取响应。',
                'operations'  => array('send_receive', 'connect_test'),
                'profile'     => self::_reflect('app\unit\models\protocol\TcpClientProfile'),
            ),
            ProtocolType::UDP => array(
                'description' => 'UDP：发送或收发；可选绑定本地端口。',
                'operations'  => array('send', 'send_receive'),
                'profile'     => self::_reflect('app\unit\models\protocol\UdpProfile'),
            ),
            ProtocolType::MQTT_CLIENT => array(
                'description' => 'MQTT 3.1.1 客户端：发布或单次订阅等待一条消息。',
                'operations'  => array('publish', 'subscribe_once'),
                'profile'     => self::_reflect('app\unit\models\protocol\MqttClientProfile'),
            ),
            ProtocolType::MQTT_SERVER => array(
                'description' => 'MQTT Broker：登记 listen/ACL 元数据；真实 Broker 需 Mosquitto 等独立部署。',
                'operations'  => array('register', 'describe'),
                'profile'     => self::_reflect('app\unit\models\protocol\MqttServerProfile'),
            ),
            ProtocolType::HTTP => array(
                'description' => 'HTTP 客户端：任意方法、头、body（文本或 base64）。',
                'operations'  => array('request'),
                'profile'     => self::_reflect('app\unit\models\protocol\HttpProfile'),
            ),
            ProtocolType::WEBSOCKET => array(
                'description' => 'WebSocket 客户端：HTTP Upgrade 后发送一条文本帧并可读回一帧。',
                'operations'  => array('send_text'),
                'profile'     => self::_reflect('app\unit\models\protocol\WebSocketClientProfile'),
            ),
            ProtocolType::WEBSOCKET_SERVER => array(
                'description' => 'WebSocket 服务端：登记监听元数据；常驻需 Ratchet/Swoole 等。',
                'operations'  => array('register', 'describe'),
                'profile'     => self::_reflect('app\unit\models\protocol\WebSocketServerProfile'),
            ),
            ProtocolType::MODBUS_TCP => array(
                'description' => 'Modbus TCP：读保持寄存器(FC3)/写单寄存器(FC6)。',
                'operations'  => array('read_holding_registers', 'write_single_register'),
                'profile'     => self::_reflect('app\unit\models\protocol\ModbusProfile'),
            ),
            ProtocolType::MODBUS_UDP => array(
                'description' => 'Modbus UDP：与 TCP 相同 PDU，通过 UDP 发送。',
                'operations'  => array('read_holding_registers', 'write_single_register'),
                'profile'     => self::_reflect('app\unit\models\protocol\ModbusProfile'),
            ),
            ProtocolType::COAP => array(
                'description' => 'CoAP over UDP：简化实现 GET/POST（Uri-Path 多段）。',
                'operations'  => array('request'),
                'profile'     => self::_reflect('app\unit\models\protocol\CoapProfile'),
            ),
        );
    }

    /**
     * @param string $class
     * @return array
     */
    private static function _reflect($class)
    {
        $out = array();
        $r = new \ReflectionClass($class);
        foreach ($r->getProperties() as $p) {
            $doc = $p->getDocComment();
            $type = 'mixed';
            if (preg_match('/@var\s+(\S+)/', $doc, $m)) {
                $type = $m[1];
            }
            $out[$p->getName()] = array('type' => $type);
        }
        return $out;
    }
}
