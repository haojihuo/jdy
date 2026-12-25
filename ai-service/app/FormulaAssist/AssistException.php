<?php

namespace App\FormulaAssist;

use RuntimeException;

/** 公式不能用的原因，直接给用户看，所以都写成人话 */
class AssistException extends RuntimeException {}
