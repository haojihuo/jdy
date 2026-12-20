<?php

namespace App\Page\Query;

/** 这个人没有看这个数据源的权限（不是参数写错了）。对外回 403，说明文字直接给看页面的人。 */
class QueryDenied extends QueryRejected {}
