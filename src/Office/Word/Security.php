<?php

/**
 * ============================================================================
 * Word 文档安全校验器
 * ============================================================================
 *
 * 继承 Office\ZipSecurity 共享 ZIP 炸弹 / XXE / 图片 magic / 路径穿越防护，
 * 仅追加 Word 专属的 .docx/.docm 主部件校验与 DDE 危险域指令扫描。
 *
 * @package     zxf\Utils\Office\Word
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word;

use zxf\Utils\Office\Word\Exception\InvalidFormatException;
use zxf\Utils\Office\Word\Exception\LimitExceededException;
use zxf\Utils\Office\Word\Exception\SecurityViolationException;
use zxf\Utils\Office\Word\Exception\WriteException;
use zxf\Utils\Office\ZipSecurity;

/**
 * Word 文档安全校验器
 *
 * 典型用法：
 * ```php
 * $security = new Security(['max_source_size' => 20 * 1024 * 1024]);
 * $zip = $security->open('/path/upload.docx');
 * $xml = $security->read($zip, 'word/document.xml');
 * $dom = $security->parseXml($xml);
 * ```
 */
final class Security extends ZipSecurity
{
    /** @var bool 是否拒绝危险域指令 */
    private bool $rejectDdeFields;

    /** @var array<string,int> 本次读取命中的危险域指令计数（键为域名） */
    private array $dangerousFields = [];

    /**
     * 构造函数
     *
     * 通用选项见 ZipSecurity::__construct；Word 专属选项：
     * - reject_dde_fields：bool 是否拒绝 DDE/DDEAUTO/INCLUDETEXT/IMPORT/FILTERXML 域，默认 true
     *
     * @param  array<string,mixed>  $options  安全限制配置
     */
    /**
     * 构造函数
     *
     * 通用选项见 ZipSecurity::__construct；Word 专属选项：
     * - reject_dde_fields：bool 是否拒绝 DDE/DDEAUTO/INCLUDETEXT/IMPORT/FILTERXML 域，默认 true
     *
     * @param  array<string,mixed>  $options  安全限制配置
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `max_source_size`（int，默认 104857600 (100MB)）：源文件最大字节数，超限抛 LimitExceededException
     *   - `max_uncompressed_size`（int，默认 524288000 (500MB)）：压缩包解压后总字节上限，防 ZIP 炸弹
     *   - `max_compression_ratio`（int，默认 200）：单条目压缩比上限（解压体积≥1MB 时才检查）
     *   - `max_entries`（int，默认 10000）：压缩包最大条目数
     *   - `max_xml_size`（int，默认 52428800 (50MB)）：单个 XML 部件最大字节数
     *   - `max_image_size`（int，默认 20971520 (20MB)）：单张图片最大字节数
     *   - `max_images`（int，默认 500）：最多读取图片数量（按包内路径去重）
     *   - `reject_macros`（bool，默认 true）：是否拒绝含 vbaProject.bin 的宏文档
     *   - `reject_embedded`（bool，默认 true）：是否拒绝嵌入对象（word/embeddings 或 xl/embeddings）
     *   - `reject_dde_fields`（bool，默认 true）：是否拒绝 DDE/DDEAUTO/INCLUDETEXT/IMPORT/FILTERXML 危险域指令
     *
     */
    public function __construct(array $options = [])
    {
        parent::__construct($options);
        $this->rejectDdeFields = (bool) ($options['reject_dde_fields'] ?? true);
        $this->dangerousFields = [];
    }

    /**
     * 安全解析 XML：在基类 XXE/DTD 校验前追加危险域指令扫描
     *
     * @param  string  $xml  XML 原文
     * @return \DOMDocument|null 解析成功返回 DOM，失败返回 null
     */
    public function parseXml(string $xml): ?\DOMDocument
    {
        $this->scanFieldDirectives($xml);

        return parent::parseXml($xml);
    }

    /**
     * 本次读取命中的危险域指令计数（reject_dde_fields=false 时供上层安全报告）
     *
     * @return array<string,int> 域名 => 命中次数
     */
    public function dangerousFields(): array
    {
        return $this->dangerousFields;
    }

    /**
     * 重置本次读取的图片计数与危险域命中记录
     */
    public function reset(): void
    {
        parent::reset();
        $this->dangerousFields = [];
    }

    /**
     * Word 专属条目校验：拒绝 word/embeddings 嵌入对象
     *
     * @param  string  $name  包内条目名
     */
    protected function validateEntryName(string $name): void
    {
        parent::validateEntryName($name);
        if ($this->rejectEmbedded && preg_match('#(^|/)word/embeddings/#i', $name) === 1) {
            throw new SecurityViolationException("文档包含嵌入对象（{$name}），出于安全考虑已拒绝");
        }
    }

    /** @return array<int,string> Word 允许的扩展名 */
    protected function allowedExtensions(): array
    {
        return ['docx', 'docm'];
    }

    /** @return string Word 主部件路径 */
    protected function mainPart(): string
    {
        return 'word/document.xml';
    }

    /** @return string 异常消息中的类别名 */
    protected function label(): string
    {
        return '文档';
    }

    /**
     * 按异常语义返回 Word 专属异常类
     *
     * @param  string  $kind  invalid_format | limit_exceeded | security | write
     * @return class-string<\RuntimeException> 子类专属异常类
     */
    protected function exceptionClass(string $kind): string
    {
        return match ($kind) {
            'invalid_format' => InvalidFormatException::class,
            'limit_exceeded' => LimitExceededException::class,
            'security' => SecurityViolationException::class,
            'write' => WriteException::class,
            default => \RuntimeException::class,
        };
    }

    /**
     * 扫描 instrText / fldSimple 域代码中的危险指令
     *
     * 域代码常被 rsid 拆散在多个 run（"DDE" + "AUTO" 分段），因此先把全部片段
     * 拼接再按单词边界判词，防止拆分绕过；命中时按 reject_dde_fields 决定拒绝或仅记录。
     *
     * @param  string  $xml  XML 原文
     */
    private function scanFieldDirectives(string $xml): void
    {
        $instructions = '';
        if (preg_match_all('/<w:instrText\b[^>]*>(.*?)<\/w:instrText>/s', $xml, $matches) > 0) {
            // Word 对同一域内相邻 w:instrText 直接拼接（不留空格），必须按原语义还原，
            // 否则 "DD" + "EAUTO" 这类拆分会绕过 DDEAUTO 关键字检测
            $instructions .= ' '.implode('', $matches[1]);
        }
        if (preg_match_all('/<w:fldSimple\b[^>]*\bw:instr="([^"]*)"/', $xml, $matches) > 0) {
            $instructions .= ' '.implode(' ', $matches[1]);
        }
        if ($instructions === '') {
            return;
        }
        // 先解码 XML 数字/命名实体再折叠空白与控制字符，防止 D&#x44;E AUTO、
        // DDE\tAUTO 等字符编码或空白插入绕过关键字检测
        $decoded = html_entity_decode($instructions, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $normalized = preg_replace('/[\s\x00-\x1F]+/', ' ', $decoded) ?? $decoded;
        if (preg_match_all('/\b(DDEAUTO|DDE|INCLUDETEXT|IMPORT|FILTERXML)\b/i', $normalized, $hits) > 0) {
            foreach (array_unique(array_map('strtoupper', $hits[1])) as $directive) {
                $this->dangerousFields[$directive] = ($this->dangerousFields[$directive] ?? 0) + 1;
            }
            if ($this->rejectDdeFields) {
                $names = implode(', ', array_keys($this->dangerousFields));
                throw new SecurityViolationException(
                    "文档包含危险域指令（{$names}），可无宏执行外部命令，出于安全考虑已拒绝（可信来源可传 reject_dde_fields=false 放行）"
                );
            }
        }
    }
}
