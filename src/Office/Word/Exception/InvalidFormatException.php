<?php

/**
 * 文档格式非法异常
 *
 * 当目标文件不是合法的 OOXML 包（zip 结构损坏、缺少 word/document.xml、
 * 非 .docx 扩展名等）时抛出。
 *
 * @package zxf\Utils\Office\Word\Exception
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word\Exception;

class InvalidFormatException extends WordException
{
}
