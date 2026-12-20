<?php

namespace App\Page\Query;

use RuntimeException;

/** 页面要的东西不在清单里（数据源没登记、参数没登记、值不合规）。接口回 422，原因是给写页面的人看的。 */
class QueryRejected extends RuntimeException {}
