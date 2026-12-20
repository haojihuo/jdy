<?php

namespace App\Page\Assistant\Shot;

use RuntimeException;

/** 截图没拍成（截图程序的事，不是页面的事）。 */
final class ShotFailed extends RuntimeException {}
