<?php

/**
 * ============================================================================
 * Excel 文件安全校验器
 * ============================================================================
 *
 * 继承 Office\ZipSecurity 共享 ZIP 炸弹 / XXE / 图片 magic / 路径穿越防护，
 * 仅追加 Excel 专属的公式风险分级（DDE / XLM / 外带函数）与 embeddings 控制。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use zxf\Utils\Office\Excel\Exception\InvalidFormatException;
use zxf\Utils\Office\Excel\Exception\LimitExceededException;
use zxf\Utils\Office\Excel\Exception\SecurityViolationException;
use zxf\Utils\Office\Excel\Exception\WriteException;
use zxf\Utils\Office\ZipSecurity;

/**
 * Excel 文件安全校验器
 *
 * 典型用法：
 * ```php
 * $security = new Security(['max_source_size' => 20 * 1024 * 1024]);
 * $zip = $security->open('/path/upload.xlsx');
 * $xml = $security->read($zip, 'xl/workbook.xml');
 * $dom = $security->parseXml($xml);
 * ```
 */
final class Security extends ZipSecurity
{
    /** @var bool 是否拒绝外部链接条目 */
    private bool $rejectExternalLinks;

    /** @var bool 是否拒绝高危公式（DDE / XLM 宏函数 / 命令管道，可无宏执行代码） */
    private bool $rejectDangerousFormulas;

    /** @var bool 是否拒绝外带公式（WEBSERVICE / FILTERXML / RTD 等远程取数函数） */
    private bool $rejectExternalFormulas;

    /** @var array<string,array{level:string,reason:string,formula:string}> 命中的危险公式 */
    private array $dangerousFormulas = [];

    /**
     * 构造函数
     *
     * 通用选项见 ZipSecurity::__construct；Excel 专属选项：
     * - reject_external_links：bool 是否拒绝 externalLinks 条目，默认 false（不解析/不访问/不落盘）
     * - reject_dangerous_formulas：bool 是否拒绝高危公式，默认 true
     * - reject_external_formulas：bool 是否拒绝外带公式，默认 false（仅记录）
     *
     * @param  array<string,mixed>  $options  安全限制配置
     */
    /**
     * 构造函数
     *
     * 通用选项见 ZipSecurity::__construct；Excel 专属选项：
     * - reject_external_links：bool 是否拒绝 externalLinks 条目，默认 false（不解析/不访问/不落盘）
     * - reject_dangerous_formulas：bool 是否拒绝高危公式，默认 true
     * - reject_external_formulas：bool 是否拒绝外带公式，默认 false（仅记录）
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
     *   - `reject_external_links`（bool，默认 false）：是否拒绝 externalLinks 外部链接条目（不解析/不访问/不落盘）
     *   - `reject_dangerous_formulas`（bool，默认 true）：是否拒绝高危公式（DDE/XLM 命令执行类）
     *   - `reject_external_formulas`（bool，默认 false）：是否拒绝外带公式（WEBSERVICE/FILTERXML/RTD，默认仅记录）
     *
     */
    public function __construct(array $options = [])
    {
        parent::__construct($options);
        $this->rejectExternalLinks = (bool) ($options['reject_external_links'] ?? false);
        $this->rejectDangerousFormulas = (bool) ($options['reject_dangerous_formulas'] ?? true);
        $this->rejectExternalFormulas = (bool) ($options['reject_external_formulas'] ?? false);
        $this->dangerousFormulas = [];
    }

    /**
     * 公式风险静态分类（读侧闸与写侧消毒共用，无状态、不抛异常）
     *
     * 依据：OWASP CSV/Formula Injection、MITRE T1559.002（DDE）、
     * XLM Excel 4.0 宏函数（=EXEC/=CALL/=REGISTER/=RUN）、
     * 腾讯安全 Office 公式检测指南（WEBSERVICE/FILTERXML 外带）。
     *
     * @param  string|null  $formula  公式文本（可含前导 =）
     * @return array{level:string,reason:string}|null 命中返回详情；安全返回 null
     */
    public static function formulaRisk(?string $formula): ?array
    {
        if ($formula === null || $formula === '') {
            return null;
        }
        // 去空白规范化（Tab/换行注入绕过）；单引号伪装（'=DDE 或 'DDE）先剥离开头引号
        $normalized = strtoupper(preg_replace('/[\s\x00-\x1F]+/', ' ', ltrim(trim($formula), "'=")) ?? '');
        $normalized = trim($normalized);

        // DDE 函数只能位于公式起始（=DDE(...) / =DDE auto "..."），行首锚定避免
        // 字符串字面量 "ADDED" 等误伤；再对全去空白压缩串匹配一次防拆词绕过。
        $compressed = preg_replace('/\s+/', '', $normalized) ?? $normalized;
        if (preg_match('/^DDE\s*\(|^DDE\s+AUTO\b/', $normalized) === 1 || preg_match('/^DDE\(|^DDEAUTO\b/', $compressed) === 1) {
            return ['level' => 'high', 'reason' => 'DDE 动态数据交换公式（可无宏执行命令）'];
        }
        if (preg_match('/^DDEAUTO\b/', $normalized) === 1 || str_starts_with($compressed, 'DDEAUTO')) {
            return ['level' => 'high', 'reason' => 'DDEAUTO 域式命令执行'];
        }
        if (preg_match('/\b(EXEC|CALL|REGISTER|RUN|HALT|FOPEN|FWRITE|FCLOSE|SHELL)\s*\(/', $normalized) === 1) {
            return ['level' => 'high', 'reason' => 'XLM Excel 4.0 宏函数（可执行命令/加载 DLL）'];
        }
        if (preg_match('/CMD\s*\||POWERSHELL|CMD\.EXE|MSHTA|RUNDLL32|WSCRIPT|CERTUTIL|BITSADMIN|REGSVR32/', $normalized) === 1) {
            return ['level' => 'high', 'reason' => '公式含系统命令执行特征'];
        }
        if (preg_match('/\bWEBSERVICE\s*\(/', $normalized) === 1 && preg_match('/\bFILTERXML\s*\(/', $normalized) === 1) {
            return ['level' => 'high', 'reason' => 'WEBSERVICE+FILTERXML 组合远程取数'];
        }
        if (preg_match('/\b(WEBSERVICE|FILTERXML|RTD|MSXML|SERVERXMLHTTP|XMLHTTP|WINHTTP)\s*\(/', $normalized) === 1) {
            return ['level' => 'medium', 'reason' => '外带/远程数据函数'];
        }

        return null;
    }

    /**
     * 检查单元格公式是否危险（读侧闸：命中即记录，按策略拒绝）
     *
     * @param  string|null  $formula  公式文本（不含前导 =）
     * @param  string       $cellRef  单元格引用（用于报告）
     * @return array{level:string,reason:string}|null 命中返回详情；安全返回 null
     */
    public function checkFormula(?string $formula, string $cellRef = ''): ?array
    {
        $hit = self::formulaRisk($formula);
        if ($hit === null) {
            return null;
        }
        $this->dangerousFormulas[$cellRef !== '' ? $cellRef : ('#'.count($this->dangerousFormulas))] = $hit + ['formula' => $formula];

        if ($hit['level'] === 'high' && $this->rejectDangerousFormulas) {
            throw new SecurityViolationException("单元格 {$cellRef} 包含高危公式（{$hit['reason']}），出于安全考虑已拒绝（可信来源可传 reject_dangerous_formulas=false 放行）");
        }
        if ($hit['level'] === 'medium' && $this->rejectExternalFormulas) {
            throw new SecurityViolationException("单元格 {$cellRef} 包含外带公式（{$hit['reason']}），reject_external_formulas 已开启拒绝");
        }

        return $hit;
    }

    /**
     * 本次读取命中的危险公式清单
     *
     * @return array<string,array{level:string,reason:string,formula:string}> 单元格 => 详情
     */
    public function dangerousFormulas(): array
    {
        return $this->dangerousFormulas;
    }

    /**
     * 重置本次读取的图片计数与危险公式记录
     */
    public function reset(): void
    {
        parent::reset();
        $this->dangerousFormulas = [];
    }

    /**
     * Excel 专属条目校验：拒绝外部链接与 embeddings（opt-in 放行）
     *
     * @param  string  $name  包内条目名
     */
    protected function validateEntryName(string $name): void
    {
        parent::validateEntryName($name);
        if ($this->rejectExternalLinks && preg_match('#(^|/)externalLinks/#i', $name) === 1) {
            throw new SecurityViolationException('表格包含外部链接，出于安全考虑已拒绝');
        }
        if ($this->rejectEmbedded && preg_match('#(^|/)embeddings/#i', $name) === 1) {
            throw new SecurityViolationException("压缩包包含嵌入对象：{$name}（如需只读解析请显式传 attachments => true）");
        }
    }

    /** @return array<int,string> Excel 允许的扩展名 */
    protected function allowedExtensions(): array
    {
        return ['xlsx', 'xlsm'];
    }

    /** @return string Excel 主部件路径 */
    protected function mainPart(): string
    {
        return 'xl/workbook.xml';
    }

    /** @return string 异常消息中的类别名 */
    protected function label(): string
    {
        return '表格文件';
    }

    /**
     * 按异常语义返回 Excel 专属异常类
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
}
