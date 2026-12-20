<?php

namespace App\Infrastructure\Mongo;

use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

/**
 * 将 Mongo BSON 类型递归转为可 JSON 序列化的 PHP 结构。
 */
final class MongoBsonJson
{
    /**
     * @param  mixed  $value
     * @return mixed
     */
    public static function normalize($value)
    {
        if ($value instanceof ObjectId) {
            return (string) $value;
        }

        if ($value instanceof UTCDateTime) {
            return $value->toDateTime()->format('c');
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::normalize($v);
            }

            return $out;
        }

        if (is_object($value)) {
            // BSONDocument / stdClass 等
            return self::normalize((array) $value);
        }

        return $value;
    }
}
