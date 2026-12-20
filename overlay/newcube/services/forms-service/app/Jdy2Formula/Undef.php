<?php

namespace App\Jdy2Formula;

/** 电脑端程序里的 undefined。和 null 不是一回事：公式里有几处靠这个区别决定「没有结果」还是「按 0 算」 */
enum Undef
{
    case It;
}
