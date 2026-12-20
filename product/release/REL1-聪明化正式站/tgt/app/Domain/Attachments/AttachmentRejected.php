<?php

namespace App\Domain\Attachments;

use RuntimeException;

/** 附件不收 / 识别不了，message 是给用户看的中文 */
class AttachmentRejected extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
