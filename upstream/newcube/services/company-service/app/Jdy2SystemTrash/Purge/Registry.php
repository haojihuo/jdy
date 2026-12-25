<?php

namespace App\Jdy2SystemTrash\Purge;

/**
 * 真清之前的登记自检（契约 67 §9、60 §6）：所有存客户数据的表、集合、文件目录、oss 业务域都登记过「删单个系统时清不清」才能清。
 *
 * 共用登记文件的格式还没定，所以现在一律不通过，没有任何参数或配置能跳过。格式定了以后，在这里读登记、和库里实际的表逐个比对。
 */
final class Registry
{
    /** 能真清返回 null，否则返回原因 */
    public function reason(): ?string
    {
        return '客户数据登记文件还没有，查不了有没有漏登记的数据，所以不能真清';
    }
}
