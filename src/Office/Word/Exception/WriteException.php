<?php

/**
 * 写入失败异常
 *
 * 当导出构建、压缩包写入、落盘保存等写操作失败时抛出。
 *
 * @package zxf\Utils\Office\Word\Exception
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word\Exception;

class WriteException extends WordException
{
}
