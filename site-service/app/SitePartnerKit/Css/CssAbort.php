<?php

namespace App\SitePartnerKit\Css;

use RuntimeException;

/** 内部用：结构性错误（括号不闭合等）已记进 KitIssues，停止解析 */
final class CssAbort extends RuntimeException {}
