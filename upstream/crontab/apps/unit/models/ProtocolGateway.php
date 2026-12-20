<?php
namespace app\unit\models;

use app\unit\models\protocol\ProtocolType;

/**
 * 通用协议调用网关（同步短连接；服务端常驻场景返回登记或短时监听）
 */
class ProtocolGateway
{
    /** @var array */
    protected $cfg;

    public function __construct($config = null)
    {
        $path = dirname(dirname(dirname(__DIR__))) . DIRECTORY_SEPARATOR . 'configs' . DIRECTORY_SEPARATOR . 'protocol_api.php';
        $this->cfg = $config !== null ? $config : (file_exists($path) ? include $path : array());
    }

    /**
     * @param string $protocol ProtocolType 常量值
     * @param string $operation
     * @param array $payload 对应各 Profile 的关联数组
     * @return array { ok: bool, data?: mixed, error?: string }
     */
    public function invoke($protocol, $operation, array $payload)
    {
        if (empty($this->cfg['enabled'])) {
            return array('ok' => false, 'error' => 'protocol_api_disabled');
        }
        $maxB = isset($this->cfg['max_payload_bytes']) ? (int)$this->cfg['max_payload_bytes'] : 1048576;
        $this->_checkPayloadSize($payload, $maxB);

        switch ($protocol) {
            case ProtocolType::TCP_CLIENT:
                return $this->_tcpClient($operation, $payload);
            case ProtocolType::TCP_SERVER:
                return $this->_tcpServer($operation, $payload);
            case ProtocolType::UDP:
                return $this->_udp($operation, $payload);
            case ProtocolType::MQTT_CLIENT:
                return $this->_mqttClient($operation, $payload);
            case ProtocolType::MQTT_SERVER:
                return $this->_mqttServer($operation, $payload);
            case ProtocolType::HTTP:
                return $this->_http($operation, $payload);
            case ProtocolType::WEBSOCKET:
                return $this->_websocketClient($operation, $payload);
            case ProtocolType::WEBSOCKET_SERVER:
                return $this->_websocketServer($operation, $payload);
            case ProtocolType::MODBUS_TCP:
                return $this->_modbusTcp($operation, $payload);
            case ProtocolType::MODBUS_UDP:
                return $this->_modbusUdp($operation, $payload);
            case ProtocolType::COAP:
                return $this->_coap($operation, $payload);
            default:
                return array('ok' => false, 'error' => 'unknown_protocol');
        }
    }

    protected function _checkPayloadSize(array $payload, $maxBytes)
    {
        $raw = json_encode($payload);
        if ($raw !== false && strlen($raw) > $maxBytes) {
            throw new \InvalidArgumentException('payload_too_large');
        }
    }

    protected function _tcpClient($op, array $p)
    {
        $host = isset($p['host']) ? $p['host'] : '';
        $port = isset($p['port']) ? (int)$p['port'] : 0;
        $err = $this->_validateHostPort($host, $port);
        if ($err) {
            return array('ok' => false, 'error' => $err);
        }
        $ct = isset($p['connect_timeout_sec']) ? (int)$p['connect_timeout_sec'] : (isset($this->cfg['default_timeout']) ? (int)$this->cfg['default_timeout'] : 5);
        $st = isset($p['stream_timeout_sec']) ? (int)$p['stream_timeout_sec'] : $ct;
        $remote = sprintf('tcp://%s:%d', $host, $port);
        $ctx = stream_context_create(array('socket' => array('tcp_nodelay' => true)));
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($remote, $errno, $errstr, $ct, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            return array('ok' => false, 'error' => 'connect_failed', 'detail' => $errstr, 'errno' => $errno);
        }
        stream_set_timeout($fp, $st, 0);
        if ($op === 'connect_test') {
            fclose($fp);
            return array('ok' => true, 'data' => array('connected' => true));
        }
        $send = '';
        if (!empty($p['payload_base64'])) {
            $send = base64_decode($p['payload_base64'], true);
            if ($send === false) {
                fclose($fp);
                return array('ok' => false, 'error' => 'invalid_base64');
            }
        }
        if ($send !== '') {
            fwrite($fp, $send);
        }
        $readResponse = !isset($p['read_response']) || $p['read_response'];
        $out = '';
        if ($readResponse) {
            $max = isset($p['max_read_bytes']) ? (int)$p['max_read_bytes'] : 65536;
            $out = stream_get_contents($fp, $max);
        }
        fclose($fp);
        return array('ok' => true, 'data' => array(
            'response_base64' => base64_encode($out),
            'bytes' => strlen($out),
        ));
    }

    protected function _tcpServer($op, array $p)
    {
        if ($op === 'describe') {
            return array('ok' => true, 'data' => array(
                'note' => 'listen_once 在当前 PHP 请求内阻塞监听一次连接；生产环境请使用常驻进程。',
            ));
        }
        $bindHost = isset($p['bind_host']) ? $p['bind_host'] : '0.0.0.0';
        $bindPort = isset($p['bind_port']) ? (int)$p['bind_port'] : 0;
        if ($bindPort < 1 || $bindPort > 65535) {
            return array('ok' => false, 'error' => 'invalid_bind_port');
        }
        $accSec = isset($p['accept_timeout_sec']) ? (int)$p['accept_timeout_sec'] : 5;
        $maxRead = isset($p['max_read_bytes']) ? (int)$p['max_read_bytes'] : 4096;
        $uri = sprintf('tcp://%s:%d', $bindHost, $bindPort);
        $srv = @stream_socket_server($uri, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
        if (!$srv) {
            return array('ok' => false, 'error' => 'bind_failed', 'detail' => $errstr);
        }
        stream_set_blocking($srv, true);
        $conn = @stream_socket_accept($srv, $accSec);
        fclose($srv);
        if (!$conn) {
            return array('ok' => false, 'error' => 'accept_timeout');
        }
        stream_set_timeout($conn, $accSec, 0);
        $buf = stream_get_contents($conn, $maxRead);
        $reply = null;
        if (!empty($p['reply_payload_base64'])) {
            $reply = base64_decode($p['reply_payload_base64'], true);
            if ($reply !== false && $reply !== '') {
                fwrite($conn, $reply);
            }
        }
        fclose($conn);
        return array('ok' => true, 'data' => array(
            'received_base64' => base64_encode((string)$buf),
            'reply_sent' => $reply !== null && $reply !== false && $reply !== '',
        ));
    }

    protected function _udp($op, array $p)
    {
        $host = isset($p['host']) ? $p['host'] : '';
        $port = isset($p['port']) ? (int)$p['port'] : 0;
        $err = $this->_validateHostPort($host, $port);
        if ($err) {
            return array('ok' => false, 'error' => $err);
        }
        $remote = sprintf('udp://%s:%d', $host, $port);
        $sendTo = isset($p['payload_base64']) ? base64_decode($p['payload_base64'], true) : '';
        if ($sendTo === false) {
            return array('ok' => false, 'error' => 'invalid_base64');
        }
        $ctx = stream_context_create();
        if (!empty($p['bind_local'])) {
            $lh = isset($p['local_bind_host']) ? $p['local_bind_host'] : '0.0.0.0';
            $fp = @stream_socket_server('udp://' . $lh . ':0', $errno, $errstr, STREAM_SERVER_BIND, $ctx);
        } else {
            $fp = @stream_socket_client($remote, $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx);
        }
        if (!$fp) {
            return array('ok' => false, 'error' => 'udp_open_failed', 'detail' => $errstr);
        }
        $snd = isset($p['send_timeout_sec']) ? (int)$p['send_timeout_sec'] : 5;
        $rcv = isset($p['recv_timeout_sec']) ? (int)$p['recv_timeout_sec'] : 5;
        stream_set_timeout($fp, max($snd, $rcv), 0);
        if (!empty($p['bind_local'])) {
            @stream_socket_sendto($fp, $sendTo, 0, $remote);
        } else {
            fwrite($fp, $sendTo);
        }
        $expect = !isset($p['expect_reply']) || $p['expect_reply'];
        $resp = '';
        if ($expect && ($op === 'send_receive' || $op === 'send')) {
            $max = isset($p['max_read_bytes']) ? (int)$p['max_read_bytes'] : 65536;
            $resp = stream_get_contents($fp, $max);
            if ($resp === false || $resp === '') {
                $peer = '';
                $resp = @stream_socket_recvfrom($fp, $max, 0, $peer);
            }
        }
        fclose($fp);
        return array('ok' => true, 'data' => array(
            'response_base64' => base64_encode((string)$resp),
            'bytes' => strlen((string)$resp),
        ));
    }

    protected function _mqttClient($op, array $p)
    {
        $host = isset($p['host']) ? $p['host'] : '';
        $port = isset($p['port']) ? (int)$p['port'] : 1883;
        $err = $this->_validateHostPort($host, $port);
        if ($err) {
            return array('ok' => false, 'error' => $err);
        }
        $fp = @stream_socket_client(sprintf('tcp://%s:%d', $host, $port), $errno, $errstr, 10);
        if (!$fp) {
            return array('ok' => false, 'error' => 'connect_failed', 'detail' => $errstr);
        }
        stream_set_timeout($fp, 30, 0);
        $clientId = isset($p['client_id']) ? $p['client_id'] : 'php_gw_' . substr(md5(uniqid('', true)), 0, 8);
        $user = isset($p['username']) ? $p['username'] : '';
        $pass = isset($p['password']) ? $p['password'] : '';
        $keep = isset($p['keepalive']) ? (int)$p['keepalive'] : 60;
        $packet = $this->_mqttBuildConnect($clientId, $user, $pass, $keep);
        fwrite($fp, $packet);
        $connack = fread($fp, 5);
        if (strlen($connack) < 4 || ord($connack[0]) >> 4 !== 2) {
            fclose($fp);
            return array('ok' => false, 'error' => 'mqtt_connack_failed');
        }
        if ($op === 'publish') {
            $topic = isset($p['publish_topic']) ? $p['publish_topic'] : '';
            $qos = isset($p['publish_qos']) ? (int)$p['publish_qos'] : 0;
            $pl = isset($p['publish_payload_base64']) ? base64_decode($p['publish_payload_base64'], true) : '';
            if ($topic === '') {
                fclose($fp);
                return array('ok' => false, 'error' => 'missing_publish_topic');
            }
            $pub = $this->_mqttBuildPublish($topic, $pl === false ? '' : $pl, $qos);
            fwrite($fp, $pub);
            fwrite($fp, $this->_mqttDisconnect());
            fclose($fp);
            return array('ok' => true, 'data' => array('published' => true));
        }
        if ($op === 'subscribe_once') {
            $topic = isset($p['subscribe_topic']) ? $p['subscribe_topic'] : '';
            $qos = isset($p['subscribe_qos']) ? (int)$p['subscribe_qos'] : 0;
            $wait = isset($p['subscribe_wait_sec']) ? (int)$p['subscribe_wait_sec'] : 5;
            if ($topic === '') {
                fclose($fp);
                return array('ok' => false, 'error' => 'missing_subscribe_topic');
            }
            fwrite($fp, $this->_mqttBuildSubscribe(1, $topic, $qos));
            $suback = fread($fp, 128);
            stream_set_timeout($fp, $wait, 0);
            $msg = $this->_mqttReadPublish($fp);
            fwrite($fp, $this->_mqttDisconnect());
            fclose($fp);
            return array('ok' => true, 'data' => $msg);
        }
        fclose($fp);
        return array('ok' => false, 'error' => 'unknown_mqtt_operation');
    }

    protected function _mqttServer($op, array $p)
    {
        return array('ok' => true, 'data' => array(
            'mode' => 'register',
            'listen_host' => isset($p['listen_host']) ? $p['listen_host'] : '0.0.0.0',
            'listen_port' => isset($p['listen_port']) ? (int)$p['listen_port'] : 1883,
            'tls_enabled' => !empty($p['tls_enabled']),
            'acl_topics' => isset($p['acl_topics']) ? $p['acl_topics'] : array(),
            'note' => '请在服务器上部署 Mosquitto / EMQ X 等 Broker；本 API 仅登记配置便于编排。',
        ));
    }

    protected function _http($op, array $p)
    {
        if ($op !== 'request') {
            return array('ok' => false, 'error' => 'unknown_http_operation');
        }
        $url = isset($p['url']) ? $p['url'] : '';
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return array('ok' => false, 'error' => 'invalid_url');
        }
        $method = isset($p['method']) ? strtoupper($p['method']) : 'GET';
        $body = '';
        if (!empty($p['body_base64'])) {
            $body = base64_decode($p['body_base64'], true);
            if ($body === false) {
                return array('ok' => false, 'error' => 'invalid_base64');
            }
        } elseif (isset($p['body']) && $p['body'] !== null) {
            $body = $p['body'];
        }
        $headers = isset($p['headers']) && is_array($p['headers']) ? $p['headers'] : array();
        $hdrLines = array();
        foreach ($headers as $hk => $hv) {
            if (is_int($hk)) {
                $hdrLines[] = $hv;
            } else {
                $hdrLines[] = $hk . ': ' . $hv;
            }
        }
        if (empty($hdrLines)) {
            $hdrLines[] = 'User-Agent: ProtocolGateway/1.0';
        }
        $maxResp = isset($p['max_response_bytes']) ? (int)$p['max_response_bytes'] : 2097152;
        $opts = array(
            'http' => array(
                'method' => $method,
                'header' => implode("\r\n", $hdrLines),
                'content' => $body,
                'timeout' => isset($p['timeout_sec']) ? (float)$p['timeout_sec'] : 30,
                'follow_location' => !empty($p['follow_redirect']) ? 1 : 0,
                'ignore_errors' => true,
            ),
        );
        $ctx = stream_context_create($opts);
        $data = @file_get_contents($url, false, $ctx, 0, $maxResp);
        $respHeaders = isset($http_response_header) ? $http_response_header : array();
        return array('ok' => true, 'data' => array(
            'status_line' => isset($respHeaders[0]) ? $respHeaders[0] : '',
            'headers' => $respHeaders,
            'body_base64' => base64_encode((string)$data),
            'body_length' => strlen((string)$data),
        ));
    }

    protected function _websocketClient($op, array $p)
    {
        if ($op !== 'send_text') {
            return array('ok' => false, 'error' => 'unknown_ws_operation');
        }
        $url = isset($p['url']) ? $p['url'] : '';
        if (!preg_match('#^wss?://([^/:]+)(?::(\d+))?(/.*)?$#i', $url, $m)) {
            return array('ok' => false, 'error' => 'invalid_ws_url');
        }
        $host = $m[1];
        $port = !empty($m[2]) ? (int)$m[2] : (stripos($url, 'wss://') === 0 ? 443 : 80);
        $path = isset($m[3]) && $m[3] !== '' ? $m[3] : '/';
        $tls = stripos($url, 'wss://') === 0;
        $target = ($tls ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $fp = @stream_socket_client($target, $errno, $errstr, isset($p['connect_timeout_sec']) ? (int)$p['connect_timeout_sec'] : 10);
        if (!$fp) {
            return array('ok' => false, 'error' => 'connect_failed', 'detail' => $errstr);
        }
        $key = base64_encode($this->_randBytes(16));
        $lines = array(
            'GET ' . $path . ' HTTP/1.1',
            'Host: ' . $host . ':' . $port,
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Key: ' . $key,
            'Sec-WebSocket-Version: 13',
        );
        if (!empty($p['origin'])) {
            $lines[] = 'Origin: ' . $p['origin'];
        }
        if (!empty($p['headers']) && is_array($p['headers'])) {
            foreach ($p['headers'] as $hk => $hv) {
                $lines[] = is_int($hk) ? $hv : ($hk . ': ' . $hv);
            }
        }
        $req = implode("\r\n", $lines) . "\r\n\r\n";
        fwrite($fp, $req);
        $resp = '';
        while (!feof($fp)) {
            $resp .= fread($fp, 1);
            if (substr($resp, -4) === "\r\n\r\n") {
                break;
            }
            if (strlen($resp) > 16384) {
                break;
            }
        }
        if (stripos($resp, '101') === false) {
            fclose($fp);
            return array('ok' => false, 'error' => 'ws_handshake_failed', 'detail' => substr($resp, 0, 500));
        }
        $msg = isset($p['text_message']) ? $p['text_message'] : '';
        $frame = $this->_wsEncodeFrame($msg, true);
        fwrite($fp, $frame);
        $readOne = !isset($p['read_one_frame']) || $p['read_one_frame'];
        $got = '';
        if ($readOne) {
            stream_set_timeout($fp, isset($p['io_timeout_sec']) ? (int)$p['io_timeout_sec'] : 10, 0);
            $got = $this->_wsReadFrame($fp);
        }
        fclose($fp);
        return array('ok' => true, 'data' => array(
            'response_text' => $got,
            'response_base64' => base64_encode($got),
        ));
    }

    protected function _websocketServer($op, array $p)
    {
        return array('ok' => true, 'data' => array(
            'mode' => 'register',
            'listen_host' => isset($p['listen_host']) ? $p['listen_host'] : '0.0.0.0',
            'listen_port' => isset($p['listen_port']) ? (int)$p['listen_port'] : 0,
            'path' => isset($p['path']) ? $p['path'] : '/',
            'note' => '常驻 WebSocket 服务请使用 Swoole/Ratchet/ReactPHP 等；此处仅登记。',
        ));
    }

    protected function _modbusTcp($op, array $p)
    {
        return $this->_modbusTransport('tcp', $op, $p);
    }

    protected function _modbusUdp($op, array $p)
    {
        return $this->_modbusTransport('udp', $op, $p);
    }

    protected function _modbusTransport($mode, $op, array $p)
    {
        $host = isset($p['host']) ? $p['host'] : '';
        $port = isset($p['port']) ? (int)$p['port'] : 502;
        $err = $this->_validateHostPort($host, $port);
        if ($err) {
            return array('ok' => false, 'error' => $err);
        }
        $unit = isset($p['unit_id']) ? (int)$p['unit_id'] : 1;
        $start = isset($p['start_address']) ? (int)$p['start_address'] : 0;
        $qty = isset($p['quantity']) ? (int)$p['quantity'] : 1;
        $fc = isset($p['function_code']) ? (int)$p['function_code'] : 3;
        $tid = mt_rand(1, 65534);
        $to = isset($p['timeout_sec']) ? (int)$p['timeout_sec'] : 5;

        if ($op === 'read_holding_registers' || ($fc === 3 && $op !== 'write_single_register')) {
            $pdu = pack('CCnn', $unit, 0x03, $start, $qty);
            $frame = $this->_modbusTcpFrame($tid, $pdu);
            $resp = $this->_modbusSendRecv($mode, $host, $port, $frame, $to);
            if ($resp['ok'] === false) {
                return $resp;
            }
            $bin = $resp['data'];
            if (strlen($bin) < 9) {
                return array('ok' => false, 'error' => 'modbus_short_response');
            }
            $byteCount = ord($bin[8]);
            $regs = array();
            for ($i = 0; $i < $byteCount / 2; $i++) {
                $regs[] = (ord($bin[9 + $i * 2]) << 8) | ord($bin[10 + $i * 2]);
            }
            return array('ok' => true, 'data' => array('registers' => $regs));
        }
        if ($op === 'write_single_register') {
            $val = 0;
            if (!empty($p['write_registers']) && is_array($p['write_registers'])) {
                $val = (int)$p['write_registers'][0];
            }
            $pdu = pack('CCnn', $unit, 0x06, $start, $val);
            $frame = $this->_modbusTcpFrame($tid, $pdu);
            $resp = $this->_modbusSendRecv($mode, $host, $port, $frame, $to);
            return $resp['ok'] ? array('ok' => true, 'data' => array('echo' => base64_encode($resp['data']))) : $resp;
        }
        return array('ok' => false, 'error' => 'unknown_modbus_operation');
    }

    protected function _modbusTcpFrame($tid, $pdu)
    {
        $len = strlen($pdu);
        return pack('nnn', $tid, 0, $len) . $pdu;
    }

    protected function _modbusSendRecv($mode, $host, $port, $frame, $timeout)
    {
        $uri = sprintf($mode === 'udp' ? 'udp://%s:%d' : 'tcp://%s:%d', $host, $port);
        $fp = @stream_socket_client($uri, $errno, $errstr, $timeout);
        if (!$fp) {
            return array('ok' => false, 'error' => 'connect_failed', 'detail' => $errstr);
        }
        stream_set_timeout($fp, $timeout, 0);
        fwrite($fp, $frame);
        $buf = stream_get_contents($fp, 512);
        if ($mode === 'udp' && ($buf === false || $buf === '')) {
            $buf = @fread($fp, 512);
        }
        fclose($fp);
        return array('ok' => true, 'data' => $buf);
    }

    protected function _coap($op, array $p)
    {
        if ($op !== 'request') {
            return array('ok' => false, 'error' => 'unknown_coap_operation');
        }
        $host = isset($p['host']) ? $p['host'] : '';
        $port = isset($p['port']) ? (int)$p['port'] : 5683;
        $err = $this->_validateHostPort($host, $port);
        if ($err) {
            return array('ok' => false, 'error' => $err);
        }
        $method = isset($p['method']) ? strtoupper($p['method']) : 'GET';
        $codeMap = array('GET' => 1, 'POST' => 2, 'PUT' => 3, 'DELETE' => 4);
        $code = isset($codeMap[$method]) ? $codeMap[$method] : 1;
        $path = isset($p['path']) ? trim($p['path'], '/') : '';
        $segments = $path === '' ? array() : explode('/', $path);
        $mid = mt_rand(0, 65535);
        $packet = $this->_coapBuild($code, $mid, $segments, $p);
        $fp = @stream_socket_client(sprintf('udp://%s:%d', $host, $port), $errno, $errstr, 5);
        if (!$fp) {
            return array('ok' => false, 'error' => 'udp_open_failed', 'detail' => $errstr);
        }
        stream_set_timeout($fp, isset($p['timeout_sec']) ? (int)$p['timeout_sec'] : 5, 0);
        fwrite($fp, $packet);
        $resp = fread($fp, 4096);
        fclose($fp);
        $parsed = $this->_coapParse($resp);
        return array('ok' => true, 'data' => $parsed);
    }

    /* ---------- helpers ---------- */

    protected function _validateHostPort($host, $port)
    {
        if ($host === '' || $port < 1 || $port > 65535) {
            return 'invalid_host_or_port';
        }
        if (empty($this->cfg['allow_private_range']) && $this->_isPrivateHost($host)) {
            return 'private_host_not_allowed';
        }
        return null;
    }

    protected function _isPrivateHost($host)
    {
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    protected function _randBytes($n)
    {
        $r = '';
        for ($i = 0; $i < $n; $i++) {
            $r .= chr(mt_rand(0, 255));
        }
        return $r;
    }

    protected function _mqttRemainingLengthEncode($len)
    {
        $out = '';
        do {
            $digit = $len % 128;
            $len = (int)($len / 128);
            if ($len > 0) {
                $digit |= 0x80;
            }
            $out .= chr($digit);
        } while ($len > 0);
        return $out;
    }

    protected function _mqttBuildConnect($clientId, $user, $pass, $keepalive)
    {
        $protocol = "\x00\x04MQTT\x04";
        $flags = 0x02;
        $will = '';
        $payload = '';
        $hasUser = $user !== '';
        $hasPass = $pass !== '';
        if ($hasUser) {
            $flags |= 0x80;
        }
        if ($hasPass) {
            $flags |= 0x40;
        }
        $var = $protocol . chr($flags) . pack('n', $keepalive);
        $payload .= pack('n', strlen($clientId)) . $clientId;
        if ($hasUser) {
            $payload .= pack('n', strlen($user)) . $user;
        }
        if ($hasPass) {
            $payload .= pack('n', strlen($pass)) . $pass;
        }
        $remaining = $var . $payload;
        $len = $this->_mqttRemainingLengthEncode(strlen($remaining));
        return chr(0x10) . $len . $remaining;
    }

    protected function _mqttBuildPublish($topic, $payload, $qos)
    {
        $topicPart = pack('n', strlen($topic)) . $topic;
        $pid = '';
        if ($qos > 0) {
            $pid = pack('n', 1);
        }
        $variable = $topicPart . $pid;
        $remaining = $variable . $payload;
        $b0 = 0x30 | (($qos & 3) << 1);
        return chr($b0) . $this->_mqttRemainingLengthEncode(strlen($remaining)) . $remaining;
    }

    protected function _mqttDisconnect()
    {
        return "\xe0\x00";
    }

    protected function _mqttBuildSubscribe($mid, $topic, $qos)
    {
        $payload = pack('n', $mid);
        $payload .= pack('n', strlen($topic)) . $topic . chr($qos);
        return chr(0x82) . $this->_mqttRemainingLengthEncode(strlen($payload)) . $payload;
    }

    protected function _mqttReadPublish($fp)
    {
        $b0 = fread($fp, 1);
        if ($b0 === false || $b0 === '') {
            return array('message_base64' => '', 'topic' => '');
        }
        $type = (ord($b0) >> 4) & 0x0f;
        $len = 0;
        $mult = 1;
        do {
            $c = fread($fp, 1);
            if ($c === false || $c === '') {
                break;
            }
            $digit = ord($c);
            $len += ($digit & 127) * $mult;
            $mult *= 128;
        } while (($digit & 128) && $mult < 128 * 128 * 128);
        $rest = $len > 0 ? fread($fp, $len) : '';
        if ($type !== 3 || strlen($rest) < 2) {
            return array('message_base64' => base64_encode($rest), 'topic' => '', 'raw_type' => $type);
        }
        $tlen = (ord($rest[0]) << 8) | ord($rest[1]);
        $topic = substr($rest, 2, $tlen);
        $msg = substr($rest, 2 + $tlen);
        return array('topic' => $topic, 'message_base64' => base64_encode($msg));
    }

    protected function _wsEncodeFrame($payload, $text)
    {
        $opcode = $text ? 0x1 : 0x2;
        $len = strlen($payload);
        $header = chr(0x80 | $opcode);
        $maskFlag = 0x80;
        if ($len < 126) {
            $header .= chr($maskFlag | $len);
        } elseif ($len < 65536) {
            $header .= chr($maskFlag | 126) . pack('n', $len);
        } else {
            $payload = substr($payload, 0, 65535);
            $len = 65535;
            $header .= chr($maskFlag | 126) . pack('n', $len);
        }
        $mask = $this->_randBytes(4);
        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= chr(ord($payload[$i]) ^ ord($mask[$i % 4]));
        }
        return $header . $mask . $masked;
    }

    protected function _wsReadFrame($fp)
    {
        $h = fread($fp, 2);
        if (strlen($h) < 2) {
            return '';
        }
        $opcode = ord($h[0]) & 0x0f;
        $masked = (ord($h[1]) >> 7) & 1;
        $len = ord($h[1]) & 127;
        if ($len === 126) {
            $e = fread($fp, 2);
            $ua = unpack('nlen', $e);
            $len = isset($ua['len']) ? (int)$ua['len'] : 0;
        } elseif ($len === 127) {
            fread($fp, 8);
            $len = 0;
        }
        $mask = '';
        if ($masked) {
            $mask = fread($fp, 4);
        }
        $data = '';
        $left = $len;
        while ($left > 0) {
            $chunk = fread($fp, $left);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
            $left -= strlen($chunk);
        }
        if ($masked && strlen($mask) === 4) {
            $out = '';
            for ($i = 0; $i < strlen($data); $i++) {
                $out .= chr(ord($data[$i]) ^ ord($mask[$i % 4]));
            }
            $data = $out;
        }
        if ($opcode === 0x1 || $opcode === 0x2) {
            return $data;
        }
        return '';
    }

    protected function _coapBuild($code, $mid, array $segments, array $p)
    {
        $buf = chr(0x40);
        $buf .= chr($code & 0xff);
        $buf .= pack('n', $mid);
        $lastOptNum = 0;
        foreach ($segments as $seg) {
            $delta = 11 - $lastOptNum;
            $lastOptNum = 11;
            $slen = strlen($seg);
            if ($delta < 13 && $slen < 13) {
                $buf .= chr(($delta << 4) | $slen);
            } else {
                continue;
            }
            $buf .= $seg;
        }
        $payload = '';
        if (!empty($p['payload_base64'])) {
            $payload = base64_decode($p['payload_base64'], true);
            if ($payload === false) {
                $payload = '';
            }
        }
        if ($payload !== '') {
            $buf .= chr(0xff);
            $buf .= $payload;
        }
        return $buf;
    }

    protected function _coapParse($bin)
    {
        if ($bin === false || $bin === '') {
            return array('error' => 'empty_response');
        }
        $code = ord($bin[1]) >> 5;
        $payloadMarker = strpos($bin, chr(0xff));
        $payload = '';
        if ($payloadMarker !== false) {
            $payload = substr($bin, $payloadMarker + 1);
        }
        return array(
            'code_class' => ord($bin[1]) >> 5,
            'code_detail' => ord($bin[1]) & 0x1f,
            'payload_base64' => base64_encode($payload),
        );
    }
}
