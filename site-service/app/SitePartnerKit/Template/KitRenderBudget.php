<?php

namespace App\SitePartnerKit\Template;

use RuntimeException;

/** 服务商模板渲染超预算（RENDER_BUDGET）：嵌套循环爆炸、输出过大 */
final class KitRenderBudget extends RuntimeException {}
