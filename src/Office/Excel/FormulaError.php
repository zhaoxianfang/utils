<?php

/**
 * 公式求值期间的内部错误信号（携带 Excel 标准错误码）。
 *
 * 仅由 Formula 求值器内部抛出并在顶层捕获，不会传播到调用方。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use RuntimeException;

/**
 * @internal
 */
final class FormulaError extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
