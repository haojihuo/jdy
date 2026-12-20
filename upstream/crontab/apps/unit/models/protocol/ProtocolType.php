<?php
namespace app\unit\models\protocol;

/**
 * 支持的协议类型标识（与 API 中 protocol 字段对应，小写+下划线）
 */
class ProtocolType
{
    const TCP_SERVER   = 'tcp_server';
    const TCP_CLIENT   = 'tcp_client';
    const UDP          = 'udp';
    const MQTT_CLIENT  = 'mqtt_client';
    const MQTT_SERVER  = 'mqtt_server';
    const HTTP         = 'http';
    const WEBSOCKET    = 'websocket';
    const WEBSOCKET_SERVER = 'websocket_server';
    const MODBUS_TCP   = 'modbus_tcp';
    const MODBUS_UDP   = 'modbus_udp';
    const COAP         = 'coap';

    /**
     * @return string[]
     */
    public static function all()
    {
        return array(
            self::TCP_SERVER,
            self::TCP_CLIENT,
            self::UDP,
            self::MQTT_CLIENT,
            self::MQTT_SERVER,
            self::HTTP,
            self::WEBSOCKET,
            self::WEBSOCKET_SERVER,
            self::MODBUS_TCP,
            self::MODBUS_UDP,
            self::COAP,
        );
    }
}
