<?php

namespace App\Services\Mqtt;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;

class MqttPublisher
{
    public function publish(string $topic, string $payload, int $qos = 0): void
    {
        $host = config('services.mqtt.host', '127.0.0.1');
        $port = (int) config('services.mqtt.port', 1883);

        $client = new MqttClient($host, $port, config('app.name', 'laravel'));
        $settings = (new ConnectionSettings)
            ->setConnectTimeout(3)
            ->setSocketTimeout(3);

        $client->connect($settings, true);
        $client->publish($topic, $payload, $qos);
        $client->disconnect();
    }
}
