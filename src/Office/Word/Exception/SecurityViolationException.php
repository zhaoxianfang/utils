<?php

/**
 * 安全违规异常
 *
 * 当文档触发安全策略（ZIP 炸弹、路径穿越、XXE/DTD、宏、嵌入对象、
 * 危险扩展名、非法图片格式等）时抛出。
 *
 * @package zxf\Utils\Office\Word\Exception
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word\Exception;

class SecurityViolationException extends WordException
{
}
