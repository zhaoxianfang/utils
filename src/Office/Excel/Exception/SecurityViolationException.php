<?php

/**
 * 安全违规异常：ZIP 炸弹、路径穿越、XXE、宏/危险条目、非法图片等
 *
 * @package zxf\Utils\Office\Excel\Exception
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel\Exception;

class SecurityViolationException extends ExcelException
{
}
