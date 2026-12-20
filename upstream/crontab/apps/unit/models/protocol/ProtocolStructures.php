<?php
namespace app\unit\models\protocol;

/**
 * 各协议通用连接/会话数据结构（模型层 DTO，可与持久化或 JSON 互转）
 */

/** TCP 服务端监听配置（短时 accept 或持久 Broker 元数据） */
class TcpServerProfile
{
    /** @var string 监听地址，如 0.0.0.0 */
    public $bind_host = '0.0.0.0';
    /** @var int */
    public $bind_port = 0;
    /** @var int 秒 */
    public $accept_timeout_sec = 5;
    /** @var int 单次读最大字节 */
    public $max_read_bytes = 4096;
    /** @var string|null base64 应答载荷（accept 后写回） */
    public $reply_payload_base64 = null;
}

/** TCP 客户端 */
class TcpClientProfile
{
    /** @var string */
    public $host = '';
    /** @var int */
    public $port = 0;
    /** @var int 连接超时秒 */
    public $connect_timeout_sec = 5;
    /** @var int 读写超时秒 */
    public $stream_timeout_sec = 10;
    /** @var string|null base64 发送内容 */
    public $payload_base64 = null;
    /** @var bool 是否在发送后读取响应 */
    public $read_response = true;
    /** @var int */
    public $max_read_bytes = 65536;
}

/** UDP */
class UdpProfile
{
    public $host = '';
    public $port = 0;
    /** @var bool 若为 true 则绑定本地随机端口并收发 */
    public $bind_local = false;
    public $local_bind_host = '0.0.0.0';
    public $send_timeout_sec = 5;
    public $recv_timeout_sec = 5;
    /** @var string|null base64 */
    public $payload_base64 = null;
    /** @var bool */
    public $expect_reply = true;
    public $max_read_bytes = 65536;
}

/** MQTT 客户端 */
class MqttClientProfile
{
    public $host = '';
    public $port = 1883;
    public $client_id = 'php_protocol_gateway';
    public $username = '';
    public $password = '';
    public $keepalive = 60;
    public $clean_session = true;
    /** @var string topic */
    public $publish_topic = '';
    /** @var int 0,1,2 */
    public $publish_qos = 0;
    /** @var string|null base64 payload */
    public $publish_payload_base64 = '';
    /** subscribe_once 时使用 */
    public $subscribe_topic = '';
    public $subscribe_qos = 0;
    /** @var int 等待一条消息的秒数 */
    public $subscribe_wait_sec = 5;
}

/** MQTT 服务端（Broker）登记信息 — 实际监听由外部进程完成 */
class MqttServerProfile
{
    public $listen_host = '0.0.0.0';
    public $listen_port = 1883;
    /** @var string[] */
    public $acl_topics = array();
    public $tls_enabled = false;
    public $note = '';
}

/** HTTP 客户端请求 */
class HttpProfile
{
    /** GET POST PUT PATCH DELETE HEAD */
    public $method = 'GET';
    public $url = '';
    /** @var string[][] */
    public $headers = array();
    /** @var string|null 原始 body（文本）；与 body_base64 二选一 */
    public $body = null;
    public $body_base64 = null;
    public $connect_timeout_sec = 10;
    public $timeout_sec = 30;
    public $follow_redirect = true;
    /** @var int 最大响应体字节 */
    public $max_response_bytes = 2097152;
}

/** WebSocket 客户端 */
class WebSocketClientProfile
{
    /** ws://host:port/path 或 wss:// */
    public $url = '';
    public $origin = '';
    /** @var string[][] 额外头 */
    public $headers = array();
    public $connect_timeout_sec = 10;
    public $io_timeout_sec = 10;
    /** @var string 文本帧内容 */
    public $text_message = '';
    /** @var bool 是否读取一条服务端帧 */
    public $read_one_frame = true;
}

/** WebSocket 服务端（登记） */
class WebSocketServerProfile
{
    public $listen_host = '0.0.0.0';
    public $listen_port = 0;
    public $path = '/';
    public $note = '';
}

/** Modbus TCP / 通用 PDU 参数 */
class ModbusProfile
{
    /** @var string */
    public $host = '';
    public $port = 502;
    /** @var int 单元标识 */
    public $unit_id = 1;
    /** @var int 起始地址（0-based 协议层由功能码决定，此处为 PDU 内偏移常用写法） */
    public $start_address = 0;
    /** @var int 寄存器数量 */
    public $quantity = 1;
    /** 03 读保持寄存器，06 写单寄存器等 */
    public $function_code = 3;
    /** @var int[] 写单个寄存器时的值（FC6）；写多个时扩展 */
    public $write_registers = array();
    public $timeout_sec = 5;
}

/** CoAP */
class CoapProfile
{
    public $host = '';
    public $port = 5683;
    /** GET POST PUT DELETE */
    public $method = 'GET';
    /** @var string 不以 / 开头也可 */
    public $path = '';
    /** @var string|null base64 */
    public $payload_base64 = null;
    public $timeout_sec = 5;
}
