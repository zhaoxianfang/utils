<?php

/**
 * 资源上限超出异常
 *
 * 当文档体积、条目数、图片数量、段落/表格/输出字节等资源限制被突破时抛出。
 *
 * @package zxf\Utils\Office\Word\Exception
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word\Exception;

class LimitExceededException extends WordException
{
}
