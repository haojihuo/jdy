<?php

namespace App\SiteDomain\Services;

use RuntimeException;

/** 做到一半状态被别人改了（用户解绑、平台停用）：放弃这一步，按新状态重来 */
class StaleState extends RuntimeException {}
