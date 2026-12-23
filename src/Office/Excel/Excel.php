<?php

/**
 * ============================================================================
 * Excel / WPS / CSV 统一门面
 * ============================================================================
 *
 * 一行式入口，屏蔽 Import / Export / Csv / Response 的细节：
 * - Excel::read() / rows() / sheetNames() / iterate() / meta()：读取
 * - Excel::write() / download() / binary() / builder()：写入
 * - Excel::convert() / toCsv() / fromCsv()：格式互转
 * - Excel::response()：自动适配 Laravel / ThinkPHP / 原生 PHP 的下载响应
 *
 * 纯 PHP 实现，不依赖任何框架或第三方扩展包（仅需内置 zip / dom / xmlreader / mbstring）。
 * 兼容 PHP 8.2 ~ 8.6，可直接用于 Laravel、ThinkPHP、Symfony、Yii 或原生项目。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use Generator;
use InvalidArgumentException;
use zxf\Utils\Office\Detector;
use zxf\Utils\Office\Excel\Exception\InvalidFormatException;
use zxf\Utils\Office\Excel\Exception\WriteException;

/**
 * 表格操作统一门面
 */
final class Excel
{
    public const VERSION = '2.4.0';

    /**
     * 统一读取表格（自动识别 .xlsx / .xlsm / .csv）
     *
     * @param  string  $filePath  文件路径
     * @param  array<string,mixed>  $options  读取选项，详见 Import::read() 与 Csv::read()
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `sheets`（array|null，默认 null）：指定读取的工作表索引或名称数组，null 表示全部
     *   - `header`（bool，默认 false）：是否把首行作为表头并单独返回 header 键
     *   - `limit`（int，默认 0）：每个工作表最多读取行数，0 不限
     *   - `max_rows`（int，默认 0）：最大行数上限（同 limit 的旧别名）
     *   - `max_read_rows`（int，默认 0）：读取行数硬上限
     *   - `max_grid_cells`（int，默认 5000000）：读取网格元素总数上限
     *   - `row_range`（array|null，默认 null）：行范围 [起始行, 结束行]（1 起始）
     *   - `column_range`（array|null，默认 null）：列范围 [起始列, 结束列]（1 起始）
     *   - `formulas`（bool，默认 false）：是否返回公式原文（默认返回值）
     *   - `include_formulas`（bool，默认 false）：是否在结果中附带 formulas 映射
     *   - `with_meta`（bool，默认 false）：是否附带单元格样式、批注、超链接等元数据
     *   - `include_styles`（bool，默认 false）：是否解析样式表
     *   - `include_image_data`（bool，默认 true）：是否在图片清单中携带二进制 data
     *   - `image_path`（string|null，默认 null）：图片落盘目录（0444 只读）
     *   - `image_namer`（callable|null，默认 null）：自定义图片命名回调
     *   - `replace_image_value`（bool，默认 false）：是否用图片占位文本替换单元格值
     *   - `date_format`（string，默认 Y-m-d H:i:s）：日期序列号格式化模板
     *   - `big_number_as_string`（bool，默认 true）：超长整数与超精度数值是否保留原始精确字符串，避免科学计数法与末位丢失
     *   - `normalize_float`（bool，默认 false）：是否按 Excel 15 位有效数字消除浮点尾差（如 0.30000000000000004 → 0.3）
     *   - `csv`（array|null，默认 null）：CSV 解析选项：delimiter/encoding/bom 等
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析 xl/embeddings 附件
     *   - `attachment_binary`（bool，默认 false）：附件是否携带二进制
     *   - `attachment_path`（string|null，默认 null）：附件落盘目录（0444 只读）
     *   - `security`（Security|array|null，默认 null）：安全校验器实例或选项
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
     * @return array<string,array<string,mixed>> 以工作表名 => 工作表结构
     */
    public static function read(string $filePath, array $options = []): array
    {
        return match (self::detectFormat($filePath)) {
            'csv' => (static function () use ($filePath, $options): array {
                $sheet = Csv::read($filePath, $options);

                return [$sheet['name'] => $sheet];
            })(),
            default => Import::read($filePath, $options),
        };
    }

    /**
     * 直接把上传/导入的表格解析为 sheet_序号 / row_序号 / 单元格坐标（或自定义列名）三级结构
     *
     * 支持设置 image_path 将单元格图片落盘（0444 只读）并把图片路径回填到对应单元格，
     * 支持设置 columns 按工作表顺序配置自定义列名映射。
     *
     * @param  string  $filePath  表格文件路径（.xlsx / .xlsm / .csv）
     * @param  array<string,mixed>  $options  读取与结构化选项，详见 Structured::fromFile()
     * @return array<string,array<string,mixed>> sheet1 => ['title' => '表1', 'rows' => ['row_1' => [...]]]
     */
    public static function structured(string $filePath, array $options = []): array
    {
        return Structured::fromFile($filePath, $options);
    }

    /**
     * 复杂表格数据识别与加工入口（表头识别、类型推断、清洗、透视、关联、比对等）
     *
     * @param  string  $filePath  表格文件路径（.xlsx / .xlsm / .csv）
     * @param  array<string,mixed>  $options  识别与清洗选项，详见 DataTable::fromFile()
     * @return array<string,mixed> headers / rows / types / stats / header_row
     */
    public static function dataTable(string $filePath, array $options = []): array
    {
        return DataTable::fromFile($filePath, $options);
    }

    /**
     * 只读静态分析表格中的 VBA 宏（模块清单、源码特征与风险分级，绝不执行宏）
     *
     * @param  string  $filePath  .xlsx / .xlsm 文件路径
     * @param  array<string,mixed>  $options  可选 include_source / security
     * @return array<string,mixed> 宏分析汇报
     */
    public static function macroInfo(string $filePath, array $options = []): array
    {
        return Macro::inspect($filePath, $options);
    }

    /**
     * 将含宏 .xlsm 安全剥离为无宏 .xlsx（输出 0444 只读）
     *
     * @param  string  $source  源 .xlsm 路径
     * @param  string  $target  目标 .xlsx 路径
     * @return string 实际写入路径
     */
    public static function stripMacros(string $source, string $target): string
    {
        return Macro::strip($source, $target);
    }

    /**
     * 一行式读取指定工作表的二维数组
     *
     * @param  string  $filePath  文件路径
     * @param  int|string  $sheet  工作表序号或名称
     * @param  array<string,mixed>  $options  读取选项
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `sheets`（array|null，默认 null）：指定读取的工作表索引或名称数组，null 表示全部
     *   - `header`（bool，默认 false）：是否把首行作为表头并单独返回 header 键
     *   - `limit`（int，默认 0）：每个工作表最多读取行数，0 不限
     *   - `max_rows`（int，默认 0）：最大行数上限（同 limit 的旧别名）
     *   - `max_read_rows`（int，默认 0）：读取行数硬上限
     *   - `max_grid_cells`（int，默认 5000000）：读取网格元素总数上限
     *   - `row_range`（array|null，默认 null）：行范围 [起始行, 结束行]（1 起始）
     *   - `column_range`（array|null，默认 null）：列范围 [起始列, 结束列]（1 起始）
     *   - `formulas`（bool，默认 false）：是否返回公式原文（默认返回值）
     *   - `include_formulas`（bool，默认 false）：是否在结果中附带 formulas 映射
     *   - `with_meta`（bool，默认 false）：是否附带单元格样式、批注、超链接等元数据
     *   - `include_styles`（bool，默认 false）：是否解析样式表
     *   - `include_image_data`（bool，默认 true）：是否在图片清单中携带二进制 data
     *   - `image_path`（string|null，默认 null）：图片落盘目录（0444 只读）
     *   - `image_namer`（callable|null，默认 null）：自定义图片命名回调
     *   - `replace_image_value`（bool，默认 false）：是否用图片占位文本替换单元格值
     *   - `date_format`（string，默认 Y-m-d H:i:s）：日期序列号格式化模板
     *   - `big_number_as_string`（bool，默认 true）：超长整数与超精度数值是否保留原始精确字符串，避免科学计数法与末位丢失
     *   - `normalize_float`（bool，默认 false）：是否按 Excel 15 位有效数字消除浮点尾差（如 0.30000000000000004 → 0.3）
     *   - `csv`（array|null，默认 null）：CSV 解析选项：delimiter/encoding/bom 等
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析 xl/embeddings 附件
     *   - `attachment_binary`（bool，默认 false）：附件是否携带二进制
     *   - `attachment_path`（string|null，默认 null）：附件落盘目录（0444 只读）
     *   - `security`（Security|array|null，默认 null）：安全校验器实例或选项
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
     * @return array<int,array<int,mixed>>
     */
    public static function rows(string $filePath, int|string $sheet = 0, array $options = []): array
    {
        if (self::detectFormat($filePath) === 'csv') {
            return Csv::rows($filePath, $options);
        }

        return Import::rows($filePath, $sheet, $options);
    }

    /**
     * 读取工作表名称列表
     *
     * @param  string  $filePath  文件路径
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `sheets`（array|null，默认 null）：指定读取的工作表索引或名称数组，null 表示全部
     *   - `header`（bool，默认 false）：是否把首行作为表头并单独返回 header 键
     *   - `limit`（int，默认 0）：每个工作表最多读取行数，0 不限
     *   - `max_rows`（int，默认 0）：最大行数上限（同 limit 的旧别名）
     *   - `max_read_rows`（int，默认 0）：读取行数硬上限
     *   - `max_grid_cells`（int，默认 5000000）：读取网格元素总数上限
     *   - `row_range`（array|null，默认 null）：行范围 [起始行, 结束行]（1 起始）
     *   - `column_range`（array|null，默认 null）：列范围 [起始列, 结束列]（1 起始）
     *   - `formulas`（bool，默认 false）：是否返回公式原文（默认返回值）
     *   - `include_formulas`（bool，默认 false）：是否在结果中附带 formulas 映射
     *   - `with_meta`（bool，默认 false）：是否附带单元格样式、批注、超链接等元数据
     *   - `include_styles`（bool，默认 false）：是否解析样式表
     *   - `include_image_data`（bool，默认 true）：是否在图片清单中携带二进制 data
     *   - `image_path`（string|null，默认 null）：图片落盘目录（0444 只读）
     *   - `image_namer`（callable|null，默认 null）：自定义图片命名回调
     *   - `replace_image_value`（bool，默认 false）：是否用图片占位文本替换单元格值
     *   - `date_format`（string，默认 Y-m-d H:i:s）：日期序列号格式化模板
     *   - `big_number_as_string`（bool，默认 true）：超长整数与超精度数值是否保留原始精确字符串，避免科学计数法与末位丢失
     *   - `normalize_float`（bool，默认 false）：是否按 Excel 15 位有效数字消除浮点尾差（如 0.30000000000000004 → 0.3）
     *   - `csv`（array|null，默认 null）：CSV 解析选项：delimiter/encoding/bom 等
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析 xl/embeddings 附件
     *   - `attachment_binary`（bool，默认 false）：附件是否携带二进制
     *   - `attachment_path`（string|null，默认 null）：附件落盘目录（0444 只读）
     *   - `security`（Security|array|null，默认 null）：安全校验器实例或选项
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
     * @return array<int,string>
     */
    public static function sheetNames(string $filePath, array $options = []): array
    {
        if (self::detectFormat($filePath) === 'csv') {
            return [Csv::read($filePath, $options)['name']];
        }

        return Import::sheetNames($filePath, $options);
    }

    /**
     * 流式逐行读取（低内存，适合大文件）
     *
     * @param  string  $filePath  文件路径
     * @param  array<string,mixed>  $options  含 sheet / row_range / column_range / max_rows / formulas 等
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `sheets`（array|null，默认 null）：指定读取的工作表索引或名称数组，null 表示全部
     *   - `header`（bool，默认 false）：是否把首行作为表头并单独返回 header 键
     *   - `limit`（int，默认 0）：每个工作表最多读取行数，0 不限
     *   - `max_rows`（int，默认 0）：最大行数上限（同 limit 的旧别名）
     *   - `max_read_rows`（int，默认 0）：读取行数硬上限
     *   - `max_grid_cells`（int，默认 5000000）：读取网格元素总数上限
     *   - `row_range`（array|null，默认 null）：行范围 [起始行, 结束行]（1 起始）
     *   - `column_range`（array|null，默认 null）：列范围 [起始列, 结束列]（1 起始）
     *   - `formulas`（bool，默认 false）：是否返回公式原文（默认返回值）
     *   - `include_formulas`（bool，默认 false）：是否在结果中附带 formulas 映射
     *   - `with_meta`（bool，默认 false）：是否附带单元格样式、批注、超链接等元数据
     *   - `include_styles`（bool，默认 false）：是否解析样式表
     *   - `include_image_data`（bool，默认 true）：是否在图片清单中携带二进制 data
     *   - `image_path`（string|null，默认 null）：图片落盘目录（0444 只读）
     *   - `image_namer`（callable|null，默认 null）：自定义图片命名回调
     *   - `replace_image_value`（bool，默认 false）：是否用图片占位文本替换单元格值
     *   - `date_format`（string，默认 Y-m-d H:i:s）：日期序列号格式化模板
     *   - `big_number_as_string`（bool，默认 true）：超长整数与超精度数值是否保留原始精确字符串，避免科学计数法与末位丢失
     *   - `normalize_float`（bool，默认 false）：是否按 Excel 15 位有效数字消除浮点尾差（如 0.30000000000000004 → 0.3）
     *   - `csv`（array|null，默认 null）：CSV 解析选项：delimiter/encoding/bom 等
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析 xl/embeddings 附件
     *   - `attachment_binary`（bool，默认 false）：附件是否携带二进制
     *   - `attachment_path`（string|null，默认 null）：附件落盘目录（0444 只读）
     *   - `security`（Security|array|null，默认 null）：安全校验器实例或选项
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
     * @return Generator<int,array<int,mixed>>
     */
    public static function iterate(string $filePath, array $options = []): Generator
    {
        if (self::detectFormat($filePath) === 'csv') {
            yield from Csv::iterate($filePath, $options);

            return;
        }
        $securityOption = $options['security'] ?? null;
        $security = $securityOption instanceof Security
            ? $securityOption
: new Security(is_array($securityOption) ? $securityOption : []);
        $reader = new Import($filePath, $security);
        try {
            yield from $reader->iterate($options['sheet'] ?? 0, $options);
        } finally {
            $reader->close();
        }
    }

    /**
     * 仅读取工作簿与工作表元信息（不解析单元格正文，适合大文件预览）
     *
     * @param  string  $filePath  文件路径
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `sheets`（array|null，默认 null）：指定读取的工作表索引或名称数组，null 表示全部
     *   - `header`（bool，默认 false）：是否把首行作为表头并单独返回 header 键
     *   - `limit`（int，默认 0）：每个工作表最多读取行数，0 不限
     *   - `max_rows`（int，默认 0）：最大行数上限（同 limit 的旧别名）
     *   - `max_read_rows`（int，默认 0）：读取行数硬上限
     *   - `max_grid_cells`（int，默认 5000000）：读取网格元素总数上限
     *   - `row_range`（array|null，默认 null）：行范围 [起始行, 结束行]（1 起始）
     *   - `column_range`（array|null，默认 null）：列范围 [起始列, 结束列]（1 起始）
     *   - `formulas`（bool，默认 false）：是否返回公式原文（默认返回值）
     *   - `include_formulas`（bool，默认 false）：是否在结果中附带 formulas 映射
     *   - `with_meta`（bool，默认 false）：是否附带单元格样式、批注、超链接等元数据
     *   - `include_styles`（bool，默认 false）：是否解析样式表
     *   - `include_image_data`（bool，默认 true）：是否在图片清单中携带二进制 data
     *   - `image_path`（string|null，默认 null）：图片落盘目录（0444 只读）
     *   - `image_namer`（callable|null，默认 null）：自定义图片命名回调
     *   - `replace_image_value`（bool，默认 false）：是否用图片占位文本替换单元格值
     *   - `date_format`（string，默认 Y-m-d H:i:s）：日期序列号格式化模板
     *   - `big_number_as_string`（bool，默认 true）：超长整数与超精度数值是否保留原始精确字符串，避免科学计数法与末位丢失
     *   - `normalize_float`（bool，默认 false）：是否按 Excel 15 位有效数字消除浮点尾差（如 0.30000000000000004 → 0.3）
     *   - `csv`（array|null，默认 null）：CSV 解析选项：delimiter/encoding/bom 等
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析 xl/embeddings 附件
     *   - `attachment_binary`（bool，默认 false）：附件是否携带二进制
     *   - `attachment_path`（string|null，默认 null）：附件落盘目录（0444 只读）
     *   - `security`（Security|array|null，默认 null）：安全校验器实例或选项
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
     * @return array<string,mixed>
     */
    public static function meta(string $filePath, array $options = []): array
    {
        if (self::detectFormat($filePath) === 'csv') {
            $sheet = Csv::read($filePath, ['max_rows' => 1] + $options);

            return [
                'format' => 'csv',
                'sheets' => [['name' => $sheet['name'], 'index' => 0, 'rows' => $sheet['max_row'], 'cols' => $sheet['max_col']]],
                'defined_names' => [],
                'properties' => [],
            ];
        }

        return Import::metaFile($filePath, $options['sheet'] ?? null, $options);
    }

    /**
     * 一行式写入 xlsx 文件
     *
     * @param  string  $path  保存路径
     * @param  array<string,mixed>  $sheets  工作表定义（键为表名，值为行数组或 ['rows'=>..., ...选项]）
     * @param  array<string,mixed>  $options  全局选项：image_mode / file_name / creator / properties / tables / defined_names 等
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `header`（bool，默认 false）：首行是否为表头（与 rows 同级配置）
     *   - `widths`（array|string，默认 []）：列宽映射；支持 "auto" 整表自适应或单列 "A"=>"auto"
     *   - `row_heights`（array，默认 []）：行高映射（行号 => 磅值）
     *   - `styles`（array，默认 []）：单元格样式映射：按坐标或区域配置字体/填充/边框/对齐
     *   - `formulas`（array，默认 []）：公式映射（单元格坐标 => 不含 = 的公式）
     *   - `merges`（array，默认 []）：合并单元格区域数组，如 ["A1:D1"]
     *   - `freeze`（string，默认 ''）：冻结窗格坐标，如 A2
     *   - `autofilter`（string|bool，默认 false）：自动筛选区域；true 自动取数据区 A1:末列末行
     *   - `comments`（array，默认 []）：批注映射（单元格坐标 => 文本），自动生成 VML 锚点
     *   - `conditional_formats`（array，默认 []）：条件格式规则列表
     *   - `data_validations`（array，默认 []）：数据验证规则列表
     *   - `images`（array，默认 []）：图片列表，每项含 cell 与 path/data，支持 Excel/WPS 双模式
     *   - `image_mode`（string，默认 excel）：图片承载模式：excel（标准 drawing）/wps（cellimages DISPIMG）
     *   - `attachments`（array，默认 []）：附件列表，每项含 cell 与 path/data/name
     *   - `image_path`（string|null，默认 null）：导出时读取本地图片的基准目录
     *   - `image_namer`（callable|null，默认 null）：图片命名回调
     *   - `tab_color`（string|null，默认 null）：工作表标签颜色（6 位十六进制）
     *   - `show_grid_lines`（bool，默认 true）：是否显示网格线
     *   - `page_setup`（array，默认 []）：页面设置：orientation/paperSize/fitToWidth 等
     *   - `print_options`（array，默认 []）：打印选项：printArea/printTitleRows 等
     *   - `protection`（array|bool，默认 false）：工作表保护配置
     *   - `defined_names`（array，默认 []）：工作簿定义名称
     *   - `calc_mode`（string，默认 auto）：计算模式：auto/manual
     *   - `max_cells`（int，默认 0）：导出单元格总数上限，0 使用默认
     *   - `max_bytes`（int，默认 0）：导出字节上限，0 使用默认
     *   - `file_name`（string|null，默认 null）：下载响应文件名
     *   - `csv`（array|null，默认 null）：CSV 子文件选项（转换接口使用）
     *   - `export`（array|null，默认 null）：导出子选项（转换接口使用）
     *
     * @return string 实际保存路径
     */
    public static function write(string $path, array $sheets, array $options = []): string
    {
        return Export::saveAs($path, $sheets, $options);
    }

    /**
     * 生成浏览器下载响应（纯内存生成，零服务器临时文件；Laravel / ThinkPHP 返回框架原生 Response，CLI 自动落盘）
     *
     * @param  string  $fileName  下载文件名
     * @param  array<string,mixed>  $sheets  工作表定义
     * @param  array<string,mixed>  $options  全局选项
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `header`（bool，默认 false）：首行是否为表头（与 rows 同级配置）
     *   - `widths`（array|string，默认 []）：列宽映射；支持 "auto" 整表自适应或单列 "A"=>"auto"
     *   - `row_heights`（array，默认 []）：行高映射（行号 => 磅值）
     *   - `styles`（array，默认 []）：单元格样式映射：按坐标或区域配置字体/填充/边框/对齐
     *   - `formulas`（array，默认 []）：公式映射（单元格坐标 => 不含 = 的公式）
     *   - `merges`（array，默认 []）：合并单元格区域数组，如 ["A1:D1"]
     *   - `freeze`（string，默认 ''）：冻结窗格坐标，如 A2
     *   - `autofilter`（string|bool，默认 false）：自动筛选区域；true 自动取数据区 A1:末列末行
     *   - `comments`（array，默认 []）：批注映射（单元格坐标 => 文本），自动生成 VML 锚点
     *   - `conditional_formats`（array，默认 []）：条件格式规则列表
     *   - `data_validations`（array，默认 []）：数据验证规则列表
     *   - `images`（array，默认 []）：图片列表，每项含 cell 与 path/data，支持 Excel/WPS 双模式
     *   - `image_mode`（string，默认 excel）：图片承载模式：excel（标准 drawing）/wps（cellimages DISPIMG）
     *   - `attachments`（array，默认 []）：附件列表，每项含 cell 与 path/data/name
     *   - `image_path`（string|null，默认 null）：导出时读取本地图片的基准目录
     *   - `image_namer`（callable|null，默认 null）：图片命名回调
     *   - `tab_color`（string|null，默认 null）：工作表标签颜色（6 位十六进制）
     *   - `show_grid_lines`（bool，默认 true）：是否显示网格线
     *   - `page_setup`（array，默认 []）：页面设置：orientation/paperSize/fitToWidth 等
     *   - `print_options`（array，默认 []）：打印选项：printArea/printTitleRows 等
     *   - `protection`（array|bool，默认 false）：工作表保护配置
     *   - `defined_names`（array，默认 []）：工作簿定义名称
     *   - `calc_mode`（string，默认 auto）：计算模式：auto/manual
     *   - `max_cells`（int，默认 0）：导出单元格总数上限，0 使用默认
     *   - `max_bytes`（int，默认 0）：导出字节上限，0 使用默认
     *   - `file_name`（string|null，默认 null）：下载响应文件名
     *   - `csv`（array|null，默认 null）：CSV 子文件选项（转换接口使用）
     *   - `export`（array|null，默认 null）：导出子选项（转换接口使用）
     *
     * @return object|Response 框架响应对象或原生 Response 值对象
     */
    public static function download(string $fileName, array $sheets, array $options = []): object
    {
        if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) === 'csv') {
            $rows = [];
            foreach ($sheets as $definition) {
                $rows = is_array($definition) && array_key_exists('rows', $definition)
                    ? $definition['rows'] : $definition;
                break;
            }
            $csvOptions = is_array($options['csv'] ?? null) ? $options['csv'] : [];

            return Response::make(Csv::binary($rows, $csvOptions), $fileName, Response::MIME_CSV);
        }

        return Response::make(Export::binary($sheets, $options), $fileName, Response::MIME_XLSX);
    }

    /**
     * 生成 xlsx 二进制字符串（不落盘，适合直接上传或作为接口响应）
     *
     * @param  array  $sheets  工作表映射（表名 => 行数组或工作表配置）
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `header`（bool，默认 false）：首行是否为表头（与 rows 同级配置）
     *   - `widths`（array|string，默认 []）：列宽映射；支持 "auto" 整表自适应或单列 "A"=>"auto"
     *   - `row_heights`（array，默认 []）：行高映射（行号 => 磅值）
     *   - `styles`（array，默认 []）：单元格样式映射：按坐标或区域配置字体/填充/边框/对齐
     *   - `formulas`（array，默认 []）：公式映射（单元格坐标 => 不含 = 的公式）
     *   - `merges`（array，默认 []）：合并单元格区域数组，如 ["A1:D1"]
     *   - `freeze`（string，默认 ''）：冻结窗格坐标，如 A2
     *   - `autofilter`（string|bool，默认 false）：自动筛选区域；true 自动取数据区 A1:末列末行
     *   - `comments`（array，默认 []）：批注映射（单元格坐标 => 文本），自动生成 VML 锚点
     *   - `conditional_formats`（array，默认 []）：条件格式规则列表
     *   - `data_validations`（array，默认 []）：数据验证规则列表
     *   - `images`（array，默认 []）：图片列表，每项含 cell 与 path/data，支持 Excel/WPS 双模式
     *   - `image_mode`（string，默认 excel）：图片承载模式：excel（标准 drawing）/wps（cellimages DISPIMG）
     *   - `attachments`（array，默认 []）：附件列表，每项含 cell 与 path/data/name
     *   - `image_path`（string|null，默认 null）：导出时读取本地图片的基准目录
     *   - `image_namer`（callable|null，默认 null）：图片命名回调
     *   - `tab_color`（string|null，默认 null）：工作表标签颜色（6 位十六进制）
     *   - `show_grid_lines`（bool，默认 true）：是否显示网格线
     *   - `page_setup`（array，默认 []）：页面设置：orientation/paperSize/fitToWidth 等
     *   - `print_options`（array，默认 []）：打印选项：printArea/printTitleRows 等
     *   - `protection`（array|bool，默认 false）：工作表保护配置
     *   - `defined_names`（array，默认 []）：工作簿定义名称
     *   - `calc_mode`（string，默认 auto）：计算模式：auto/manual
     *   - `max_cells`（int，默认 0）：导出单元格总数上限，0 使用默认
     *   - `max_bytes`（int，默认 0）：导出字节上限，0 使用默认
     *   - `file_name`（string|null，默认 null）：下载响应文件名
     *   - `csv`（array|null，默认 null）：CSV 子文件选项（转换接口使用）
     *   - `export`（array|null，默认 null）：导出子选项（转换接口使用）
     *
     * @return string 字符串结果
     */
    public static function binary(array $sheets, array $options = []): string
    {
        return Export::binary($sheets, $options);
    }

    /**
     * 获取链式构建器
     *
     * @return Export Export 类型结果
     */
    public static function builder(): Export
    {
        return Export::make();
    }

    /**
     * 获取流式/分步读取器
     *
     * @param  ?string  $filePath  文件路径；默认 null
     * @param  ?Security  $security  安全校验器实例；默认 null
     * @return Import Import 类型结果
     */
    public static function reader(?string $filePath = null, ?Security $security = null): Import
    {
        return Import::make($filePath, $security);
    }

    /**
     * 构建通用下载响应对象
     */
    public static function response(
        string $binary,
        string $fileName,
        string $contentType = Response::MIME_XLSX
    ): object {
        return Response::make($binary, $fileName, $contentType);
    }

    /**
     * 检测表格格式（扩展名快速路径 + 内容结构兜底）
     *
     * @param  string  $filePath  文件路径
     * @return string 'xlsx' | 'xlsm' | 'csv'
     */
    public static function detectFormat(string $filePath): string
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (in_array($extension, ['xlsx', 'xlsm', 'csv'], true)) {
            return $extension;
        }

        // 扩展名缺失/未知：按文件真实结构判定（ZIP 中央目录特征，零解压）
        $kind = Detector::detect($filePath)['kind'];
        if (in_array($kind, ['xlsx', 'xlsm'], true)) {
            return $kind;
        }
        if ($kind === 'text' && self::isExcel($filePath)) {
            // Detector 的结构级确认（文本 + csv/tsv 扩展名或分隔符一致嗅探）
            return 'csv';
        }

        throw new InvalidFormatException("不支持的表格格式：.{$extension}，仅支持 .xlsx / .xlsm / .csv");
    }

    /**
     * 判断文件是否为「表格」（xlsx / xlsm / csv，结构级判定，不信任扩展名）
     *
     * 判定依据（委托 Detector，零解压）：
     * - xlsx/xlsm：ZIP magic + 中央目录存在规范位置的 xl/workbook.xml；
     * - csv：可读文本（可打印率 ≥85%、无 NUL）且（扩展名 csv/tsv 或首行起
     *   分隔符数量一致的表格结构嗅探）；
     * - 扩展名与内容不符（如 PE 改名为 .xlsx）→ false。
     *
     * @param  string  $filePath  待判定文件路径
     * @param  bool  $allowCsv  是否把 CSV/TSV 计入（默认 true；传 false 仅认 OOXML 表格）
     * @return bool
     *
     * @example Excel::isExcel('/tmp/upload.bin') → true（无扩展名，内部是 SpreadsheetML）
     * @example Excel::isExcel('/tmp/word.xlsx') → false（扩展名 xlsx 但内部是 word/document.xml）
     * @scenario 导入入口预筛、上传校验、批量报表转换
     */
    public static function isExcel(string $filePath, bool $allowCsv = true): bool
    {
        return Detector::isSpreadsheet($filePath, ['allow_csv' => $allowCsv]);
    }

    /**
     * 结构级文件类型检测（透传 Detector::detect，永不抛异常）
     *
     * @param  string  $filePath  文件路径
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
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
     * @return array{kind:string,components:array<int,string>,size:int|null,extension:string,obfuscated:bool,encrypted:bool,dangerous:bool}
     *
     * @example Excel::inspect('/tmp/mystery') → ['kind' => 'xlsm', 'dangerous' => false, …]
     */
    public static function inspect(string $filePath, array $options = []): array
    {
        return Detector::detect($filePath, $options);
    }

    /**
     * 表格格式互转（xlsx ↔ csv、xlsx → xlsx 重设图片模式）
     *
     * @param  string  $source  源文件
     * @param  string  $target  目标文件（扩展名决定格式）
     * @param  array<string,mixed>  $options  转换选项：sheet / csv / export
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `csv`（array，默认 []）：CSV 解析/写出选项，详见 docs/06-CSV-API.md
     *   - `export`（array，默认 []）：Excel 导出选项，详见 docs/04-export-options.md
     *   - `sheet`（int|string，默认 0）：目标工作表索引或名称
     *
     * @return string 目标文件路径
     */
    public static function convert(string $source, string $target, array $options = []): string
    {
        $sourceFormat = self::detectFormat($source);
        $targetFormat = self::detectFormat($target);
        $csvOptions = is_array($options['csv'] ?? null) ? $options['csv'] : [];
        $exportOptions = is_array($options['export'] ?? null) ? $options['export'] : [];

        if ($targetFormat === 'csv') {
            $rows = self::rows($source, $options['sheet'] ?? 0, $options);
            Csv::write($target, $rows, $csvOptions);

            return $target;
        }

        if ($sourceFormat === 'csv') {
            $sheet = Csv::read($source, $csvOptions);
            $name = pathinfo($target, PATHINFO_FILENAME);

            return Export::saveAs($target, [$name => [
                'rows' => $sheet['rows'],
            ]], $exportOptions);
        }

        $data = self::read($source, $options);
        $sheets = [];
        foreach ($data as $name => $sheet) {
            $sheets[$name] = [
                'rows' => $sheet['rows'],
                'merge' => $sheet['merges'] ?? [],
            ];
        }

        return Export::saveAs($target, $sheets, $exportOptions);
    }

    /**
     * 将 xlsx / xlsm 指定工作表导出为 CSV
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `delimiter`（string，默认 ','）：字段分隔符（单字符）
     *   - `enclosure`（string，默认 "'"）：文本包围符（单字符，实际默认双引号）
     *   - `newline`（string，默认 "\r\n"）：行结束符
     *   - `bom`（bool，默认 true）：是否写入 UTF-8 BOM（Excel 中文兼容）
     *   - `escape_formula`（bool，默认 true）：是否为 = + - @ 开头字段加单引号防 CSV 公式注入
     *   - `encoding`（string|null，默认 null）：读取时字符编码，null 自动探测 UTF-8/GBK
     *   - `max_source_size`（int，默认 52428800）：CSV 源文件最大字节数
     *   - `max_rows`（int，默认 1048576）：最大行数
     *   - `max_field_length`（int，默认 1048576）：单字段最大字符数
     *   - `max_grid_cells`（int，默认 5000000）：网格元素总数上限
     *   - `sheet_name`（string，默认 Sheet1）：CSV 转工作表时的工作表名
     *
     */
    public static function toCsv(
        string $filePath,
        string $target,
        int|string $sheet = 0,
        array $options = []
    ): string {
        $rows = self::rows($filePath, $sheet, $options);

        return self::convertRowsToCsv($rows, $target, $options['csv'] ?? []);
    }

    /**
     * 将二维数组直接导出为 CSV
     *
     * @param  array<int,array<int,mixed>>  $rows
     * @param  string  $target  目标文件路径
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `delimiter`（string，默认 ','）：字段分隔符（单字符）
     *   - `enclosure`（string，默认 "'"）：文本包围符（单字符，实际默认双引号）
     *   - `newline`（string，默认 "\r\n"）：行结束符
     *   - `bom`（bool，默认 true）：是否写入 UTF-8 BOM（Excel 中文兼容）
     *   - `escape_formula`（bool，默认 true）：是否为 = + - @ 开头字段加单引号防 CSV 公式注入
     *   - `encoding`（string|null，默认 null）：读取时字符编码，null 自动探测 UTF-8/GBK
     *   - `max_source_size`（int，默认 52428800）：CSV 源文件最大字节数
     *   - `max_rows`（int，默认 1048576）：最大行数
     *   - `max_field_length`（int，默认 1048576）：单字段最大字符数
     *   - `max_grid_cells`（int，默认 5000000）：网格元素总数上限
     *   - `sheet_name`（string，默认 Sheet1）：CSV 转工作表时的工作表名
     *
     * @return string 字符串结果
     */
    public static function convertRowsToCsv(array $rows, string $target, array $options = []): string
    {
        Csv::write($target, $rows, is_array($options) ? $options : []);

        return $target;
    }

    /**
     * 将 CSV 转换为 xlsx
     *
     * @param  string  $csvPath  参数 csvPath
     * @param  string  $xlsxPath  参数 xlsxPath
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `delimiter`（string，默认 ','）：字段分隔符（单字符）
     *   - `enclosure`（string，默认 "'"）：文本包围符（单字符，实际默认双引号）
     *   - `newline`（string，默认 "\r\n"）：行结束符
     *   - `bom`（bool，默认 true）：是否写入 UTF-8 BOM（Excel 中文兼容）
     *   - `escape_formula`（bool，默认 true）：是否为 = + - @ 开头字段加单引号防 CSV 公式注入
     *   - `encoding`（string|null，默认 null）：读取时字符编码，null 自动探测 UTF-8/GBK
     *   - `max_source_size`（int，默认 52428800）：CSV 源文件最大字节数
     *   - `max_rows`（int，默认 1048576）：最大行数
     *   - `max_field_length`（int，默认 1048576）：单字段最大字符数
     *   - `max_grid_cells`（int，默认 5000000）：网格元素总数上限
     *   - `sheet_name`（string，默认 Sheet1）：CSV 转工作表时的工作表名
     *
     * @return string 字符串结果
     */
    public static function fromCsv(string $csvPath, string $xlsxPath, array $options = []): string
    {
        return self::convert($csvPath, $xlsxPath, $options);
    }

    /**
     * 校验并确认目标路径可写（避免静默失败）
     *
     * @param  string  $path  文件路径
     */
    public static function assertWritable(string $path): void
    {
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new WriteException("无法创建输出目录：{$directory}");
        }
        if (file_exists($path) && ! is_writable($path)) {
            throw new WriteException("目标文件不可写：{$path}");
        }
    }

    /**
     * 一行式快速导出：二维数组直接成表，自动表头 + auto 列宽 + 筛选
     *
     * 面向"手里只有一个 rows 数组"的最常见场景，默认值全部取最佳实践：
     * 首行为表头（加粗底色冻结）、列宽自适应、数据区自动筛选、落盘权限收紧。
     * 需要精细控制时仍用 write()/builder()。
     *
     * @param  string  $path  目标文件路径
     * @param  array<int,array<int,mixed>>  $rows  二维数组（首行视为表头）
     * @param  string  $sheetName  工作表名
     * @param  array<string,mixed>  $options  覆盖默认项（widths/autofilter/header/…）
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `header`（bool，默认 false）：首行是否为表头（与 rows 同级配置）
     *   - `widths`（array|string，默认 []）：列宽映射；支持 "auto" 整表自适应或单列 "A"=>"auto"
     *   - `row_heights`（array，默认 []）：行高映射（行号 => 磅值）
     *   - `styles`（array，默认 []）：单元格样式映射：按坐标或区域配置字体/填充/边框/对齐
     *   - `formulas`（array，默认 []）：公式映射（单元格坐标 => 不含 = 的公式）
     *   - `merges`（array，默认 []）：合并单元格区域数组，如 ["A1:D1"]
     *   - `freeze`（string，默认 ''）：冻结窗格坐标，如 A2
     *   - `autofilter`（string|bool，默认 false）：自动筛选区域；true 自动取数据区 A1:末列末行
     *   - `comments`（array，默认 []）：批注映射（单元格坐标 => 文本），自动生成 VML 锚点
     *   - `conditional_formats`（array，默认 []）：条件格式规则列表
     *   - `data_validations`（array，默认 []）：数据验证规则列表
     *   - `images`（array，默认 []）：图片列表，每项含 cell 与 path/data，支持 Excel/WPS 双模式
     *   - `image_mode`（string，默认 excel）：图片承载模式：excel（标准 drawing）/wps（cellimages DISPIMG）
     *   - `attachments`（array，默认 []）：附件列表，每项含 cell 与 path/data/name
     *   - `image_path`（string|null，默认 null）：导出时读取本地图片的基准目录
     *   - `image_namer`（callable|null，默认 null）：图片命名回调
     *   - `tab_color`（string|null，默认 null）：工作表标签颜色（6 位十六进制）
     *   - `show_grid_lines`（bool，默认 true）：是否显示网格线
     *   - `page_setup`（array，默认 []）：页面设置：orientation/paperSize/fitToWidth 等
     *   - `print_options`（array，默认 []）：打印选项：printArea/printTitleRows 等
     *   - `protection`（array|bool，默认 false）：工作表保护配置
     *   - `defined_names`（array，默认 []）：工作簿定义名称
     *   - `calc_mode`（string，默认 auto）：计算模式：auto/manual
     *   - `max_cells`（int，默认 0）：导出单元格总数上限，0 使用默认
     *   - `max_bytes`（int，默认 0）：导出字节上限，0 使用默认
     *   - `file_name`（string|null，默认 null）：下载响应文件名
     *   - `csv`（array|null，默认 null）：CSV 子文件选项（转换接口使用）
     *   - `export`（array|null，默认 null）：导出子选项（转换接口使用）
     *
     * @return string  实际落盘路径
     *
     * @example Excel::quick('/tmp/订单.xlsx', $rows)  → 一行出表
     * @scenario 后台"导出"按钮、脚本报表等零配置场景
     */
    public static function quick(string $path, array $rows, string $sheetName = 'Sheet1', array $options = []): string
    {
        $definition = array_merge([
            'rows'       => $rows,
            'header'     => true,
            'widths'     => 'auto',
            'autofilter' => true,
            'freeze'     => 'A2',
        ], $options);

        return self::write($path, [$sheetName => $definition]);
    }

    /**
     * 内存行聚合透视：把明细 rows 按维度分组聚合为汇总表定义
     *
     * 纯 PHP 分组累加（不产出数据透视表 XML，产出的是透视后的结果表），适合
     * "把订单明细转成按客户/月份的汇总报表"这类高频需求。聚合函数支持
     * sum / count / avg / max / min；多度量列一次透视；行组按首次出现顺序输出。
     *
     * @param  array<int,array<int,mixed>>  $rows  明细二维数组（首行表头）
     * @param  array<int,int|string>  $groupBy  分组维度（列名或列索引）
     * @param  array<string,array{column:int|string,func:string}>  $metrics  度量：输出列名 => {column, func}
     * @param  string  $sheetName  用于直接喂给 write()/quick() 的工作表名
     * @return array<string,mixed>  可直接作为 write() 的 sheets 定义（含表头/样式/列宽）
     *
     * @example Excel::write('/tmp/汇总.xlsx', Excel::pivot($orderRows, ['客户'], ['总金额' => ['column' => '金额', 'func' => 'sum'], '单数' => ['column' => '单号', 'func' => 'count']]))
     * @scenario 报表二次加工：明细数据 → 分组汇总 → 一步导出
     */
    public static function pivot(
        array $rows,
        array $groupBy,
        array $metrics,
        string $sheetName = '数据透视'
    ): array {
        if ($rows === [] || $groupBy === [] || $metrics === []) {
            throw new InvalidArgumentException('pivot 需要非空的 rows / groupBy / metrics');
        }
        $headerRow = array_values($rows[0] ?? []);
        $columnIndex = static function (int|string $column) use ($headerRow): int {
            if (is_int($column)) {
                return $column;
            }
            $position = array_search($column, $headerRow, true);
            if ($position === false) {
                throw new InvalidArgumentException("透视列不存在：{$column}");
            }

            return (int) $position;
        };
        $groupIndexes = array_map($columnIndex, $groupBy);
        $metricResolved = [];
        foreach ($metrics as $outputName => $metric) {
            $func = strtolower((string) ($metric['func'] ?? 'sum'));
            if (! in_array($func, ['sum', 'count', 'avg', 'max', 'min'], true)) {
                throw new InvalidArgumentException("不支持的聚合函数：{$func}");
            }
            $metricResolved[(string) $outputName] = ['index' => $columnIndex($metric['column'] ?? 0), 'func' => $func];
        }

        $groups = [];
        foreach (array_slice($rows, 1) as $row) {
            $keyParts = [];
            foreach ($groupIndexes as $index) {
                $keyParts[] = (string) ($row[$index] ?? '');
            }
            $groupKey = implode("\x1F", $keyParts);
            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = ['keys' => $keyParts, 'values' => []];
            }
            foreach ($metricResolved as $outputName => $metric) {
                $groups[$groupKey]['values'][$outputName][] = $row[$metric['index']] ?? null;
            }
        }

        $aggregate = static function (array $values, string $func): int|float|null {
            $numeric = [];
            foreach ($values as $value) {
                if (is_int($value) || is_float($value)) {
                    $numeric[] = $value;
                } elseif (is_string($value) && is_numeric($value)) {
                    $numeric[] = $value + 0;
                }
            }
            $count = $func === 'count' ? count($values) : count($numeric);
            if ($count === 0) {
                return $func === 'count' ? 0 : null;
            }
            // 浮点整值归一为 int（16.0 → 16），保证聚合结果可精确比较与 Excel 显示整洁
            $normalize = static fn (int|float $number): int|float
                => is_float($number) && ! is_nan($number) && is_infinite($number) === false
                    && abs($number - round($number)) < 1.0e-9 ? (int) round($number) : $number;

            return match ($func) {
                'sum' => $normalize(array_sum($numeric)),
                'avg' => $normalize(round(array_sum($numeric) / max(1, count($numeric)), 4)),
                'max' => $normalize(max($numeric)),
                'min' => $normalize(min($numeric)),
                default => $count,
            };
        };

        $pivotHeader = array_map(static fn (int $index): string => (string) ($headerRow[$index] ?? "列{$index}"), $groupIndexes);
        foreach (array_keys($metricResolved) as $outputName) {
            $pivotHeader[] = $outputName;
        }
        $pivotRows = [$pivotHeader];
        foreach ($groups as $group) {
            $line = $group['keys'];
            foreach ($metricResolved as $outputName => $metric) {
                $line[] = $aggregate($group['values'][$outputName], $metric['func']);
            }
            $pivotRows[] = $line;
        }

        return [
            $sheetName => [
                'rows'   => $pivotRows,
                'header' => true,
                'widths' => 'auto',
            ],
        ];
    }
}
