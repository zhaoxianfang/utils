<?php

/**
 * Excel 类库异常基类
 *
 * 所有 Excel 读写异常均继承 RuntimeException，兼容既有
 * catch (RuntimeException) 代码，同时支持按语义精确捕获。
 *
 * @package zxf\Utils\Office\Excel\Exception
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel\Exception;

use RuntimeException;

class ExcelException extends RuntimeException
{
}
