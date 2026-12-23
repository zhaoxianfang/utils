<?php

/**
 * ============================================================================
 * 框架无关的下载响应适配器（Excel/csv）
 * ============================================================================
 *
 * 继承共享 Office\DownloadResponse，仅定义 Excel 专属默认值与扩展名白名单；
 * 通用响应头、多框架适配与 CLI 安全落盘逻辑全部复用基类，不重复实现。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use zxf\Utils\Office\DownloadResponse;
use zxf\Utils\Office\Excel\Exception\WriteException;

/**
 * 下载响应构建与发送器
 */
final class Response extends DownloadResponse
{
    /** @var string XLSX 默认 MIME */
    public const MIME_XLSX = \zxf\Utils\Office\DownloadResponse::MIME_XLSX;

    /** @var string CSV 默认 MIME */
    public const MIME_CSV = \zxf\Utils\Office\DownloadResponse::MIME_CSV;

    /**
     * @param  string  $binary      文件内容
     * @param  string  $fileName    下载文件名
     * @param  string  $contentType MIME 类型
     * @param  string  $disposition attachment / inline
     */
    public function __construct(
        string $binary,
        string $fileName = 'export.xlsx',
        string $contentType = self::MIME_XLSX,
        string $disposition = 'attachment'
    ) {
        parent::__construct($binary, $fileName, $contentType, $disposition);
    }

    /**
     * CLI 模式下将下载内容安全落盘（仅允许 xlsx/xlsm/csv，其他后缀追加 .xlsx，0444 只读）
     *
     * @param  string       $binary    文件内容
     * @param  string       $fileName  目标文件名
     * @param  string|null  $directory 指定目录，缺省使用系统临时目录
     * @return string 实际保存路径
     * @throws WriteException 路径、磁盘或写入失败时
     */
    public static function saveCli(string $binary, string $fileName, ?string $directory = null): string
    {
        try {
            return self::saveCliFile($binary, $fileName, $directory, 'xlsx', ['xlsx', 'xlsm', 'csv']);
        } catch (\RuntimeException $exception) {
            throw new WriteException($exception->getMessage(), 0, $exception);
        }
    }
}
