<?php

namespace App\SiteAi\Reference;

use RuntimeException;

/** 参考网址不让抓 / 抓不到。消息是给客户看的中文，不带内部细节 */
final class ReferenceRejected extends RuntimeException {}
