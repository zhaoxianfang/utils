<?php

/**
 * ============================================================================
 * 框架无关的文档下载响应适配器（Word/docx）
 * ============================================================================
 *
 * 继承共享 Office\DownloadResponse，仅定义 Word 专属默认值与扩展名白名单；
 * 通用响应头、多框架适配与 CLI 安全落盘逻辑全部复用基类，不重复实现。
 *
 * @package     zxf\Utils\Office\Word
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word;

use zxf\Utils\Office\DownloadResponse;
use zxf\Utils\Office\Word\Exception\WriteException;

/**
 * 文档下载响应构建与发送器
 */
final class Response extends DownloadResponse
{
    /** @var string DOCX 默认 MIME */
    public const MIME_DOCX = \zxf\Utils\Office\DownloadResponse::MIME_DOCX;

    /** @var string DOCM MIME，本库不生成宏，仅备识别 */
    public const MIME_DOCM = \zxf\Utils\Office\DownloadResponse::MIME_DOCM;

    /**
     * @param  string  $binary      文件内容
     * @param  string  $fileName    下载文件名
     * @param  string  $contentType MIME 类型
     * @param  string  $disposition attachment / inline
     */
    public function __construct(
        string $binary,
        string $fileName = 'export.docx',
        string $contentType = self::MIME_DOCX,
        string $disposition = 'attachment'
    ) {
        parent::__construct($binary, $fileName, $contentType, $disposition);
    }

    /**
     * CLI 模式下将下载内容安全落盘（仅允许 docx/docm，其他后缀追加 .docx，0444 只读）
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
            return self::saveCliFile($binary, $fileName, $directory, 'docx', ['docx', 'docm']);
        } catch (\RuntimeException $exception) {
            throw new WriteException($exception->getMessage(), 0, $exception);
        }
    }
}
