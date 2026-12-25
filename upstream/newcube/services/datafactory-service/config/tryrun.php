<?php

/* AI 换角色试用（product/88 §10.3）：拆试用间时清这一间的公共表。口令为空就整个关掉；不设开关，免得关了功能反而清不了。 */
return ['token' => trim((string) env('JDY2_TRYRUN_TOKEN', ''))];
