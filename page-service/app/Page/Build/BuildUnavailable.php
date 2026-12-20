<?php

namespace App\Page\Build;

use RuntimeException;

/** 编译程序没起来、超时、回的不是结果。和「源码有问题」不是一回事：源码有问题是正常结果里的 errors。 */
class BuildUnavailable extends RuntimeException {}
