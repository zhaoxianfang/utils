<?php

/**
 * ============================================================================
 * Excel / WPS 表格读取工具类
 * ============================================================================
 *
 * 纯 PHP 实现（仅依赖内置 zip / dom 扩展），直接解析 OOXML（xlsx / xlsm），
 * 不依赖 PhpSpreadsheet、Maatwebsite Excel 等任何第三方组件。
 *
 * 核心能力：
 * - 读取 WPS 与 Microsoft Office 保存的 .xlsx / .xlsm 工作簿
 * - 多工作表完整内容、单元格数据类型、合并单元格与公式缓存值
 * - 图片三通道精确提取（WPS DISPIMG / Microsoft 365 富值 / 传统 drawing 锚点）
 * - 图片保存到服务器本地，默认命名为「工作表名_行号_列号.扩展名」
 *
 * @package     zxf\Utils\Office\Excel
 * @link        https://github.com/zhaoxianfang/utils
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Generator;
use InvalidArgumentException;
use Throwable;
use XMLReader;
use ZipArchive;
use zxf\Utils\Office\Excel\Exception\ExcelException;
use zxf\Utils\Office\FileGuard;
use zxf\Utils\Office\OfficeUtil;
use zxf\Utils\Office\Excel\Exception\InvalidFormatException;
use zxf\Utils\Office\Excel\Exception\LimitExceededException;
use zxf\Utils\Office\Excel\Exception\SecurityViolationException;
use zxf\Utils\Office\Excel\Exception\WriteException;

/**
 * Excel / WPS 表格读取工具类
 *
 * 单元格图片三通道提取（三者为互不相同的真实 OOXML 机制，绝不混用）：
 * 1) WPS 单元格图片：单元格为 =_xlfn.DISPIMG("ID_xxx",1) 伪公式，
 *    ID → xl/cellimages.xml 的 cNvPr@name → a:blip@r:embed → cellimages.xml.rels → xl/media
 * 2) Microsoft 365「置于单元格中」图片：单元格为 #VALUE! 且带 vm 值元数据索引，
 *    vm → metadata.xml 的 valueMetadata/bk/rc → futureMetadata/rvb → rdRichValue/rv
 *    → rdRichValueStructure(_localImage) → richValueRel/rel@r:id → xl/media
 * 3) 传统浮动图片：xl/drawings/drawing*.xml 的 oneCellAnchor / twoCellAnchor 锚点
 *
 * 说明：Microsoft 365 新版在单元格内嵌图片使用的是 rich value（富值）机制，
 * 并不存在所谓 x14:cellImage 元素；WPS 的 DISPIMG 为伪公式而非真实函数。
 * 本类按各格式的真实结构分别处理，不使用宽泛的属性匹配臆测图片位置。
 *
 * 典型用法：
 * ```php
 * // 一次性读取全部工作表（含图片，并保存到本地）
 * $data = Import::read('/path/a.xlsx', [
 *     'image_path' => '/path/uploads/excel',
 *     'replace_image_value' => true,
 * ]);
 *
 * // 分步读取
 * $reader = Import::make('/path/a.xlsx')->setImageSavePath('/path/uploads/excel');
 * $names  = $reader->getSheetNames();
 * $sheet  = $reader->getSheetData(0);          // ['name','rows','images','merges',...]
 * $all    = $reader->getData();                // [工作表名 => sheet 结构]
 * $reader->close();
 * ```
 *
 * @package zxf\Utils\Office\Excel
 */
final class Import
{
    /** @var string SpreadsheetML 主命名空间 */
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    /** @var string Office Document 关系命名空间 */
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @var string DrawingML 电子表格绘图命名空间 */
    private const NS_XDR = 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing';

    /** @var string DrawingML 主命名空间 */
    private const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    /** @var string WPS 自定义单元格图片命名空间（不同版本前缀可能不同，解析时以 local-name 兜底） */
    private const NS_ETC = 'http://www.wps.cn/officeDocument/2013/etCustomData';

    /** @var string Microsoft 富数据（rich value）命名空间，Excel 2019/365 使用 */
    private const NS_RICH = 'http://schemas.microsoft.com/office/spreadsheetml/2017/richdata';

    /** @var string Microsoft 富值关系（rich value rel）命名空间 */
    private const NS_RICH_REL = 'http://schemas.microsoft.com/office/spreadsheetml/2022/richvaluerel';

    /** @var ZipArchive|null 当前打开的包 */
    private ?ZipArchive $zip = null;

    /** @var string 当前文件路径 */
    private string $filePath = '';

    /** @var array<int,string> 共享字符串表 */
    private array $sharedStrings = [];

    /** @var array<int,bool> 样式索引 => 是否为日期/时间格式 */
    private array $styleIsDate = [];

    /** @var array<int,array{name:string,sheetId:int,rId:string,target:string}> 工作表信息 */
    private array $sheets = [];

    /** @var array<string,string> 工作簿关系 rId => target */
    private array $workbookRels = [];

    /** @var bool 是否使用 1904 日期系统 */
    private bool $date1904 = false;

    /** @var array<string,string>|null WPS 图片 ID => 包内媒体路径（延迟解析缓存） */
    private ?array $wpsImageMap = null;

    /** @var array<int,string>|null Microsoft 富值 vm 索引 => 包内媒体路径（延迟解析缓存） */
    private ?array $richValueImageMap = null;

    /** @var int 单表最大行数（OOXML 规范为 1048576，可通过 setLimits 调整） */
    private int $maxRows = 1048576;

    /** @var int 单表最大列数（OOXML 规范为 16384，可通过 setLimits 调整） */
    private int $maxColumns = 16384;

    /** @var int 单表最大单元格数（0 表示不限制，默认 200 万） */
    private int $maxCells = 2000000;

    /** @var int 单表规整后二维网格元素数上限（0 表示不限制，默认 500 万），防止稀疏远坐标撑爆密集数组 */
    private int $maxGridCells = 5000000;

    /** @var array<string,array{data:string,extension:string,mime:string,size:int}> 图片字节缓存（按媒体路径去重，避免重复读取放大内存） */
    private array $imageCache = [];

    /** @var string 图片保存目录，空字符串表示不落盘 */
    private string $imageSavePath = '';

    /** @var Closure|null 图片命名回调 */
    private ?Closure $imageNamer = null;

    /** @var string 日期输出格式 */
    private string $dateFormat = 'Y-m-d H:i:s';

    /** @var bool 超长数字与超精度数值是否保留原始精确字符串（默认 true，避免 ID 精度丢失） */
    private bool $preserveOversizedNumbers = true;

    /** @var bool 是否按 Excel 15 位有效数字归一化浮点尾差（默认 false，无损保真） */
    private bool $normalizeFloat = false;

    /** @var bool 是否把单元格中的 DISPIMG 公式替换为图片保存路径 */
    private bool $replaceImageValue = false;

    /** @var bool 是否在图片信息中返回原始二进制数据 */
    private bool $includeImageData = true;

    /** @var bool 是否返回单元格样式明细（默认 false，避免大表性能损耗） */
    private bool $includeStyles = false;

    /** @var bool 是否返回公式详情映射（formula_cells，含共享公式展开结果） */
    private bool $includeFormulas = false;

    /** @var bool 是否对缺失缓存值的公式自动求值（默认 true） */
    private bool $evaluateFormulas = true;

    /** @var bool 是否把以 = 开头的纯文本单元格也当作公式求值（默认 false，防注入） */
    private bool $evaluateTextFormulas = false;

    /** @var array{0:int,1:int}|null 行范围过滤（0 起始闭区间） */
    private ?array $rowRange = null;

    /** @var array{0:int,1:int}|null 列范围过滤（0 起始闭区间） */
    private ?array $columnRange = null;

    /** @var int 读取行数上限（0 表示不限制） */
    private int $maxReadRows = 0;

    /** @var array<int,string>|null 工作簿定义名称缓存 */
    private ?array $definedNamesCache = null;

    /** @var array<string,mixed>|null 工作簿文档属性缓存 */
    private ?array $workbookPropertiesCache = null;

    /** @var Security 安全校验器 */
    private Security $security;

    /**
     * 构造函数
     *
     * @param  string|null  $filePath  表格文件路径，传入时立即打开
     * @param  Security|null  $security  安全校验器，缺省时使用默认限制
     */
    public function __construct(?string $filePath = null, ?Security $security = null)
    {
        $this->security = $security ?? new Security;
        if ($filePath !== null && $filePath !== '') {
            $this->load($filePath);
        }
    }

    /**
     * 析构时自动关闭压缩包
     */
    public function __destruct()
    {
        $this->close();
    }

    /**
     * 静态工厂
     *
     * @param  string|null  $filePath  表格文件路径
     * @param  ?Security  $security  安全校验器实例；默认 null
     * @return static 当前实例（链式调用）
     */
    public static function make(?string $filePath = null, ?Security $security = null): static
    {
        return new static($filePath, $security);
    }

    /**
     * 一次性读取工作簿全部内容（静态快捷方法）
     *
     * 支持选项键：
     * - image_path: string          图片保存目录
     * - image_namer: callable       自定义图片命名回调
     * - date_format: string         日期输出格式
     * - replace_image_value: bool   是否用图片路径替换 DISPIMG 公式
     * - include_image_data: bool    是否返回图片二进制
     * - include_styles: bool        是否返回单元格样式明细（默认 false，避免大表性能损耗）
     * - max_rows: int               单表行数上限（默认 1048576）
     * - max_columns: int            单表列数上限（默认 16384）
     * - max_cells: int              单表单元格数量上限（默认 200 万，0 不限制）
     * - max_grid_cells: int         单表规整后二维网格元素数上限（默认 500 万，0 不限制）
     * - include_formulas: bool      是否返回公式详情映射 formula_cells（含共享公式展开）
     * - sheets: array               仅读取指定工作表名称或序号（如 ['Sheet1', 2]）
     * - row_range: string|array     行范围过滤，如 '1:100' 或 [1, 100]（1 起始闭区间）
     * - column_range: string|array  列范围过滤，如 'A:C' 或 [0, 2]（字母或 0 起始索引）
     * - max_read_rows: int          单表最多读取的数据行数（0 不限制）
     * - attachments: bool           是否解析嵌入附件（默认 false；true 时自动允许 xl/embeddings/*，
     *                               仅只读提取，可配 attachment_binary / attachment_path 落盘 0444）
     * - security: Security|array    安全校验器实例或 Security 构造选项
     *
     * @param  string  $filePath  表格文件路径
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
     * @return array<string,array<string,mixed>> 以工作表名为键的完整数据
     */
    public static function read(string $filePath, array $options = []): array
    {
        $securityOption = $options['security'] ?? null;
        if ($securityOption instanceof Security) {
            $security = $securityOption;
        } else {
            $securityOptions = is_array($securityOption) ? $securityOption : [];
            // attachments=true 自动放开 xl/embeddings/*（仍拒绝 activeX 与脚本扩展名）
            if (! empty($options['attachments']) && ! array_key_exists('reject_embedded', $securityOptions)) {
                $securityOptions['reject_embedded'] = false;
            }
            $security = new Security($securityOptions);
        }
        $reader = new static($filePath, $security);
        if (isset($options['image_path'])) {
            $reader->setImageSavePath((string) $options['image_path']);
        }
        if (isset($options['image_namer']) && is_callable($options['image_namer'])) {
            $reader->setImageNamer(Closure::fromCallable($options['image_namer']));
        }
        if (isset($options['date_format'])) {
            $reader->setDateFormat((string) $options['date_format']);
        }
        if (isset($options['big_number_as_string'])) {
            $reader->setPreserveOversizedNumbers((bool) $options['big_number_as_string']);
        }
        if (isset($options['normalize_float'])) {
            $reader->setNormalizeFloat((bool) $options['normalize_float']);
        }
        if (isset($options['replace_image_value'])) {
            $reader->setReplaceImageValue((bool) $options['replace_image_value']);
        }
        if (isset($options['include_image_data'])) {
            $reader->setIncludeImageData((bool) $options['include_image_data']);
        }
        if (isset($options['include_styles'])) {
            $reader->setIncludeStyles((bool) $options['include_styles']);
        }
        if (isset($options['include_formulas'])) {
            $reader->setIncludeFormulas((bool) $options['include_formulas']);
        }
        if (isset($options['evaluate_formulas'])) {
            $reader->setEvaluateFormulas((bool) $options['evaluate_formulas']);
        }
        if (isset($options['evaluate_text_formulas'])) {
            $reader->setEvaluateTextFormulas((bool) $options['evaluate_text_formulas']);
        }
        if (isset($options['max_read_rows'])) {
            $reader->setMaxReadRows((int) $options['max_read_rows']);
        }
        if (isset($options['row_range'])) {
            $reader->setRowRangeOption($options['row_range']);
        }
        if (isset($options['column_range'])) {
            $reader->setColumnRangeOption($options['column_range']);
        }
        if (isset($options['max_rows']) || isset($options['max_columns']) || isset($options['max_cells']) || isset($options['max_grid_cells'])) {
            $reader->setLimits(
                (int) ($options['max_rows'] ?? 0),
                (int) ($options['max_columns'] ?? 0),
                (int) ($options['max_cells'] ?? 0),
                (int) ($options['max_grid_cells'] ?? 0)
            );
        }

        try {
            $wantAttachments = ! empty($options['attachments']);
            $attachOptions = [
                'attachment_binary' => (bool) ($options['attachment_binary'] ?? false),
                'attachment_path' => $options['attachment_path'] ?? null,
            ];
            $selected = $options['sheets'] ?? null;
            if (! is_array($selected) || $selected === []) {
                $data = $reader->getData();
                if ($wantAttachments) {
                    foreach ($reader->getSheetNames() as $sheetName) {
                        $info = $reader->resolveSheet($sheetName);
                        $data[$sheetName]['attachments'] = $reader->sheetAttachments($info, $attachOptions);
                    }
                }

                $reader->evaluateWorkbookFormulas($data);

                return $data;
            }
            $result = [];
            foreach ($selected as $sheetKey) {
                $info = $reader->resolveSheet($sheetKey);
                $result[$info['name']] = $reader->readSheet($info);
                if ($wantAttachments) {
                    $result[$info['name']]['attachments'] = $reader->sheetAttachments($info, $attachOptions);
                }
            }

            $reader->evaluateWorkbookFormulas($result);

            return $result;
        } finally {
            $reader->close();
        }
    }

    /**
     * 一行式读取指定工作表的二维行数据（简洁接口）
     *
     * @param  string  $filePath  表格文件路径
     * @param  int|string  $sheet  工作表序号或名称，默认第一张
     * @param  array<string,mixed>  $options  读取选项，同 read()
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
        $data = self::read($filePath, $options);
        // read() 以工作表名键控结果；数字序号须先映射为表名，否则默认 0 会恒返回空数组
        if (is_int($sheet)) {
            $sheetNames = array_keys($data);
            $sheet = $sheetNames[$sheet] ?? $sheet;
        }

        return $data[$sheet]['rows'] ?? [];
    }

    /**
     * 一行式读取工作表名称列表（简洁接口）
     *
     * @param  string  $filePath  表格文件路径
     * @param  array<string,mixed>  $options  读取选项，同 read()
     * @return array<int,string>
     */
    public static function sheetNames(string $filePath, array $options = []): array
    {
        return array_keys(self::read($filePath, $options));
    }

    /**
     * 打开表格文件并解析工作簿骨架
     *
     * @param  string  $filePath  表格文件路径（.xlsx / .xlsm）
     * @return $this
     */
    public function load(string $filePath): static
    {
        $this->close();

        // PHP 8.6 起 is_file()/is_readable() 遇 NUL 字节抛 ValueError，前置校验保证跨版本一致
        if (str_contains($filePath, "\0")) {
            throw new InvalidArgumentException('表格文件路径包含非法的 NUL 字节');
        }
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new InvalidArgumentException("表格文件不存在或不可读：{$filePath}");
        }

        // 安全校验：文件大小、ZIP 炸弹、恶意路径、宏、外部链接等
        $zip = $this->security->open($filePath);
        $this->security->reset();

        if ($zip->locateName('xl/workbook.xml') === false) {
            $zip->close();
            throw new InvalidFormatException("不支持的表格格式，仅支持 WPS / Microsoft Office 的 .xlsx / .xlsm 文件：{$filePath}");
        }

        $this->zip = $zip;
        $this->filePath = $filePath;
        $this->sharedStrings = [];
        $this->styleIsDate = [];
        $this->sheets = [];
        $this->workbookRels = [];
        $this->wpsImageMap = null;
        $this->richValueImageMap = null;
        $this->imageCache = [];
        $this->definedNamesCache = null;
        $this->workbookPropertiesCache = null;

        try {
            $this->parseWorkbook();
            $this->parseSharedStrings();
            $this->parseStyles();
        } catch (Throwable $exception) {
            // 解析失败时立即释放压缩包句柄，避免实例复用期间残留文件描述符
            $this->close();
            throw $exception;
        }

        return $this;
    }

    /**
     * 关闭当前打开的压缩包
     */
    public function close(): void
    {
        if ($this->zip instanceof ZipArchive) {
            $this->zip->close();
            $this->zip = null;
        }
    }

    /**
     * 设置自定义安全校验器
     *
     * @param  Security  $security  安全校验器实例
     * @return $this
     */
    public function setSecurity(Security $security): static
    {
        $this->security = $security;

        return $this;
    }

    /**
     * 安全读取包内条目；不存在或超限时返回 false，兼容原有判空逻辑
     *
     * @param  string  $name  名称
     * @return string|false string|false 类型结果
     */
    private function readEntry(string $name): string|false
    {
        $data = $this->security->readOrNull($this->zip, $name);

        return $data === null ? false : $data;
    }

    /**
     * 设置图片保存目录（传入空字符串表示仅返回图片数据、不落盘）
     *
     * @param  string  $path  文件路径
     * @return $this
     */
    public function setImageSavePath(string $path): static
    {
        $this->imageSavePath = $path;

        return $this;
    }

    /**
     * 设置自定义图片命名回调
     *
     * 回调签名：function (string $sheet, int $row, int $col, string $colLetter, string $extension, array $info): string
     * 其中 row / col 为 Excel 中显示的 1 起始行列号。
     *
     * @param  ?Closure  $namer  参数 namer
     * @return $this
     */
    public function setImageNamer(?Closure $namer): static
    {
        $this->imageNamer = $namer;

        return $this;
    }

    /**
     * 设置日期时间输出格式
     *
     * @param  string  $format  页码格式
     * @return $this
     */
    public function setDateFormat(string $format): static
    {
        $this->dateFormat = $format;

        return $this;
    }

    /**
     * 设置超长数字 / 超精度数值是否保留原始精确字符串（默认 true）
     *
     * @param  bool  $preserve  保留精确字符串为 true，超界降级为 float 为 false
     * @return $this
     */
    public function setPreserveOversizedNumbers(bool $preserve): static
    {
        $this->preserveOversizedNumbers = $preserve;

        return $this;
    }

    /**
     * 设置是否按 Excel 15 位有效数字归一化导入的浮点尾差（默认 false）
     *
     * @param  bool  $normalize  归一化浮点尾差为 true，保留完整二进制往返精度为 false
     * @return $this
     */
    public function setNormalizeFloat(bool $normalize): static
    {
        $this->normalizeFloat = $normalize;

        return $this;
    }

    /**
     * 设置是否用图片保存路径替换单元格中的 DISPIMG 公式
     *
     * @param  bool  $replace  参数 replace
     * @return $this
     */
    public function setReplaceImageValue(bool $replace): static
    {
        $this->replaceImageValue = $replace;

        return $this;
    }

    /**
     * 设置是否在图片信息中返回原始二进制数据
     *
     * @param  bool  $include  参数 include
     * @return $this
     */
    public function setIncludeImageData(bool $include): static
    {
        $this->includeImageData = $include;

        return $this;
    }

    /**
     * 设置是否返回单元格样式明细（bold/color/fill/format/align 等）
     *
     * @param  bool  $include  参数 include
     * @return $this
     */
    public function setIncludeStyles(bool $include): static
    {
        $this->includeStyles = $include;

        return $this;
    }

    /**
     * 设置单表行列上限、单元格数上限与二维网格元素数上限
     *
     * 用于阻止恶意构造的超大/稀疏单元格坐标撑爆二维结果数组。传入 0 表示忽略该项设置。
     * 三者职责不同：maxRows/maxColumns 约束单个坐标，maxCells 约束实际单元格总数，
     * maxGridCells 约束「最大行 × 最大列」的密集网格规模（对稀疏远坐标文件尤为关键）。
     *
     * @param  int  $maxRows  最大行数
     * @param  int  $maxColumns  参数 maxColumns
     * @param  int  $maxCells  最大单元格数；默认 0
     * @param  int  $maxGridCells  参数 maxGridCells；默认 0
     * @return $this
     */
    public function setLimits(int $maxRows, int $maxColumns, int $maxCells = 0, int $maxGridCells = 0): static
    {
        if ($maxRows > 0) {
            $this->maxRows = $maxRows;
        }
        if ($maxColumns > 0) {
            $this->maxColumns = $maxColumns;
        }
        if ($maxCells > 0) {
            $this->maxCells = $maxCells;
        }
        if ($maxGridCells > 0) {
            $this->maxGridCells = $maxGridCells;
        }

        return $this;
    }

    /**
     * 设置是否返回公式详情映射（formula_cells，含共享公式展开）
     *
     * @param  bool  $include  参数 include
     * @return $this
     */
    public function setIncludeFormulas(bool $include): static
    {
        $this->includeFormulas = $include;

        return $this;
    }

    /**
     * 设置是否对缺少缓存值的公式自动求值（默认 true）。
     *
     * @param  bool  $enabled  是否启用
     * @return $this
     */
    public function setEvaluateFormulas(bool $enabled): static
    {
        $this->evaluateFormulas = $enabled;

        return $this;
    }

    /**
     * 设置是否把 = 开头的纯文本单元格也作为公式求值（默认 false，防公式注入）。
     *
     * @param  bool  $enabled  是否启用
     * @return $this
     */
    public function setEvaluateTextFormulas(bool $enabled): static
    {
        $this->evaluateTextFormulas = $enabled;

        return $this;
    }

    /**
     * 设置行范围过滤（1 起始闭区间，如 setRowRange(1, 100)）
     *
     * @param  int  $startRow  参数 startRow
     * @param  int  $endRow  参数 endRow
     * @return $this
     */
    public function setRowRange(int $startRow, int $endRow): static
    {
        $this->rowRange = [max(0, $startRow - 1), max(0, $endRow - 1)];

        return $this;
    }

    /**
     * 设置列范围过滤（支持列字母或 0 起始索引，如 setColumnRange('A', 'C')）
     *
     * @param  int|string  $startColumn  参数 startColumn
     * @param  int|string  $endColumn  参数 endColumn
     * @return $this
     */
    public function setColumnRange(int|string $startColumn, int|string $endColumn): static
    {
        $startIndex = is_string($startColumn) ? Cell::columnToIndex($startColumn) : $startColumn;
        $endIndex = is_string($endColumn) ? Cell::columnToIndex($endColumn) : $endColumn;
        if ($startIndex < 0 || $endIndex < $startIndex) {
            throw new InvalidArgumentException('非法的列范围');
        }
        $this->columnRange = [$startIndex, $endIndex];

        return $this;
    }

    /**
     * 设置单表最大读取行数（0 表示不限制）
     *
     * @param  int  $maxRows  最大行数
     * @return $this
     */
    public function setMaxReadRows(int $maxRows): static
    {
        $this->maxReadRows = max(0, $maxRows);

        return $this;
    }

    /**
     * 解析并应用 row_range 选项（1 起始 '1:100' 或 [1,100]）
     *
     * @param  mixed  $range  区域引用（如 A1:C3）
     */
    private function setRowRangeOption(mixed $range): void
    {
        if (is_array($range) && count($range) === 2) {
            $this->setRowRange((int) $range[0], (int) $range[1]);

            return;
        }
        $bounds = is_string($range) ? Cell::parseRowRange($range) : null;
        if ($bounds === null) {
            throw new InvalidArgumentException('非法的 row_range 选项，应使用 "1:100" 或 [1, 100]');
        }
        $this->rowRange = $bounds;
    }

    /**
     * 解析并应用 column_range 选项（'A:C' 或 [0,2]）
     *
     * @param  mixed  $range  区域引用（如 A1:C3）
     */
    private function setColumnRangeOption(mixed $range): void
    {
        if (is_array($range) && count($range) === 2) {
            $start = is_string($range[0]) ? Cell::columnToIndex($range[0]) : (int) $range[0];
            $end = is_string($range[1]) ? Cell::columnToIndex($range[1]) : (int) $range[1];
            if ($start < 0 || $end < $start) {
                throw new InvalidArgumentException('非法的 column_range 选项');
            }
            $this->columnRange = [$start, $end];

            return;
        }
        $bounds = is_string($range) ? Cell::parseColumnRange($range) : null;
        if ($bounds === null) {
            throw new InvalidArgumentException('非法的 column_range 选项，应使用 "A:C" 或 [0, 2]');
        }
        $this->columnRange = $bounds;
    }

    /**
     * 流式逐行迭代工作表（低内存，适合超大表格）
     *
     * 通过 zip:// 流直接交给 XMLReader 解析，不把整个 sheet XML 装入内存；
     * 内存占用约为单行数据规模，不同于 read() 的一次性 DOM 全量加载。
     *
     * 可覆盖选项：row_range / column_range / max_read_rows / with_meta / formulas
     *
     * @param  int|string  $sheet  工作表序号（0 起始）或名称
     * @param  array<string,mixed>  $options  本次迭代选项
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
     * @return Generator<int,array<int,mixed>|array{row:int,cells:array<int,mixed>,formulas:array<string,string>}>
     */
    public function iterate(int|string $sheet = 0, array $options = []): Generator
    {
        $this->assertOpened();
        $sheetInfo = $this->resolveSheet($sheet);
        if ($sheetInfo['target'] === '') {
            throw new InvalidFormatException("工作表「{$sheetInfo['name']}」缺少对应的 XML 路径");
        }

        $rowRange = isset($options['row_range']) ? $this->parseIterationOption($options['row_range'], 'row') : $this->rowRange;
        $columnRange = isset($options['column_range']) ? $this->parseIterationOption($options['column_range'], 'column') : $this->columnRange;
        $maxReadRows = max(0, (int) ($options['max_read_rows'] ?? $this->maxReadRows));
        $withMeta = (bool) ($options['with_meta'] ?? false);
        $includeFormulas = (bool) ($options['formulas'] ?? $this->includeFormulas);

        $reader = $this->openSheetStream($sheetInfo['target']);
        $sharedFormulas = [];
        $yieldedRows = 0;
        $fallbackRowNumber = 0;
        $currentRowNumber = 0;
        $skipCurrentRow = false;
        $rowCells = [];
        $rowFormulas = [];
        // 流式读取默认不额外求值（避免跨行前向引用缺失）；显式开启时按已流经的数据增量计算
        $evalStream = (bool) ($options['evaluate_formulas'] ?? false);
        $streamEngine = $evalStream ? new Formula([$sheetInfo['name'] => []]) : null;

        try {
            while ($reader->read()) {
                // 与 Security::parseXml 一致，显式拒绝 DTD / 实体声明
                if ($reader->nodeType === XMLReader::DOC_TYPE || $reader->nodeType === XMLReader::ENTITY_REF) {
                    throw new SecurityViolationException('工作表 XML 包含禁止的 DOCTYPE / ENTITY 声明');
                }
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row' && ! $skipCurrentRow) {
                        if ($streamEngine !== null && $rowFormulas !== []) {
                            $this->evaluateStreamRow($streamEngine, $sheetInfo['name'], $currentRowNumber, $rowCells, $rowFormulas);
                        }
                        $cells = $this->normalizeStreamRow($rowCells, $columnRange, (int) ($options['max_grid_cells'] ?? $this->maxGridCells), $sheetInfo['name']);
                        if ($withMeta) {
                            yield [
                                'row' => $currentRowNumber,
                                'cells' => $cells,
                                'formulas' => $includeFormulas ? $rowFormulas : [],
                            ];
                        } else {
                            yield $cells;
                        }
                        $yieldedRows++;
                        if ($maxReadRows > 0 && $yieldedRows >= $maxReadRows) {
                            break;
                        }
                    }
                    continue;
                }

                if ($reader->localName === 'row') {
                    $rawRow = $reader->getAttribute('r');
                    $fallbackRowNumber++;
                    $currentRowNumber = ($rawRow !== null && $rawRow !== '' && ctype_digit($rawRow))
                        ? (int) $rawRow - 1 : $fallbackRowNumber - 1;
                    $rowCells = [];
                    $rowFormulas = [];
                    $skipCurrentRow = ($rowRange !== null && ($currentRowNumber < $rowRange[0] || $currentRowNumber > $rowRange[1]))
                        || ($maxReadRows > 0 && $yieldedRows >= $maxReadRows);
                    continue;
                }

                if ($reader->localName !== 'c' || $skipCurrentRow) {
                    continue;
                }

                $expanded = $reader->expand();
                if (! $expanded instanceof DOMElement) {
                    continue;
                }
                $cellData = $this->parseCell($expanded);
                // 流式路径同样过危险公式闸门（与 readSheet 一致）
                if ($cellData['formula'] !== null && $cellData['formula'] !== '') {
                    $this->security->checkFormula($cellData['formula'], $cellData['ref']);
                }
                $columnIndex = $cellData['col'];
                if ($columnRange !== null && ($columnIndex < $columnRange[0] || $columnIndex > $columnRange[1])) {
                    continue;
                }
                $rowCells[$columnIndex] = $cellData['value'];

                if ($includeFormulas || $evalStream) {
                    $formulaNode = self::firstChildElement($expanded, 'f');
                    $formulaType = $formulaNode?->getAttribute('t') ?? '';
                    $formulaText = $formulaNode?->textContent ?? '';
                    $sharedIndex = $formulaNode?->getAttribute('si');
                    if ($formulaType === 'shared' && $sharedIndex !== null && $sharedIndex !== '') {
                        if ($formulaText !== '') {
                            $sharedFormulas[$sharedIndex] = [
                                'formula' => $formulaText,
                                'row' => $cellData['row'],
                                'col' => $columnIndex,
                            ];
                        } elseif (isset($sharedFormulas[$sharedIndex])) {
                            $base = $sharedFormulas[$sharedIndex];
                            $formulaText = $this->shiftFormulaReferences(
                                $base['formula'],
                                $base['row'],
                                $base['col'],
                                $cellData['row'],
                                $columnIndex
                            );
                        }
                    }
                    if ($formulaText !== '') {
                        $rowFormulas[$cellData['ref']] = $formulaText;
                    }
                }
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * 只读取工作簿与工作表元信息（不解析单元格正文，适合大文件预览）
     *
     * @param  int|string|null  $sheet  指定工作表，null 表示全部工作表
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
    public function meta(int|string|null $sheet = null): array
    {
        $this->assertOpened();
        $sheetList = $sheet === null
            ? $this->sheets
: [$this->resolveSheet($sheet)];
        $items = [];
        foreach ($sheetList as $position => $sheetInfo) {
            $index = is_int($position) && isset($this->sheets[$position]) ? $position : (int) $sheetInfo['index'];
            $items[] = $this->readSheetHeaderMeta($sheetInfo, $index);
        }

        return [
            'format' => 'xlsx',
            'sheet_count' => $this->sheetCount(),
            'sheets' => $items,
            'defined_names' => $this->readDefinedNames(),
            'properties' => $this->readWorkbookProperties(),
        ];
    }

    /**
     * 静态快捷方式：只读取元信息
     *
     * @param  string  $filePath  文件路径
     * @param  int|string|null  $sheet  工作表索引或名称；默认 null
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * @return array 关联数组结果
     */
    public static function metaFile(string $filePath, int|string|null $sheet = null, array $options = []): array
    {
        $securityOption = $options['security'] ?? null;
        $security = $securityOption instanceof Security
            ? $securityOption
: new Security(is_array($securityOption) ? $securityOption : []);
        $reader = new static($filePath, $security);
        try {
            return $reader->meta($sheet);
        } finally {
            $reader->close();
        }
    }

    /**
     * 将迭代选项（行/列范围）规范化为 0 起始闭区间
     *
     * @param  mixed  $range  区域引用（如 A1:C3）
     * @param  string  $kind  参数 kind
     * @return array{0:int,1:int}
     */
    private function parseIterationOption(mixed $range, string $kind): array
    {
        if ($kind === 'row') {
            if (is_array($range) && count($range) === 2) {
                return [max(0, (int) $range[0] - 1), max(0, (int) $range[1] - 1)];
            }
            $bounds = is_string($range) ? Cell::parseRowRange($range) : null;
            if ($bounds === null) {
                throw new InvalidArgumentException('非法的 row_range 选项');
            }

            return $bounds;
        }
        if (is_array($range) && count($range) === 2) {
            $start = is_string($range[0]) ? Cell::columnToIndex($range[0]) : (int) $range[0];
            $end = is_string($range[1]) ? Cell::columnToIndex($range[1]) : (int) $range[1];
            if ($start < 0 || $end < $start) {
                throw new InvalidArgumentException('非法的 column_range 选项');
            }

            return [$start, $end];
        }
        $bounds = is_string($range) ? Cell::parseColumnRange($range) : null;
        if ($bounds === null) {
            throw new InvalidArgumentException('非法的 column_range 选项');
        }

        return $bounds;
    }

    /**
     * 打开工作表 XML 的流式读取器（优先 zip:// 零拷贝流式，路径含 # 时退化为安全字符串读取）
     *
     * @param  string  $target  目标文件路径
     * @return XMLReader XMLReader 类型结果
     */
    private function openSheetStream(string $target): XMLReader
    {
        $reader = new XMLReader;
        $zipPath = $this->filePath;
        if (! str_contains($zipPath, '#') && ! str_contains($target, '#')) {
            $uri = 'zip://'.$zipPath.'#'.ltrim($target, '/');
            $opened = @$reader->open($uri, null, LIBXML_NONET);
            if ($opened === true) {
                return $reader;
            }
        }
        $xml = $this->readEntry($target);
        if ($xml === false || $reader->XML($xml, null, LIBXML_NONET) !== true) {
            throw new InvalidFormatException("无法流式读取工作表 XML：{$target}");
        }

        return $reader;
    }

    /**
     * 规整流式迭代的单行单元格索引
     *
     * @param  array<int,mixed>  $rowCells
     * @param  ?array  $columnRange  参数 columnRange
     * @param  int  $maxGridCells  参数 maxGridCells
     * @param  string  $sheetName  工作表名称
     * @return array<int,mixed>
     */
    private function normalizeStreamRow(array $rowCells, ?array $columnRange, int $maxGridCells, string $sheetName): array
    {
        if ($rowCells === []) {
            return $columnRange !== null ? array_fill($columnRange[0], $columnRange[1] - $columnRange[0] + 1, null) : [];
        }
        $minCol = $columnRange !== null ? $columnRange[0] : min(array_keys($rowCells));
        $maxCol = $columnRange !== null ? $columnRange[1] : max(array_keys($rowCells));
        $width = $maxCol - $minCol + 1;
        if ($maxGridCells > 0 && $width > $maxGridCells) {
            throw new LimitExceededException("工作表「{$sheetName}」单行宽度超过网格上限（{$maxGridCells}）");
        }
        $result = [];
        for ($columnIndex = $minCol; $columnIndex <= $maxCol; $columnIndex++) {
            $result[$columnIndex] = $rowCells[$columnIndex] ?? null;
        }

        return $result;
    }

    /**
     * 按行列偏移平移共享公式中的相对引用（保留 $ 绝对引用与带引号工作表名）
     */
    private function shiftFormulaReferences(
        string $formula,
        int $baseRow,
        int $baseCol,
        int $targetRow,
        int $targetCol
    ): string {
        $rowDelta = $targetRow - $baseRow;
        $colDelta = $targetCol - $baseCol;
        if ($rowDelta === 0 && $colDelta === 0) {
            return $formula;
        }
        $pattern = "/('[^']*')|((?:'[^']+'|[A-Za-z0-9_.]+)!)?(\\\$?)([A-Za-z]{1,3})(\\\$?)([1-9]\\d{0,6})/";

        return preg_replace_callback($pattern, static function (array $matches) use ($rowDelta, $colDelta): string {
            if ($matches[1] !== '') {
                return $matches[1];
            }
            $sheetPrefix = $matches[2] ?? '';
            $absCol = $matches[3];
            $colLetters = strtoupper($matches[4]);
            $absRow = $matches[5];
            $rowNumber = (int) $matches[6];
            $colNumber = Cell::columnToIndex($colLetters);
            if ($colNumber < 0) {
                return $matches[0];
            }
            $newCol = $absCol === '$' ? $colNumber : $colNumber + $colDelta;
            $newRow = $absRow === '$' ? $rowNumber : $rowNumber + $rowDelta;
            if ($newCol < 0 || $newCol >= Cell::MAX_COLUMNS || $newRow < 1 || $newRow > Cell::MAX_ROWS) {
                return $matches[0];
            }

            return $sheetPrefix.$absCol.Cell::indexToColumn($newCol).$absRow.$newRow;
        }, $formula) ?? $formula;
    }

    /**
     * 流式读取工作表头部元信息（遇到 sheetData 即停止，不加载单元格正文）
     *
     * @param  array{name:string,sheetId:int,rId:string,target:string}  $sheetInfo
     * @param  int  $sheetIndex  工作表索引
     * @return array<string,mixed>
     */
    private function readSheetHeaderMeta(array $sheetInfo, int $sheetIndex): array
    {
        $meta = [
            'name' => $sheetInfo['name'],
            'index' => $sheetIndex,
            'sheet_id' => $sheetInfo['sheetId'],
            'target' => $sheetInfo['target'],
            'state' => $sheetInfo['state'] ?? 'visible',
            'dimension' => null,
            'merges' => [],
            'autofilter' => null,
            'freeze_panes' => null,
            'tab_color' => null,
            'protected' => false,
            'page_orientation' => null,
            'fit_to_width' => null,
            'fit_to_height' => null,
            'paper_size' => null,
            'header_footer' => null,
            'hidden_rows' => [],
            'hidden_cols' => [],
            'print_titles' => null,
            'print_area' => null,
            'tables' => [],
        ];
        $reader = $this->openSheetStream($sheetInfo['target']);
        $freezeRow = 0;
        $freezeCol = 0;
        $topLeftCell = null;
        $activePane = null;
        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE || $reader->nodeType === XMLReader::ENTITY_REF) {
                    throw new SecurityViolationException('工作表 XML 包含禁止的 DOCTYPE / ENTITY 声明');
                }
                // 跳过 sheetData 的全部单元格子树，直接定位到其后的兄弟节点，
                // 从而以 O(1) 内存读取 mergeCells / autoFilter / pageSetup / headerFooter / tableParts
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'sheetData') {
                    if (! $reader->next()) {
                        break;
                    }
                }
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                switch ($reader->localName) {
                    case 'sheetData':
                        break;
                    case 'dimension':
                        $meta['dimension'] = $reader->getAttribute('ref') ?: null;
                        break;
                    case 'tabColor':
                        $meta['tab_color'] = $reader->getAttribute('rgb') ?: $reader->getAttribute('theme');
                        break;
                    case 'sheetProtection':
                        $meta['protected'] = $reader->getAttribute('sheet') !== '0';
                        break;
                    case 'pane':
                        $freezeRow = (int) $reader->getAttribute('ySplit');
                        $freezeCol = (int) $reader->getAttribute('xSplit');
                        $topLeftCell = $reader->getAttribute('topLeftCell') ?: null;
                        $activePane = $reader->getAttribute('activePane') ?: null;
                        break;
                    case 'selection':
                        if ($activePane === null || $reader->getAttribute('pane') === $activePane) {
                            if ($freezeCol > 0 || $freezeRow > 0) {
                                $meta['freeze_panes'] = Cell::indexToColumn($freezeCol).($freezeRow + 1);
                            }
                        }
                        break;
                    case 'mergeCell':
                        $meta['merges'][] = $reader->getAttribute('ref');
                        break;
                    case 'autoFilter':
                        $meta['autofilter'] = $reader->getAttribute('ref') ?: null;
                        break;
                    case 'pageSetup':
                        $meta['page_orientation'] = $reader->getAttribute('orientation') ?: null;
                        $fitWidthAttr = $reader->getAttribute('fitToWidth');
                        $fitHeightAttr = $reader->getAttribute('fitToHeight');
                        $paperSizeAttr = $reader->getAttribute('paperSize');
                        $meta['fit_to_width'] = ($fitWidthAttr !== null && $fitWidthAttr !== '') ? (int) $fitWidthAttr : null;
                        $meta['fit_to_height'] = ($fitHeightAttr !== null && $fitHeightAttr !== '') ? (int) $fitHeightAttr : null;
                        $meta['paper_size'] = ($paperSizeAttr !== null && $paperSizeAttr !== '') ? (int) $paperSizeAttr : null;
                        break;
                    case 'oddHeader':
                    case 'oddFooter':
                    case 'evenHeader':
                    case 'evenFooter':
                    case 'firstHeader':
                    case 'firstFooter':
                        $meta['header_footer'][$reader->localName] = $reader->readString();
                        break;
                    case 'tablePart':
                        $meta['tables'][] = $reader->getAttribute('r:id');
                        break;
                }
            }
        } finally {
            $reader->close();
        }
        if ($meta['freeze_panes'] === null && ($freezeCol > 0 || $freezeRow > 0)) {
            $meta['freeze_panes'] = $topLeftCell ?? (Cell::indexToColumn($freezeCol).($freezeRow + 1));
        }

        return $meta;
    }

    /**
     * 读取工作簿定义名称（含打印标题/打印区域等内置名称）
     *
     * @return array<int,array{name:string,value:string,local_sheet_id:?int}>
     */
    private function readDefinedNames(): array
    {
        if ($this->definedNamesCache !== null) {
            return $this->definedNamesCache;
        }
        $this->definedNamesCache = [];
        $xml = $this->readEntry('xl/workbook.xml');
        if ($xml === false) {
            return $this->definedNamesCache;
        }
        $dom = $this->loadXmlDom($xml);
        if ($dom === null) {
            return $this->definedNamesCache;
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('m', self::NS_MAIN);
        foreach ($xpath->query('//m:definedNames/m:definedName') as $node) {
            $this->definedNamesCache[] = [
                'name' => $node->getAttribute('name'),
                'value' => $node->textContent,
                'local_sheet_id' => $node->hasAttribute('localSheetId') ? (int) $node->getAttribute('localSheetId') : null,
            ];
        }

        return $this->definedNamesCache;
    }

    /**
     * 读取工作簿文档属性（docProps/core.xml）
     *
     * @return array<string,string|null>
     */
    private function readWorkbookProperties(): array
    {
        if ($this->workbookPropertiesCache !== null) {
            return $this->workbookPropertiesCache;
        }
        $this->workbookPropertiesCache = [];
        $xml = $this->readEntry('docProps/core.xml');
        if ($xml === false) {
            return $this->workbookPropertiesCache;
        }
        $dom = $this->loadXmlDom($xml);
        if ($dom === null) {
            return $this->workbookPropertiesCache;
        }
        foreach ($dom->documentElement?->childNodes ?? [] as $child) {
            if ($child instanceof DOMElement) {
                $this->workbookPropertiesCache[$child->localName] = $child->textContent;
            }
        }

        return $this->workbookPropertiesCache;
    }

    /**
     * 获取所有工作表名称
     *
     * @return array<int,string>
     */
    public function getSheetNames(): array
    {
        $this->assertOpened();

        return array_column($this->sheets, 'name');
    }

    /**
     * 获取工作表数量
     *
     * @return int 整数结果（字节数/索引/数量）
     */
    public function sheetCount(): int
    {
        $this->assertOpened();

        return count($this->sheets);
    }

    /**
     * 读取单个工作表
     *
     * 返回结构：
     * ```php
     * [
     *     'name'   => 'Sheet1',
     *     'index'  => 0,
     *     'rows'   => [ ['标题', 12, ...], ... ],  // 0 起始二维索引，空位补 null
     *     'images' => [ ['cell'=>'G4','row'=>4,'col'=>7,'path'=>'/...','data'=>'...'], ... ],
     *     'merges' => ['A1:D1', ...],
     *     'max_row' => 10,
     *     'max_col' => 4,
     * ]
     * ```
     *
     * @param  int|string  $sheet  工作表序号（0 起始）或工作表名称，默认第一个
     * @return array<string,mixed>
     */
    public function getSheetData(int|string $sheet = 0): array
    {
        $this->assertOpened();

        $info = $this->resolveSheet($sheet);

        return $this->readSheet($info);
    }

    /**
     * 读取全部工作表
     *
     * @return array<string,array<string,mixed>> 以工作表名为键
     */
    public function getData(): array
    {
        $this->assertOpened();

        $result = [];
        foreach ($this->sheets as $info) {
            $result[$info['name']] = $this->readSheet($info);
        }
        $this->evaluateWorkbookFormulas($result);

        return $result;
    }

    /**
     * 工作簿级公式求值补全：修复缺失/空缓存值、公式表达式泄漏，并支持跨工作表引用。
     *
     * 策略：
     *  1. 保留 Excel/WPS 文件中已有的有效缓存值（它们是权威结果，且兼容本引擎未实现的函数）。
     *  2. 缓存值为空或本身就是公式表达式字符串时，用 Formula 引擎依据全工作簿数据求值替换。
     *  3. 可选 evaluate_text_formulas=true 时，对 = 开头的纯文本单元格求值替换（默认关闭防注入）。
     *
     * @param  array<string,array<string,mixed>>  $sheets  以工作表名为键的解析结果（引用修改）
     */
    public function evaluateWorkbookFormulas(array &$sheets): void
    {
        if (! $this->evaluateFormulas && ! $this->evaluateTextFormulas) {
            return;
        }
        $rawRows = [];
        $formulaMap = [];
        foreach ($sheets as $name => $sheet) {
            $rawRows[(string) $name] = is_array($sheet['rows'] ?? null) ? $sheet['rows'] : [];
            $formulaMap[(string) $name] = is_array($sheet['formulas'] ?? null) ? $sheet['formulas'] : [];
            if ($formulaMap[(string) $name] === []) {
                unset($formulaMap[(string) $name]);
            }
        }
        if ($formulaMap === [] && ! $this->evaluateTextFormulas) {
            return;
        }
        $engine = new Formula($rawRows, $formulaMap);
        // 注入工作簿定义名称，使导入文件中的 =税率*C2 / =SUM(收入区域) 等公式也能正确补全缓存值
        $defined = [];
        foreach ($this->readDefinedNames() as $definedName) {
            if (! str_starts_with($definedName['name'], '_xlnm.')) {
                $defined[$definedName['name']] = $definedName['value'];
            }
        }
        if ($defined !== []) {
            $engine->setDefinedNames($defined);
        }
        // 先登记全部有效缓存值，使依赖链能利用文件中已有的权威结果（含引擎未实现的函数）
        foreach ($sheets as $name => $sheet) {
            foreach ($formulaMap[(string) $name] ?? [] as $ref => $formulaText) {
                [$row, $col] = Formula::coordToIndex((string) $ref);
                if ($row < 0 || $col < 0) {
                    continue;
                }
                $cached = $sheet['rows'][$row][$col] ?? null;
                if (! $this->isLeakedFormulaCache($cached, (string) $formulaText)) {
                    $engine->setValue((string) $name, (string) $ref, $cached);
                }
            }
        }
        // 对需要补全的公式单元格写回计算结果
        foreach ($sheets as $name => $sheet) {
            foreach ($formulaMap[(string) $name] ?? [] as $ref => $formulaText) {
                if (preg_match(Formula::SPECIAL_FORMULA_PATTERN, (string) $formulaText) === 1) {
                    continue;
                }
                [$row, $col] = Formula::coordToIndex((string) $ref);
                if ($row < 0 || $col < 0) {
                    continue;
                }
                $cached = $sheet['rows'][$row][$col] ?? null;
                if (! $this->isLeakedFormulaCache($cached, (string) $formulaText)) {
                    continue;
                }
                $computed = $engine->value((string) $name, (string) $ref);
                if ($computed === null) {
                    continue;
                }
                $sheets[$name]['rows'][$row][$col] = $computed;
                if (isset($sheets[$name]['formula_cells'][$ref]) && is_array($sheets[$name]['formula_cells'][$ref])) {
                    $sheets[$name]['formula_cells'][$ref]['value'] = $computed;
                }
                $engine->setValue((string) $name, (string) $ref, $computed);
            }
        }
        // 可选：把以 = 开头的纯文本单元格按公式求值（仅对白名单安全函数生效）
        if ($this->evaluateTextFormulas) {
            foreach ($sheets as $name => $sheet) {
                foreach ($sheet['rows'] ?? [] as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    foreach ($row as $colIndex => $value) {
                        if (! is_string($value) || ! str_starts_with($value, '=')
                            || preg_match(Formula::SPECIAL_FORMULA_PATTERN, $value) === 1) {
                            continue;
                        }
                        $expression = substr($value, 1);
                        if (Security::formulaRisk($expression) !== null) {
                            continue;
                        }
                        $computed = $engine->evaluate($expression, (string) $name);
                        if ($computed !== null && ! Formula::isError($computed)) {
                            $sheets[$name]['rows'][$rowIndex][$colIndex] = $computed;
                        }
                    }
                }
            }
        }
    }

    /**
     * 流式读取时对当前行公式增量求值（仅依赖已流经的行/列）。
     *
     * @param  Formula  $engine  增量求值器
     * @param  string  $sheetName  工作表名
     * @param  int  $rowIndex  0 起始行号
     * @param  array<int,mixed>  $rowCells  当前行单元格（引用修改）
     * @param  array<string,string>  $rowFormulas  当前行公式映射
     */
    private function evaluateStreamRow(Formula $engine, string $sheetName, int $rowIndex, array &$rowCells, array $rowFormulas): void
    {
        foreach ($rowCells as $colIndex => $value) {
            $engine->setValue($sheetName, Cell::indexToColumn((int) $colIndex).($rowIndex + 1), $value);
        }
        foreach ($rowFormulas as $ref => $formulaText) {
            $engine->setFormula($sheetName, (string) $ref, (string) $formulaText);
            if (preg_match(Formula::SPECIAL_FORMULA_PATTERN, (string) $formulaText) === 1) {
                continue;
            }
            [$r, $c] = Formula::coordToIndex((string) $ref);
            if ($r < 0 || $c < 0) {
                continue;
            }
            if (! $this->isLeakedFormulaCache($rowCells[$c] ?? null, (string) $formulaText)) {
                $engine->setValue($sheetName, (string) $ref, $rowCells[$c]);
                continue;
            }
            $computed = $engine->value($sheetName, (string) $ref);
            if ($computed !== null) {
                $rowCells[$c] = $computed;
                $engine->setValue($sheetName, (string) $ref, $computed);
            }
        }
    }

    /**
     * 判断公式缓存值是否缺失或泄漏为公式表达式本身。
     *
     * @param  mixed  $cached  缓存值
     * @param  string  $formulaText  公式文本（不含 =）
     * @return bool 是否需要重新求值
     */
    private function isLeakedFormulaCache(mixed $cached, string $formulaText): bool
    {
        if ($cached === null || $cached === '') {
            return true;
        }
        if (! is_string($cached)) {
            return false;
        }
        $trimmed = ltrim(trim($cached), '=');

        return $trimmed !== '' && (strcasecmp($trimmed, $formulaText) === 0
            || str_starts_with($trimmed, 'DISPIMG(') || str_starts_with($trimmed, '_xlfn.DISPIMG('));
    }

    /**
     * 获取 WPS 图片 ID 到包内媒体路径的映射（调试/高级用法）
     *
     * @return array<string,string>
     */
    public function getWpsImageMap(): array
    {
        $this->assertOpened();

        return $this->readWpsCellImages();
    }

    /**
     * 只读静态分析当前工作簿的 VBA 宏信息（不执行宏）
     *
     * @param  bool  $includeSource  是否返回模块源码
     * @return array<string,mixed> 宏分析报告
     */
    public function macroInfo(bool $includeSource = false): array
    {
        $this->assertOpened();

        return Macro::inspect($this->filePath, ['include_source' => $includeSource, 'security' => $this->security]);
    }

    /* ------------------------------------------------------------------------
     * 工作簿骨架解析
     * ---------------------------------------------------------------------- */

    /**
     * 解析 workbook.xml 与 workbook.xml.rels，建立工作表清单
     */
    private function parseWorkbook(): void
    {
        $xml = $this->readEntry('xl/workbook.xml');
        if ($xml === false) {
            throw new InvalidFormatException('表格包中缺少 xl/workbook.xml');
        }
        $dom = $this->loadXmlDom($xml);
        if ($dom === null) {
            throw new InvalidFormatException('xl/workbook.xml 解析失败');
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('m', self::NS_MAIN);

        // 日期系统：默认 1900，显式声明 date1904="1" 时为 1904
        $workbookPr = $xpath->query('//*[local-name()="workbookPr"]')->item(0);
        if ($workbookPr instanceof DOMElement) {
            $this->date1904 = in_array($workbookPr->getAttribute('date1904'), ['1', 'true'], true);
        }

        $relsXml = $this->readEntry('xl/_rels/workbook.xml.rels');
        $this->workbookRels = $relsXml === false ? [] : $this->parseRels($relsXml);

        $sheetId = 0;
        foreach ($xpath->query('//m:sheets/m:sheet') as $sheetNode) {
            $name = $sheetNode->getAttribute('name');
            $rId = $sheetNode->getAttributeNS(self::NS_REL, 'id');
            if ($rId === '') {
                $rId = $sheetNode->getAttribute('r:id');
            }
            if ($name !== '' && in_array($name, array_column($this->sheets, 'name'), true)) {
                throw new InvalidFormatException("工作簿包含重复的工作表名称：{$name}");
            }
            $target = $this->workbookRels[$rId] ?? '';
            $target = $target !== '' ? $this->resolveTarget('xl', $target) : '';
            $this->sheets[] = [
                'name' => $name !== '' ? $name : 'Sheet'.($sheetId + 1),
                'index' => $sheetId,
                'sheetId' => (int) $sheetNode->getAttribute('sheetId'),
                'state' => $sheetNode->getAttribute('state') !== '' ? $sheetNode->getAttribute('state') : 'visible',
                'rId' => $rId,
                'target' => $target,
            ];
            $sheetId++;
        }

        if ($this->sheets === []) {
            throw new InvalidFormatException('表格中没有找到任何工作表');
        }
    }

    /**
     * 解析共享字符串表
     */
    private function parseSharedStrings(): void
    {
        $xml = $this->readEntry('xl/sharedStrings.xml');
        if ($xml === false) {
            return;
        }
        $dom = $this->loadXmlDom($xml);
        if ($dom === null) {
            return;
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('m', self::NS_MAIN);

        foreach ($xpath->query('//m:si') as $si) {
            $this->sharedStrings[] = $this->collectText($si);
        }
    }

    /**
     * 解析样式表，标记哪些样式索引代表日期/时间
     */
    private function parseStyles(): void
    {
        $xml = $this->readEntry('xl/styles.xml');
        if ($xml === false) {
            return;
        }
        $dom = $this->loadXmlDom($xml);
        if ($dom === null) {
            return;
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('m', self::NS_MAIN);

        // 自定义数字格式
        $customFormats = [];
        foreach ($xpath->query('//m:numFmts/m:numFmt') as $node) {
            $customFormats[(int) $node->getAttribute('numFmtId')] = $node->getAttribute('formatCode');
        }

        foreach ($xpath->query('//m:cellXfs/m:xf') as $index => $xf) {
            $numFmtId = (int) $xf->getAttribute('numFmtId');
            $isDate = $this->isDateFormatId($numFmtId);
            if (! $isDate && isset($customFormats[$numFmtId])) {
                $isDate = $this->isDateFormatCode($customFormats[$numFmtId]);
            }
            $this->styleIsDate[$index] = $isDate;
        }
    }

    /* ------------------------------------------------------------------------
     * 工作表读取
     * ---------------------------------------------------------------------- */

    /**
     * 读取指定工作表的数据、图片与合并单元格
     *
     * @param  array{name:string,sheetId:int,rId:string,target:string}  $sheetInfo
     * @return array<string,mixed>
     */
    private function readSheet(array $sheetInfo): array
    {
        if ($sheetInfo['target'] === '') {
            throw new InvalidFormatException("工作表「{$sheetInfo['name']}」缺少对应的 XML 路径");
        }
        $xml = $this->readEntry($sheetInfo['target']);
        if ($xml === false) {
            throw new InvalidFormatException("无法读取工作表「{$sheetInfo['name']}」的内容：{$sheetInfo['target']}");
        }
        $dom = $this->loadXmlDom($xml);
        if ($dom === null) {
            throw new InvalidFormatException("工作表「{$sheetInfo['name']}」的 XML 解析失败");
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('m', self::NS_MAIN);
        $xpath->registerNamespace('xdr', self::NS_XDR);
        $xpath->registerNamespace('a', self::NS_A);
        $xpath->registerNamespace('r', self::NS_REL);

        $rows = [];
        $dispImgCells = [];
        $vmCells = [];
        $formulas = [];
        $formulaCells = [];
        $sharedFormulas = [];
        $maxRow = 0;
        $maxCol = 0;
        $cellCount = 0;

        // 一次性取回全部单元格，避免「每个 row 一次 XPath 查询」的 O(n) 开销
        // （实测 2.2 万行文件该开销是主要耗时来源）。单元格仍按文档顺序处理，
        // 行列定位完全依赖单元格自身的 r 属性，行为与逐行遍历一致。
        foreach ($xpath->query('//m:sheetData/m:row/m:c') as $cellNode) {
            // 单元格总数上限：阻止海量单元格撑爆内存
            if ($this->maxCells > 0 && ++$cellCount > $this->maxCells) {
                throw new LimitExceededException("工作表「{$sheetInfo['name']}」单元格数量超过上限（{$this->maxCells}）");
            }
            $cell = $this->parseCell($cellNode);
            // 危险公式过闸：DDE / XLM 宏函数 / 命令管道特征默认整体拒绝（高危），
            // WEBSERVICE/FILTERXML/RTD 外带函数默认记录到 dangerous_formulas 供上层报告
            if ($cell['formula'] !== null && $cell['formula'] !== '') {
                $this->security->checkFormula($cell['formula'], $cell['ref']);
            }
            $rowIndex = $cell['row'];
            $colIndex = $cell['col'];
            // 行列范围过滤与最大读取行数限制（在写入结果数组前生效，真正降低内存占用）
            if ($this->rowRange !== null && ($rowIndex < $this->rowRange[0] || $rowIndex > $this->rowRange[1])) {
                continue;
            }
            if ($this->columnRange !== null && ($colIndex < $this->columnRange[0] || $colIndex > $this->columnRange[1])) {
                continue;
            }
            if ($this->maxReadRows > 0 && $rowIndex >= $this->maxReadRows) {
                break;
            }
            if (! isset($rows[$rowIndex])) {
                $rows[$rowIndex] = [];
            }
            $rows[$rowIndex][$colIndex] = $cell['value'];
            $maxRow = max($maxRow, $rowIndex);
            $maxCol = max($maxCol, $colIndex);

            // 共享公式无论是否输出公式映射都需展开，保证缓存值缺失时仍可正确求值
            $formulaNode = self::firstChildElement($cellNode, 'f');
            $formulaType = $formulaNode?->getAttribute('t') ?? '';
            $formulaText = $cell['formula'] ?? '';
            $sharedIndex = $formulaNode?->getAttribute('si');
            if ($formulaType === 'shared' && $sharedIndex !== null && $sharedIndex !== '') {
                if ($formulaText !== '') {
                    $sharedFormulas[$sharedIndex] = [
                        'formula' => $formulaText,
                        'row' => $rowIndex,
                        'col' => $colIndex,
                    ];
                } elseif (isset($sharedFormulas[$sharedIndex])) {
                    $base = $sharedFormulas[$sharedIndex];
                    $formulaText = $this->shiftFormulaReferences(
                        $base['formula'],
                        $base['row'],
                        $base['col'],
                        $rowIndex,
                        $colIndex
                    );
                }
            }
            if ($formulaText !== '') {
                $formulas[$cell['ref']] = $formulaText;
                if ($this->includeFormulas) {
                    $formulaCells[$cell['ref']] = ['formula' => $formulaText, 'value' => $cell['value']];
                }
            }

            if ($cell['disp_img_id'] !== null) {
                $dispImgCells[] = [
                    'ref' => $cell['ref'],
                    'row' => $rowIndex,
                    'col' => $colIndex,
                    'id' => $cell['disp_img_id'],
                ];
            }
            if ($cell['vm'] !== null) {
                $vmCells[] = [
                    'ref' => $cell['ref'],
                    'row' => $rowIndex,
                    'col' => $colIndex,
                    'vm' => $cell['vm'],
                ];
            }
        }

        // 网格面积上限：阻止「少量单元格但坐标极远」的稀疏文件撑爆密集二维数组。
        // 例：仅 A1 与 XFD500001 两个单元格，若直接规整将产生 500001×16384 个元素而 OOM。
        // 用 intdiv 比较，避免 (maxRow+1)*(maxCol+1) 先相乘导致整数溢出为 float。
        if ($this->maxGridCells > 0 && $maxCol >= 0) {
            $gridRows = $maxRow + 1;
            $gridCols = $maxCol + 1;
            $allowedRows = intdiv($this->maxGridCells, $gridCols);
            if ($gridRows > $allowedRows) {
                throw new LimitExceededException(
                    "工作表「{$sheetInfo['name']}」数据区域 {$gridRows} 行 × {$gridCols} 列 "
                    ."超过网格元素上限（{$this->maxGridCells}），疑似稀疏远坐标构造的恶意文件；"
                    ."如需读取此类文件请通过 max_grid_cells 调高上限"
                );
            }
        }

        // 规整为 0 起始的二维索引数组，空单元格补 null（保留原始列位置，不可压缩稀疏键）
        $normalized = [];
        for ($rowIndex = 0; $rowIndex <= $maxRow; $rowIndex++) {
            $row = $rows[$rowIndex] ?? [];
            $padded = [];
            for ($colIndex = 0; $colIndex <= $maxCol; $colIndex++) {
                $padded[$colIndex] = $row[$colIndex] ?? null;
            }
            $normalized[$rowIndex] = $padded;
        }

        // 合并单元格
        $merges = [];
        foreach ($xpath->query('//m:mergeCells/m:mergeCell') as $mergeNode) {
            $ref = $mergeNode->getAttribute('ref');
            if ($ref !== '') {
                $merges[] = $ref;
            }
        }

        // 图片：WPS 单元格内嵌图片
        $images = [];
        $wpsMap = $this->readWpsCellImages();
        foreach ($dispImgCells as $item) {
            if (! isset($wpsMap[$item['id']])) {
                continue;
            }
            $image = $this->buildImageInfo(
                $sheetInfo['name'],
                $item['row'] + 1,
                $item['col'] + 1,
                $wpsMap[$item['id']],
                'wps',
                $item['id'],
                $item['ref'],
                $normalized
            );
            if ($image !== []) {
                $images[] = $image;
            }
        }

        // 图片：标准 Office 浮动图片（drawing 锚点）
        foreach ($this->readDrawingImages($sheetInfo) as $item) {
            $image = $this->buildImageInfo(
                $sheetInfo['name'],
                $item['row'],
                $item['col'],
                $item['media'],
                'office',
                $item['name'],
                $item['ref'],
                $normalized
            );
            if ($image !== []) {
                $images[] = $image;
            }
        }

        // 图片：Microsoft 365「置于单元格中」富值图片（vm → metadata → richValueRel → media）
        $richMap = $this->readRichValueImages();
        foreach ($vmCells as $item) {
            if (! isset($richMap[$item['vm']])) {
                continue;
            }
            $image = $this->buildImageInfo(
                $sheetInfo['name'],
                $item['row'] + 1,
                $item['col'] + 1,
                $richMap[$item['vm']],
                'ms_richvalue',
                $item['ref'],
                $item['ref'],
                $normalized
            );
            if ($image !== []) {
                $images[] = $image;
            }
        }

        // 当前工作表在工作簿中的序号
        $sheetIndex = 0;
        foreach ($this->sheets as $position => $item) {
            if ($item['name'] === $sheetInfo['name']) {
                $sheetIndex = $position;
                break;
            }
        }

        $meta = $this->readSheetMeta($sheetInfo, $sheetIndex, $xpath);
        // 危险公式安全报告（reject 模式下高危已抛异常，此处仅含 medium 级）
        $dangerousFormulas = $this->security->dangerousFormulas();
        // 及时释放整表 DOM 树，避免多工作表连续读取时峰值内存叠加
        unset($xml, $dom, $xpath);

        return array_merge([
            'name' => $sheetInfo['name'],
            'index' => $sheetIndex,
            'target' => $sheetInfo['target'],
            'rows' => $normalized,
            'formulas' => $formulas,
            'formula_cells' => $formulaCells,
            'images' => $images,
            'merges' => $merges,
            'max_row' => $maxRow + 1,
            'max_col' => $maxCol + 1,
        ], $meta, $dangerousFormulas !== [] ? ['dangerous_formulas' => $dangerousFormulas] : []);
    }

    /**
     * 读取工作表高级特性元信息（样式、条件格式、数据验证、超链接、批注、打印设置等）
     *
     * @param  array{name:string,sheetId:int,rId:string,target:string}  $sheetInfo
     * @param  int  $sheetIndex  工作表索引
     * @param  DOMXPath  $xpath  参数 xpath
     * @return array<string,mixed>
     */
    private function readSheetMeta(array $sheetInfo, int $sheetIndex, DOMXPath $xpath): array
    {
        $meta = [
            'hyperlinks' => [],
            'comments' => [],
            'validations' => [],
            'conditional_formats' => [],
            'row_heights' => [],
            'col_widths' => [],
            'hidden_rows' => [],
            'hidden_cols' => [],
            'tab_color' => null,
            'protected' => false,
            'protection_password' => null,
            'print_titles' => null,
            'print_area' => null,
            'page_orientation' => null,
            'fit_to_width' => null,
            'fit_to_height' => null,
            'paper_size' => null,
            'autofilter' => null,
            'freeze_panes' => null,
            'header_footer' => [],
            'print_options' => [],
            'outline_rows' => [],
            'outline_cols' => [],
            'tables' => [],
            'cell_styles' => [],
        ];

        $tabColorNode = $xpath->query('//m:sheetPr/m:tabColor')->item(0);
        if ($tabColorNode instanceof DOMElement) {
            $meta['tab_color'] = $tabColorNode->getAttribute('rgb') ?: $tabColorNode->getAttribute('theme');
        }
        $protectionNode = $xpath->query('//m:sheetProtection')->item(0);
        if ($protectionNode instanceof DOMElement) {
            $meta['protected'] = $protectionNode->getAttribute('sheet') !== '0';
            $meta['protection_password'] = $protectionNode->getAttribute('password') ?: null;
        }
        $pageSetupNode = $xpath->query('//m:pageSetup')->item(0);
        if ($pageSetupNode instanceof DOMElement) {
            $meta['page_orientation'] = $pageSetupNode->getAttribute('orientation') ?: null;
            $meta['fit_to_width'] = $pageSetupNode->hasAttribute('fitToWidth')
                ? (int) $pageSetupNode->getAttribute('fitToWidth') : null;
            $meta['fit_to_height'] = $pageSetupNode->hasAttribute('fitToHeight')
                ? (int) $pageSetupNode->getAttribute('fitToHeight') : null;
            $meta['paper_size'] = $pageSetupNode->hasAttribute('paperSize')
                ? (int) $pageSetupNode->getAttribute('paperSize') : null;
        }
        $autoFilterNode = $xpath->query('//m:autoFilter')->item(0);
        if ($autoFilterNode instanceof DOMElement) {
            $meta['autofilter'] = $autoFilterNode->getAttribute('ref') ?: null;
        }
        $paneNode = $xpath->query('//m:sheetViews/m:sheetView/m:pane')->item(0);
        if ($paneNode instanceof DOMElement) {
            $freezeRow = (int) $paneNode->getAttribute('ySplit');
            $freezeCol = (int) $paneNode->getAttribute('xSplit');
            if ($freezeRow > 0 || $freezeCol > 0) {
                $meta['freeze_panes'] = $paneNode->getAttribute('topLeftCell')
                    ?: (self::indexToColLetter($freezeCol).($freezeRow + 1));
            }
        }
        $printOptionsNode = $xpath->query('//m:printOptions')->item(0);
        if ($printOptionsNode instanceof DOMElement) {
            foreach (['horizontalCentered', 'verticalCentered', 'gridLines', 'headings'] as $optionName) {
                if ($printOptionsNode->hasAttribute($optionName)) {
                    $meta['print_options'][$optionName] = $printOptionsNode->getAttribute($optionName) === '1';
                }
            }
        }
        foreach ($xpath->query('//m:headerFooter/*') as $hfNode) {
            if ($hfNode instanceof DOMElement) {
                $meta['header_footer'][$hfNode->localName] = $hfNode->textContent;
            }
        }
        foreach ($xpath->query('//m:tableParts/m:tablePart') as $tableNode) {
            $meta['tables'][] = $tableNode->getAttribute('r:id');
        }

        foreach ($xpath->query('//m:sheetData/m:row') as $rowNode) {
            $rowNumber = (int) $rowNode->getAttribute('r');
            if ($rowNode->hasAttribute('ht')) {
                $meta['row_heights'][$rowNumber] = (float) $rowNode->getAttribute('ht');
            }
            if ($rowNode->getAttribute('hidden') === '1') {
                $meta['hidden_rows'][] = $rowNumber;
            }
            $outlineLevel = (int) $rowNode->getAttribute('outlineLevel');
            if ($outlineLevel > 0) {
                $meta['outline_rows'][$rowNumber] = $outlineLevel;
            }
        }
        foreach ($xpath->query('//m:cols/m:col') as $colNode) {
            $min = (int) $colNode->getAttribute('min');
            $max = (int) $colNode->getAttribute('max');
            $hidden = $colNode->getAttribute('hidden') === '1';
            $width = $colNode->hasAttribute('width') ? (float) $colNode->getAttribute('width') : null;
            $outlineLevel = (int) $colNode->getAttribute('outlineLevel');
            for ($col = $min; $col <= $max && $col > 0; $col++) {
                $letter = self::indexToColLetter($col - 1);
                if ($width !== null) {
                    $meta['col_widths'][$letter] = $width;
                }
                if ($hidden) {
                    $meta['hidden_cols'][] = $letter;
                }
                if ($outlineLevel > 0) {
                    $meta['outline_cols'][$letter] = $outlineLevel;
                }
            }
        }
        foreach ($xpath->query('//m:conditionalFormatting') as $cfNode) {
            $range = $cfNode->getAttribute('sqref');
            foreach ($xpath->query('./m:cfRule', $cfNode) as $ruleNode) {
                $formulas = [];
                foreach ($xpath->query('./m:formula', $ruleNode) as $formulaNode) {
                    $formulas[] = $formulaNode->textContent;
                }
                $meta['conditional_formats'][] = [
                    'range' => $range,
                    'type' => $ruleNode->getAttribute('type'),
                    'operator' => $ruleNode->getAttribute('operator') ?: null,
                    'formula' => $formulas[0] ?? null,
                    'dxf_id' => $ruleNode->hasAttribute('dxfId') ? (int) $ruleNode->getAttribute('dxfId') : null,
                ];
            }
        }
        foreach ($xpath->query('//m:dataValidations/m:dataValidation') as $dvNode) {
            $formulaNodes = [];
            foreach ($xpath->query('./m:formula1', $dvNode) as $node) {
                $formulaNodes['formula1'] = $node->textContent;
            }
            foreach ($xpath->query('./m:formula2', $dvNode) as $node) {
                $formulaNodes['formula2'] = $node->textContent;
            }
            $meta['validations'][] = [
                'range' => $dvNode->getAttribute('sqref'),
                'type' => $dvNode->getAttribute('type'),
                'operator' => $dvNode->getAttribute('operator') ?: null,
                'allow_blank' => $dvNode->getAttribute('allowBlank') !== '0',
            ] + $formulaNodes;
        }

        // 工作表关系：超链接目标、批注部件
        $sheetDir = dirname($sheetInfo['target']);
        $sheetRelsPath = $sheetDir.'/_rels/'.basename($sheetInfo['target']).'.rels';
        $relsXml = $this->readEntry($sheetRelsPath);
        $relDetails = [];
        if ($relsXml !== false) {
            $relsDom = $this->loadXmlDom($relsXml);
            if ($relsDom !== null) {
                foreach ((new DOMXPath($relsDom))->query('//*[local-name()="Relationship"]') as $relNode) {
                    $relDetails[$relNode->getAttribute('Id')] = [
                        'type' => $relNode->getAttribute('Type'),
                        'target' => $relNode->getAttribute('Target'),
                        'external' => strtolower($relNode->getAttribute('TargetMode')) === 'external',
                    ];
                }
            }
        }
        foreach ($xpath->query('//m:hyperlinks/m:hyperlink') as $linkNode) {
            $ref = $linkNode->getAttribute('ref');
            $location = $linkNode->getAttribute('location');
            $rId = $this->getRelationshipId($linkNode, 'id');
            if ($location !== '') {
                $meta['hyperlinks'][$ref] = '#'.$location;
            } elseif ($rId !== '' && isset($relDetails[$rId])
                && str_ends_with($relDetails[$rId]['type'], '/hyperlink')) {
                // 外部 URL 仅作为字符串返回，不访问、不落盘
                $meta['hyperlinks'][$ref] = $relDetails[$rId]['target'];
            }
        }
        foreach ($relDetails as $detail) {
            if ($detail['external'] || ! str_ends_with($detail['type'], '/comments')) {
                continue;
            }
            $commentsPath = $this->resolveTarget($sheetDir, $detail['target']);
            $commentsXml = $this->readEntry($commentsPath);
            if ($commentsXml === false) {
                continue;
            }
            $commentsDom = $this->loadXmlDom($commentsXml);
            if ($commentsDom === null) {
                continue;
            }
            $commentsXpath = new DOMXPath($commentsDom);
            foreach ($commentsXpath->query('//*[local-name()="comment"]') as $commentNode) {
                $text = '';
                foreach ($commentsXpath->query('.//*[local-name()="t"]', $commentNode) as $textNode) {
                    $text .= $textNode->textContent;
                }
                $meta['comments'][$commentNode->getAttribute('ref')] = $text;
            }
        }

        // 打印标题与打印区域（workbook.xml definedNames，按工作簿缓存避免逐表重复解析）
        foreach ($this->readDefinedNames() as $definedName) {
            if ($definedName['local_sheet_id'] !== $sheetIndex) {
                continue;
            }
            if ($definedName['name'] === '_xlnm.Print_Titles') {
                $meta['print_titles'] = $definedName['value'];
            } elseif ($definedName['name'] === '_xlnm.Print_Area') {
                $meta['print_area'] = $definedName['value'];
            }
        }

        // 单元格样式明细（按需开启，避免大表逐格解析开销）
        if ($this->includeStyles) {
            $meta['cell_styles'] = $this->readCellStyles($xpath);
        }

        return $meta;
    }

    /**
     * 读取单元格样式明细（bold / italic / color / fill / format / align / border）
     *
     * @param  DOMXPath  $xpath  参数 xpath
     * @return array<string,array<string,mixed>>
     */
    private function readCellStyles(DOMXPath $xpath): array
    {
        $stylesXml = $this->readEntry('xl/styles.xml');
        if ($stylesXml === false) {
            return [];
        }
        $dom = $this->loadXmlDom($stylesXml);
        if ($dom === null) {
            return [];
        }
        $sx = new DOMXPath($dom);
        $sx->registerNamespace('m', self::NS_MAIN);
        $builtinNumFmts = [
            0 => 'General', 1 => '0', 2 => '0.00', 3 => '#,##0', 4 => '#,##0.00',
            9 => '0%', 10 => '0.00%', 11 => '0.00E+00', 12 => '# ?/?', 13 => '# ??/??',
            14 => 'mm-dd-yy', 15 => 'd-mmm-yy', 16 => 'd-mmm', 17 => 'mmm-yy',
            18 => 'h:mm AM/PM', 19 => 'h:mm:ss AM/PM', 20 => 'h:mm', 21 => 'h:mm:ss',
            22 => 'm/d/yy h:mm', 37 => '#,##0 ;(#,##0)', 38 => '#,##0 ;[Red](#,##0)',
            39 => '#,##0.00;(#,##0.00)', 40 => '#,##0.00;[Red](#,##0.00)',
            45 => 'mm:ss', 46 => '[h]:mm:ss', 47 => 'mmss.0', 48 => '##0.0E+0', 49 => '@',
        ];
        $numFmts = $builtinNumFmts;
        foreach ($sx->query('//m:numFmts/m:numFmt') as $node) {
            $numFmts[(int) $node->getAttribute('numFmtId')] = $node->getAttribute('formatCode');
        }
        $isOn = static fn (DOMElement $node): bool => ! in_array(strtolower($node->getAttribute('val')), ['0', 'false'], true);
        $fonts = [];
        foreach ($sx->query('//m:fonts/m:font') as $fontNode) {
            $font = [];
            foreach ($sx->query('./*', $fontNode) as $child) {
                switch ($child->localName) {
                    case 'b':
                        $font['bold'] = $isOn($child);
                        break;
                    case 'i':
                        $font['italic'] = $isOn($child);
                        break;
                    case 'strike':
                        $font['strike'] = $isOn($child);
                        break;
                    case 'u':
                        $font['underline'] = $child->getAttribute('val') !== '' ? $child->getAttribute('val') : 'single';
                        break;
                    case 'sz':
                        $font['size'] = (float) $child->getAttribute('val');
                        break;
                    case 'color':
                        $font['color'] = $child->getAttribute('rgb') ?: $child->getAttribute('theme');
                        break;
                    case 'name':
                        $font['name'] = $child->getAttribute('val');
                        break;
                    case 'vertAlign':
                        $font['vert_align'] = $child->getAttribute('val');
                        break;
                    case 'outline':
                        $font['outline'] = $isOn($child);
                        break;
                    case 'shadow':
                        $font['shadow'] = $isOn($child);
                        break;
                }
            }
            $fonts[] = $font;
        }
        $fills = [];
        foreach ($sx->query('//m:fills/m:fill') as $fillNode) {
            $colorNode = $sx->query('.//m:patternFill/m:fgColor', $fillNode)->item(0);
            $fills[] = $colorNode instanceof DOMElement ? ($colorNode->getAttribute('rgb') ?: null) : null;
        }
        $borders = [];
        foreach ($sx->query('//m:borders/m:border') as $borderNode) {
            $sides = [];
            foreach (['left', 'right', 'top', 'bottom'] as $sideName) {
                $side = $sx->query('./m:'.$sideName, $borderNode)->item(0);
                $sides[$sideName] = $side instanceof DOMElement
                    ? ['style' => $side->getAttribute('style'), 'color' => $sx->query('./m:color', $side)->item(0)?->getAttribute('rgb') ?: null]
                    : null;
            }
            $borders[] = $sides;
        }
        $xfs = [];
        foreach ($sx->query('//m:cellXfs/m:xf') as $xfNode) {
            $alignment = $sx->query('./m:alignment', $xfNode)->item(0);
            $xfs[] = [
                'num_fmt_id' => (int) $xfNode->getAttribute('numFmtId'),
                'font_id' => (int) $xfNode->getAttribute('fontId'),
                'fill_id' => (int) $xfNode->getAttribute('fillId'),
                'border_id' => (int) $xfNode->getAttribute('borderId'),
                'align' => $alignment instanceof DOMElement ? $alignment->getAttribute('horizontal') : '',
                'valign' => $alignment instanceof DOMElement ? $alignment->getAttribute('vertical') : '',
                'wrap' => $alignment instanceof DOMElement && $alignment->getAttribute('wrapText') === '1',
                'indent' => $alignment instanceof DOMElement && $alignment->getAttribute('indent') !== ''
                    ? (int) $alignment->getAttribute('indent') : 0,
                'rotation' => $alignment instanceof DOMElement && $alignment->getAttribute('textRotation') !== ''
                    ? (int) $alignment->getAttribute('textRotation') : 0,
                'shrink_to_fit' => $alignment instanceof DOMElement && $alignment->getAttribute('shrinkToFit') === '1',
                'quote_prefix' => $alignment instanceof DOMElement && $alignment->getAttribute('quotePrefix') === '1',
                'justify_last_line' => $alignment instanceof DOMElement && $alignment->getAttribute('justifyLastLine') === '1',
                'reading_order' => $alignment instanceof DOMElement && $alignment->getAttribute('readingOrder') !== ''
                    ? (int) $alignment->getAttribute('readingOrder') : 0,
                'protection' => (static function (DOMXPath $sx, DOMElement $xfNode): array {
                    $node = $sx->query('./m:protection', $xfNode)->item(0);

                    return $node instanceof DOMElement ? [
                        'locked' => $node->getAttribute('locked') !== '0',
                        'hidden' => $node->getAttribute('hidden') === '1',
                    ] : [];
                })($sx, $xfNode),
            ];
        }

        // 列级 / 行级默认样式（单元格 @s 优先于行 @s，行优先于列）
        $colStyles = [];
        foreach ($xpath->query('//m:cols/m:col[@style]') as $colNode) {
            $min = (int) $colNode->getAttribute('min');
            $max = (int) $colNode->getAttribute('max');
            $styleId = (int) $colNode->getAttribute('style');
            if ($min > 0 && $max >= $min && isset($xfs[$styleId])) {
                $colStyles[] = [$min, $max, $styleId];
            }
        }
        $rowStyles = [];
        foreach ($xpath->query('//m:sheetData/m:row[@s]') as $rowNode) {
            $rowStyles[(int) $rowNode->getAttribute('r')] = (int) $rowNode->getAttribute('s');
        }

        $result = [];
        foreach ($xpath->query('//m:sheetData/m:row/m:c') as $cellNode) {
            $coordinates = $cellNode->getAttribute('r');
            $colIndex = Cell::columnToIndex(preg_replace('/\d+/', '', $coordinates) ?: '');
            $rowNumber = (int) preg_replace('/\D+/', '', $coordinates);
            $styleId = $cellNode->hasAttribute('s') ? (int) $cellNode->getAttribute('s') : null;
            if ($styleId === null && isset($rowStyles[$rowNumber])) {
                $styleId = $rowStyles[$rowNumber];
            }
            if ($styleId === null && $colIndex >= 0) {
                foreach ($colStyles as [$min, $max, $candidate]) {
                    if ($colIndex + 1 >= $min && $colIndex + 1 <= $max) {
                        $styleId = $candidate;
                        break;
                    }
                }
            }
            if ($styleId === null || ! isset($xfs[$styleId])) {
                continue;
            }
            $xf = $xfs[$styleId];
            $font = $fonts[$xf['font_id']] ?? [];
            $numFmtId = $xf['num_fmt_id'];
            $borderSides = $borders[$xf['border_id']] ?? [];
            $style = [
                'bold' => ! empty($font['bold']),
                'italic' => ! empty($font['italic']),
                'strike' => ! empty($font['strike']),
                'underline' => $font['underline'] ?? null,
                'font' => $font['name'] ?? null,
                'font_size' => $font['size'] ?? null,
                'color' => $font['color'] ?? null,
                'fill' => $fills[$xf['fill_id']] ?? null,
                'format' => $numFmts[$numFmtId] ?? null,
                'align' => $xf['align'] ?: null,
                'valign' => $xf['valign'] ?: null,
                'wrap' => $xf['wrap'],
                'indent' => $xf['indent'],
                'rotation' => $xf['rotation'],
                'border' => $borderSides['left']['style'] ?? '',
                'border_sides' => $borderSides,
                'vert_align' => $font['vert_align'] ?? null,
                'font_outline' => ! empty($font['outline']),
                'font_shadow' => ! empty($font['shadow']),
                'shrink_to_fit' => $xf['shrink_to_fit'],
                'quote_prefix' => $xf['quote_prefix'],
                'justify_last_line' => $xf['justify_last_line'],
                'reading_order' => $xf['reading_order'],
                'protection' => $xf['protection'],
            ];
            $result[$coordinates] = $style;
        }

        return $result;
    }

    /**
     * 取元素的首个指定 localName 直接子元素（替代逐单元格 XPath 查询）
     *
     * 单元格的 <v>/<f>/<is> 都是 m 命名空间下的直接子元素，按 localName 匹配
     * 与 XPath './m:v' 语义完全一致，但避免了每单元格一次 XPath 解析的开销。
     * 只遍历直接子节点，不会误匹配深层同名元素。
     *
     * @param  DOMElement  $parent  参数 parent
     * @param  string  $localName  参数 localName
     * @return ?DOMElement ?DOMElement 类型结果
     */
    private static function firstChildElement(DOMElement $parent, string $localName): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $localName) {
                return $child;
            }
        }

        return null;
    }

    /**
     * 解析单个单元格
     *
     * @param  DOMElement  $cell  单元格坐标（如 B2）
     * @return array{ref:string,row:int,col:int,value:mixed,formula:?string,disp_img_id:?string,vm:?int}
     */
    private function parseCell(DOMElement $cell): array
    {
        $ref = $cell->getAttribute('r');
        [$row, $col] = self::coordToIndex($ref);

        // 越界坐标直接拒绝：恶意文件可用 r="XFD1048576" 之外的巨大坐标撑爆二维数组
        if ($row >= $this->maxRows || $col >= $this->maxColumns) {
            throw new LimitExceededException("单元格坐标 {$ref} 超出允许的行列上限（{$this->maxRows} 行 × {$this->maxColumns} 列）");
        }

        $type = $cell->getAttribute('t');
        $styleIndex = (int) $cell->getAttribute('s');
        $valueNode = self::firstChildElement($cell, 'v');
        $raw = $valueNode?->textContent;

        $formulaNode = self::firstChildElement($cell, 'f');
        $formula = $formulaNode?->textContent;
        if ($formula === '') {
            $formula = null;
        }

        $inlineNode = $type === 'inlineStr' ? self::firstChildElement($cell, 'is') : null;
        $value = match ($type) {
            's' => $this->resolveSharedString($raw),
            'inlineStr' => $inlineNode instanceof DOMElement ? $this->collectText($inlineNode) : '',
            'b' => $raw === '1',
            // str = 公式的字符串缓存结果；e = 错误值（如 #VALUE! / #N/A）
            'str', 'e' => $raw ?? '',
            // d = ISO 8601 日期（ECMA-376 2011 起支持，形如 2026-01-02T00:00:00）
            'd' => $this->parseIsoDate($raw),
            default => $this->parseNumericValue($raw, $styleIndex),
        };

        // WPS 单元格图片：DISPIMG 只出现在公式或共享字符串缓存值中，按固定前缀 + ID 精确识别
        $dispImgId = $this->extractDispImgId($formula) ?? $this->extractDispImgId($value);

        // Microsoft 365「置于单元格中」图片：单元格 t="e" 值为 #VALUE!，并带 vm 值元数据索引。
        // vm 是 valueMetadata 中 bk 的 1 起始序号，绝不通过宽泛的 r:id/r:embed 属性猜测。
        $vm = null;
        $vmRaw = $cell->getAttribute('vm');
        if ($vmRaw !== '' && ctype_digit($vmRaw)) {
            $vm = (int) $vmRaw;
        }

        return [
            'ref' => $ref,
            'row' => $row,
            'col' => $col,
            'value' => $value,
            'formula' => $formula,
            'disp_img_id' => $dispImgId,
            'vm' => $vm,
        ];
    }

    /**
     * 安全解析共享字符串索引：空值、非数字或越界索引一律返回 null，
     * 避免损坏的 t="s" 单元格被静默当成空字符串或错误复用第 0 项。
     *
     * @param  ?string  $raw  原始索引文本
     * @return ?string ?string 类型结果
     */
    private function resolveSharedString(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $indexText = trim($raw);
        if ($indexText === '' || preg_match('/^\d+$/', $indexText) !== 1) {
            return null;
        }

        return $this->sharedStrings[(int) $indexText] ?? null;
    }

    /**
     * 解析 ISO 8601 日期单元格（t="d"），失败时原样返回
     *
     * @param  ?string  $raw  参数 raw
     * @return string 字符串结果
     */
    private function parseIsoDate(?string $raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }
        try {
            // Excel 日期不含时区语义：先剥离 ISO 时区后缀，再固定以 UTC 解析，
            // 避免带 Z / ±HH:MM 后缀时受 PHP 默认时区影响跨日偏移
            $wall = preg_replace('/(?:Z|[+-]\d{2}:?\d{2})$/i', '', trim($raw)) ?? $raw;

            return (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->format($this->dateFormat);
        } catch (Throwable) {
            return $raw;
        }
    }

    /**
     * 解析数字单元格，必要时转换为日期时间字符串
     *
     * @param  ?string  $raw  参数 raw
     * @param  int  $styleIndex  参数 styleIndex
     * @return mixed mixed 类型结果
     */
    private function parseNumericValue(?string $raw, int $styleIndex): mixed
    {
        $value = OfficeUtil::parseNumberText($raw, $this->preserveOversizedNumbers, $this->normalizeFloat);
        if ($value === null || ($this->styleIsDate[$styleIndex] ?? false) !== true) {
            return $value;
        }

        // 仅日期样式的有限数值序列号转为日期时间；超长数字字符串保持原样，避免误解析
        return is_int($value) || is_float($value)
            ? $this->serialToDateTime((float) $value)
            : $value;
    }

    /* ------------------------------------------------------------------------
     * 图片提取
     * ---------------------------------------------------------------------- */

    /**
     * 解析 Microsoft 365「置于单元格中」图片映射：vm 索引 => 包内媒体路径
     *
     * 真实链路（依据 ECMA-376 / MS-XLSX 与 docling 的权威实现，非猜测）：
     * 1. 单元格 <c vm="N" t="e">#VALUE!</c>，N 为 valueMetadata 中 bk 的 1 起始序号
     * 2. metadata.xml 的 metadataTypes 中 XLRICHVALUE 的位置 +1 = rc/@t 类型值
     * 3. valueMetadata/bk[N-1]/rc：@t 须等于该类型值，@v 指向 futureMetadata 的 bk 序号
     * 4. futureMetadata[@name='XLRICHVALUE']/bk[@v] 内的 rvb/@i = 富值索引
     * 5. rdRichValue.xml 的 rvData/rv[富值索引]：@s 指向结构，<v> 为字段值序列
     * 6. rdRichValueStructure.xml 的 rvStructures/s[结构]：@t 须为 _localImage，
     *    其 k/@n 中 _rvRel:LocalImageIdentifier 的位置 P 决定图片在关系表中的序号
     * 7. richValueRel.xml 的 richValueRels/rel[P] 的 r:id → 该部件的 .rels → xl/media
     *
     * 三个富数据部件通过 workbook.xml.rels 的 Relationship Type 尾段定位，
     * 因为不同 Excel 版本命名空间不同（sheetMetadata / rdRichValue / rdRichValueStructure / richValueRel）。
     *
     * @return array<int,string> vm 索引 => 包内媒体路径
     */
    private function readRichValueImages(): array
    {
        if ($this->richValueImageMap !== null) {
            return $this->richValueImageMap;
        }
        $this->richValueImageMap = [];

        // 通过 workbook 关系 Type 的尾段定位富数据部件（版本无关的可靠方式）
        $workbookRels = $this->readWorkbookRelsDetailed();
        $findPart = static function (string $suffix) use ($workbookRels): ?string {
            foreach ($workbookRels as $rel) {
                if (str_ends_with($rel['type'], '/'.$suffix)) {
                    return $rel['target'];
                }
            }

            return null;
        };

        $metaPath = $findPart('sheetMetadata');
        $rvPath = $findPart('rdRichValue');
        $rvsPath = $findPart('rdRichValueStructure');
        $relPart = $findPart('richValueRel');
        if ($metaPath === null || $rvPath === null || $rvsPath === null || $relPart === null) {
            return $this->richValueImageMap;
        }

        $metaXml = $this->readEntry($metaPath);
        $rvXml = $this->readEntry($rvPath);
        $rvsXml = $this->readEntry($rvsPath);
        $relXml = $this->readEntry($relPart);
        if ($metaXml === false || $rvXml === false || $rvsXml === false || $relXml === false) {
            return $this->richValueImageMap;
        }

        // Step 7：先解析 richValueRel 的 rel 序号 => 媒体路径
        $relDir = dirname($relPart);
        $relRelsPath = $relDir.'/_rels/'.basename($relPart).'.rels';
        $relRelsXml = $this->readEntry($relRelsPath);
        $relTargets = $relRelsXml === false ? [] : $this->parseRels($relRelsXml);
        $relDom = $this->loadXmlDom($relXml);
        if ($relDom === null) {
            return $this->richValueImageMap;
        }
        $relXpath = new DOMXPath($relDom);
        $relSequence = [];
        foreach ($relXpath->query('//*[local-name()="rel"]') as $relNode) {
            $rid = $this->getRelationshipId($relNode, 'id');
            if ($rid !== '' && isset($relTargets[$rid])) {
                $media = $this->findMediaPath($relTargets[$rid], $relDir);
                $relSequence[] = $media;
            } else {
                // 保持位置占位，避免序号错位
                $relSequence[] = null;
            }
        }

        // Step 5/6：解析富值结构，建立 富值索引 => 媒体路径
        $rvsDom = $this->loadXmlDom($rvsXml);
        $rvDom = $this->loadXmlDom($rvXml);
        if ($rvsDom === null || $rvDom === null) {
            return $this->richValueImageMap;
        }
        $rvsXpath = new DOMXPath($rvsDom);
        $rvXpath = new DOMXPath($rvDom);

        // 结构数组：每个结构的 @t 与其 k/@n 字段列表
        $structures = [];
        foreach ($rvsXpath->query('//*[local-name()="s"]') as $sNode) {
            $keys = [];
            foreach ($rvsXpath->query('./*[local-name()="k"]', $sNode) as $kNode) {
                $keys[] = $kNode->getAttribute('n');
            }
            $structures[] = ['type' => $sNode->getAttribute('t'), 'keys' => $keys];
        }

        // 富值索引 => 媒体路径
        $richIndexToMedia = [];
        foreach ($rvXpath->query('//*[local-name()="rv"]') as $rvNode) {
            $structIndex = (int) $rvNode->getAttribute('s');
            if (! isset($structures[$structIndex]) || $structures[$structIndex]['type'] !== '_localImage') {
                continue;
            }
            $values = [];
            foreach ($rvXpath->query('./*[local-name()="v"]', $rvNode) as $vNode) {
                $values[] = $vNode->textContent;
            }
            $positionKey = array_search('_rvRel:LocalImageIdentifier', $structures[$structIndex]['keys'], true);
            if ($positionKey === false || ! isset($values[$positionKey])) {
                continue;
            }
            $position = (int) trim($values[$positionKey]);
            if ($position < 0 || ! isset($relSequence[$position]) || $relSequence[$position] === null) {
                continue;
            }
            // rv 在文档中的顺序即富值索引
            $richIndexToMedia[] = $relSequence[$position];
        }

        // Step 2/3/4：解析 metadata，建立 vm => 富值索引 => 媒体路径
        $metaDom = $this->loadXmlDom($metaXml);
        if ($metaDom === null) {
            return $this->richValueImageMap;
        }
        $metaXpath = new DOMXPath($metaDom);

        // XLRICHVALUE 的 1 起始类型值
        $richType = null;
        $typeIndex = 0;
        foreach ($metaXpath->query('//*[local-name()="metadataTypes"]/*[local-name()="metadataType"]') as $typeNode) {
            $typeIndex++;
            if ($typeNode->getAttribute('name') === 'XLRICHVALUE') {
                $richType = (string) $typeIndex;
                break;
            }
        }
        if ($richType === null) {
            return $this->richValueImageMap;
        }

        // futureMetadata[@name='XLRICHVALUE']/bk 的 rvb/@i
        $future = [];
        foreach ($metaXpath->query('//*[local-name()="futureMetadata"][@name="XLRICHVALUE"]/*[local-name()="bk"]') as $bkNode) {
            $rvbNode = $metaXpath->query('.//*[local-name()="rvb"]', $bkNode)->item(0);
            $future[] = $rvbNode instanceof DOMElement ? (int) $rvbNode->getAttribute('i') : null;
        }

        // valueMetadata/bk 按文档顺序对应 vm（1 起始）
        $vmIndex = 0;
        foreach ($metaXpath->query('//*[local-name()="valueMetadata"]/*[local-name()="bk"]') as $bkNode) {
            $vmIndex++;
            $rcNode = $metaXpath->query('./*[local-name()="rc"]', $bkNode)->item(0);
            if (! $rcNode instanceof DOMElement || $rcNode->getAttribute('t') !== $richType) {
                continue;
            }
            $futureIndex = (int) $rcNode->getAttribute('v');
            if (! isset($future[$futureIndex]) || $future[$futureIndex] === null) {
                continue;
            }
            $richIndex = $future[$futureIndex];
            if (isset($richIndexToMedia[$richIndex])) {
                $this->richValueImageMap[$vmIndex] = $richIndexToMedia[$richIndex];
            }
        }

        return $this->richValueImageMap;
    }

    /**
     * 读取 workbook.xml.rels 的详细信息（Id / Type / Target）
     *
     * @return array<int,array{id:string,type:string,target:string}>
     */
    private function readWorkbookRelsDetailed(): array
    {
        $xml = $this->readEntry('xl/_rels/workbook.xml.rels');
        if ($xml === false) {
            return [];
        }
        $dom = $this->loadXmlDom($xml);
        if ($dom === null) {
            return [];
        }
        $result = [];
        foreach ((new DOMXPath($dom))->query('//*[local-name()="Relationship"]') as $node) {
            if (strtolower($node->getAttribute('TargetMode')) === 'external') {
                continue;
            }
            $type = $node->getAttribute('Type');
            $target = $node->getAttribute('Target');
            $result[] = [
                'id' => $node->getAttribute('Id'),
                'type' => $type,
                'target' => $this->resolveTarget('xl', $target),
            ];
        }

        return $result;
    }

    /**
     * 解析 WPS 内嵌图片映射：图片 ID => 包内媒体路径
     *
     * 索引链路：单元格 DISPIMG 公式中的 ID → cellimages.xml 的 cNvPr@name →
     * a:blip@r:embed → cellimages.xml.rels 的 Target → xl/media/xxx
     *
     * @return array<string,string>
     */
    private function readWpsCellImages(): array
    {
        if ($this->wpsImageMap !== null) {
            return $this->wpsImageMap;
        }
        $this->wpsImageMap = [];

        $xml = $this->readEntry('xl/cellimages.xml');
        if ($xml === false) {
            return $this->wpsImageMap;
        }
        $dom = $this->loadXmlDom($xml);
        if ($dom === null) {
            return $this->wpsImageMap;
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('xdr', self::NS_XDR);
        $xpath->registerNamespace('a', self::NS_A);
        $xpath->registerNamespace('etc', self::NS_ETC);

        // 直接遍历 pic 节点，兼容不同 WPS 版本的 cellImage 层级差异
        $idToRid = [];
        foreach ($xpath->query('//*[local-name()="pic"]') as $picNode) {
            $nameNode = $xpath->query('.//*[local-name()="cNvPr"]', $picNode)->item(0);
            $blipNode = $xpath->query('.//*[local-name()="blip"]', $picNode)->item(0);
            if (! $nameNode instanceof DOMElement || ! $blipNode instanceof DOMElement) {
                continue;
            }
            $imageId = trim($nameNode->getAttribute('name'));
            $rId = $this->getRelationshipId($blipNode, 'embed');
            if ($imageId !== '' && $rId !== '') {
                $idToRid[$imageId] = $rId;
            }
        }
        if ($idToRid === []) {
            return $this->wpsImageMap;
        }

        // 关系文件：优先 xl/_rels/cellimages.xml.rels，个别版本挂在 drawings/_rels 下
        $relsXml = $this->readEntry('xl/_rels/cellimages.xml.rels');
        if ($relsXml === false) {
            foreach (['xl/drawings/_rels/cellimages.xml.rels', 'xl/worksheets/_rels/cellimages.xml.rels'] as $candidate) {
                $content = $this->readEntry($candidate);
                if ($content !== false) {
                    $relsXml = $content;
                    break;
                }
            }
        }
        if ($relsXml === false) {
            return $this->wpsImageMap;
        }

        $ridToTarget = $this->parseRels($relsXml);
        foreach ($idToRid as $imageId => $rId) {
            if (! isset($ridToTarget[$rId])) {
                continue;
            }
            $media = $this->findMediaPath($ridToTarget[$rId], 'xl');
            if ($media !== null) {
                // 同一媒体可能被多个 ID 引用，逐个 ID 建立映射
                $this->wpsImageMap[$imageId] = $media;
            }
        }

        return $this->wpsImageMap;
    }

    /**
     * 解析标准 Office 浮动图片：以锚点左上单元格为归属位置
     *
     * @param  array{name:string,sheetId:int,rId:string,target:string}  $sheetInfo
     * @return array<int,array{name:string,row:int,col:int,ref:string,media:string}>
     */
    private function readDrawingImages(array $sheetInfo): array
    {
        $result = [];

        // 工作表 → drawing 关系
        $sheetDir = dirname($sheetInfo['target']);
        $sheetRelsPath = $sheetDir.'/_rels/'.basename($sheetInfo['target']).'.rels';
        $relsXml = $this->readEntry($sheetRelsPath);
        if ($relsXml === false) {
            return $result;
        }
        $sheetRels = $this->parseRels($relsXml);

        $dom = null;
        $xpath = null;
        $drawingDir = '';
        $drawingRels = [];

        foreach ($sheetRels as $target) {
            if (! str_contains($target, 'drawing')) {
                continue;
            }
            $drawingPath = $this->resolveTarget($sheetDir, $target);
            $drawingXml = $this->readEntry($drawingPath);
            if ($drawingXml === false) {
                continue;
            }
            $dom = $this->loadXmlDom($drawingXml);
            if ($dom === null) {
                continue;
            }
            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('xdr', self::NS_XDR);
            $xpath->registerNamespace('a', self::NS_A);

            $drawingDir = dirname($drawingPath);
            $drawingRelsPath = $drawingDir.'/_rels/'.basename($drawingPath).'.rels';
            $drawingRelsXml = $this->readEntry($drawingRelsPath);
            $drawingRels = $drawingRelsXml === false ? [] : $this->parseRels($drawingRelsXml);
            break;
        }

        if ($xpath === null) {
            return $result;
        }

        foreach ($xpath->query('//*[local-name()="oneCellAnchor" or local-name()="twoCellAnchor"]') as $anchor) {
            $picNode = null;
            foreach ($xpath->query('.//*[local-name()="pic"]', $anchor) as $candidate) {
                $picNode = $candidate;
                break;
            }
            if (! $picNode instanceof DOMElement) {
                continue;
            }

            $nameNode = $xpath->query('.//*[local-name()="cNvPr"]', $picNode)->item(0);
            $blipNode = $xpath->query('.//*[local-name()="blip"]', $picNode)->item(0);
            if (! $blipNode instanceof DOMElement) {
                continue;
            }
            $rId = $this->getRelationshipId($blipNode, 'embed');
            if ($rId === '' || ! isset($drawingRels[$rId])) {
                continue;
            }
            $media = $this->findMediaPath($drawingRels[$rId], $drawingDir);
            if ($media === null) {
                continue;
            }

            // 锚点 from：0 起始行列，转换为 Excel 1 起始行列
            $fromColNode = $xpath->query('.//*[local-name()="from"]/*[local-name()="col"]', $anchor)->item(0);
            $fromRowNode = $xpath->query('.//*[local-name()="from"]/*[local-name()="row"]', $anchor)->item(0);
            $col = ($fromColNode !== null ? (int) $fromColNode->textContent : 0) + 1;
            $row = ($fromRowNode !== null ? (int) $fromRowNode->textContent : 0) + 1;

            $result[] = [
                'name' => $nameNode instanceof DOMElement ? $nameNode->getAttribute('name') : '',
                'row' => $row,
                'col' => $col,
                'ref' => self::indexToColLetter($col - 1).$row,
                'media' => $media,
            ];
        }

        return $result;
    }

    /**
     * 组装单张图片的信息，并按配置落盘、替换单元格值
     *
     * @param  array<string,mixed>  $rows  工作表二维数据（引用传递，用于替换图片公式）
     * @return array<string,mixed>
     */
    private function buildImageInfo(
        string $sheetName,
        int $row,
        int $col,
        string $media,
        string $source,
        string $name,
        string $ref,
        array &$rows
    ): array {
        // 图片字节白名单校验：非法格式、超大图片、超限数量一律跳过，绝不落盘。
        // 同一媒体被多单元格引用时复用缓存，避免重复解压同一二进制放大内存。
        if (isset($this->imageCache[$media])) {
            $cached = $this->imageCache[$media];
            $data = $cached['data'];
            $imageCheck = ['extension' => $cached['extension'], 'mime' => $cached['mime'], 'size' => $cached['size']];
        } else {
            try {
                $data = $this->security->read($this->zip, $media);
                $imageCheck = $this->security->validateImage($data, $media);
            } catch (Throwable) {
                return [];
            }
            $this->imageCache[$media] = [
                'data' => $data,
                'extension' => $imageCheck['extension'],
                'mime' => $imageCheck['mime'],
                'size' => $imageCheck['size'],
            ];
        }
        $extension = $imageCheck['extension'];
        $mime = $imageCheck['mime'];
        $colLetter = self::indexToColLetter($col - 1);
        if ($ref === '') {
            $ref = $colLetter.$row;
        }

        $info = [
            'sheet' => $sheetName,
            'cell' => $ref,
            'row' => $row,
            'col' => $col,
            'col_letter' => $colLetter,
            'name' => $name,
            'source' => $source,
            'media' => $media,
            'extension' => $extension,
            'mime' => $mime,
            'size' => $imageCheck['size'],
        ];
        if ($this->includeImageData) {
            $info['data'] = $data;
        }

        if ($this->imageSavePath !== '') {
            $fileName = $this->makeImageFileName($sheetName, $row, $col, $colLetter, $extension, $info);
            $target = $this->security->buildSavePath($this->imageSavePath, $fileName);
            try {
                FileGuard::writeReadOnly($target, $data);
            } catch (\RuntimeException $exception) {
                throw new WriteException($exception->getMessage(), 0, $exception);
            }
            $info['filename'] = $fileName;
            $info['path'] = $target;
        }

        if ($this->replaceImageValue) {
            // 浮动图片锚点可能位于数据区域之外，先补齐行再写入，避免丢失图片位置
            if (! isset($rows[$row - 1])) {
                $rows[$row - 1] = array_fill(0, max($col, count($rows[0] ?? [])), null);
            }
            $rows[$row - 1][$col - 1] = $info['path'] ?? $media;
        }

        return $info;
    }

    /**
     * 生成图片文件名：默认「工作表_行_列.扩展名」，可通过回调自定义
     *
     * @param  string  $sheetName  工作表名称
     * @param  int  $row  单行数据
     * @param  int  $col  列号（0 起始）或列字母
     * @param  string  $colLetter  参数 colLetter
     * @param  string  $extension  参数 extension
     * @param  array  $info  参数 info
     * @return string 字符串结果
     */
    private function makeImageFileName(string $sheetName, int $row, int $col, string $colLetter, string $extension, array $info): string
    {
        $safeSheet = $this->security->safeFileName($sheetName);
        if ($this->imageNamer !== null) {
            $custom = call_user_func($this->imageNamer, $sheetName, $row, $col, $colLetter, $extension, $info);
            $custom = is_string($custom) ? trim($custom) : '';
            if ($custom !== '') {
                return $custom;
            }
        }

        return $safeSheet.'_'.$row.'_'.$col.($extension !== '' ? '.'.$extension : '');
    }

    /* ------------------------------------------------------------------------
     * 通用工具
     * ---------------------------------------------------------------------- */

    /**
     * 确保已打开工作簿
     */
    private function assertOpened(): void
    {
        if (! $this->zip instanceof ZipArchive) {
            throw new ExcelException('尚未打开表格文件，请先调用 load() 或传入文件路径');
        }
    }

    /**
     * 按序号或名称定位工作表
     *
     * @param  int|string  $sheet  工作表索引或名称
     * @return array{name:string,sheetId:int,rId:string,target:string}
     */
    private function resolveSheet(int|string $sheet): array
    {
        if (is_int($sheet)) {
            if (! isset($this->sheets[$sheet])) {
                throw new InvalidArgumentException("工作表序号 {$sheet} 超出范围，共 {$this->sheetCount()} 个工作表");
            }

            return $this->sheets[$sheet];
        }

        foreach ($this->sheets as $info) {
            if ($info['name'] === $sheet) {
                return $info;
            }
        }
        // 名称未命中时，允许传数字字符串作为序号
        if (ctype_digit($sheet) && isset($this->sheets[(int) $sheet])) {
            return $this->sheets[(int) $sheet];
        }
        throw new InvalidArgumentException("工作表「{$sheet}」不存在");
    }

    /**
     * 安全加载 XML（抑制格式告警，避免污染输出）
     *
     * @param  string  $xml  XML 文本
     * @return ?DOMDocument ?DOMDocument 类型结果
     */
    private function loadXmlDom(string $xml): ?DOMDocument
    {
        // 统一走安全解析器：拒绝 DOCTYPE/ENTITY，禁用外部实体与网络访问
        return $this->security->parseXml($xml);
    }

    /**
     * 解析 .rels 关系文件：Id => Target
     *
     * @param  string  $xml  XML 文本
     * @return array<string,string>
     */
    private function parseRels(string $xml): array
    {
        $dom = $this->loadXmlDom($xml);
        if ($dom === null) {
            return [];
        }
        $result = [];
        foreach ((new DOMXPath($dom))->query('//*[local-name()="Relationship"]') as $node) {
            $id = $node->getAttribute('Id');
            // 外部目标（超链接、远程图片）不属于包内资源，绝不参与媒体定位，避免把 URL 当路径读取
            if (strtolower($node->getAttribute('TargetMode')) === 'external') {
                continue;
            }
            if ($id !== '') {
                $result[$id] = $node->getAttribute('Target');
            }
        }

        return $result;
    }

    /**
     * 读取元素上的关系 ID（兼容带命名空间前缀与不带前缀两种写法）
     *
     * @param  DOMElement  $node  DOMNode 实例
     * @param  string  $localName  参数 localName
     * @return string 字符串结果
     */
    private function getRelationshipId(DOMElement $node, string $localName): string
    {
        $value = $node->getAttributeNS(self::NS_REL, $localName);

        return $value !== '' ? $value : $node->getAttribute('r:'.$localName);
    }

    /**
     * 规范化包内路径：支持 ../、./ 与绝对路径
     *
     * @param  string  $baseDir  参数 baseDir
     * @param  string  $target  目标文件路径
     * @return string 字符串结果
     */
    private function resolveTarget(string $baseDir, string $target): string
    {
        $target = str_replace('\\', '/', $target);
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }
        $parts = trim($baseDir, '/') === '' ? [] : explode('/', trim($baseDir, '/'));
        foreach (explode('/', $target) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        return implode('/', $parts);
    }

    /**
     * 在压缩包中定位媒体文件，兼容 Target 的多种写法
     *
     * @param  string  $target  目标文件路径
     * @param  string  $baseDir  参数 baseDir
     * @return ?string ?string 类型结果
     */
    private function findMediaPath(string $target, string $baseDir): ?string
    {
        $target = str_replace('\\', '/', $target);
        $candidates = [
            $this->resolveTarget($baseDir, $target),
            'xl/media/'.basename($target),
            ltrim($target, '/'),
        ];
        foreach (array_unique($candidates) as $candidate) {
            if ($candidate !== '' && $this->zip->locateName($candidate) !== false) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * 从 DISPIMG 公式中提取图片 ID
     *
     * @param  mixed  $value  值
     * @return ?string ?string 类型结果
     */
    private function extractDispImgId(mixed $value): ?string
    {
        if (! is_string($value) || stripos($value, 'DISPIMG') === false) {
            return null;
        }
        if (preg_match('/DISPIMG\s*\(\s*["\']?(ID_[A-Za-z0-9_\-]+)["\']?/i', $value, $matches) === 1) {
            return $matches[1];
        }
        // 兜底：整串中仅出现一个 ID_xxx 时同样识别
        if (preg_match_all('/ID_[A-Za-z0-9_\-]+/', $value, $matches) === 1) {
            return $matches[0][0];
        }

        return null;
    }

    /**
     * 收集单元格文本内容（兼容富文本，但排除拼音/注音标注）
     *
     * 富文本 <si>/<is> 下真正的文本来自两类节点：
     * - 直接子 <t>（普通字符串）
     * - <r>/<t>（富文本片段）
     * 而 <rPh>/<t>（拼音/振假名注音）与 <phoneticPr> 是辅助读音信息，不属于单元格值。
     * 旧实现用 getElementsByTagNameNS 无差别抓取所有后代 <t>，会把注音混入正文
     * （实测「汉字」被读成「汉han字」）。这里只遍历直接子节点，精确排除标注节点。
     *
     * @param  DOMElement  $node  DOMNode 实例
     * @return string 字符串结果
     */
    private function collectText(DOMElement $node): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $localName = $child->localName;
            if ($localName === 't') {
                $text .= $child->textContent;
            } elseif ($localName === 'r') {
                // 富文本片段：只取 <r> 下的 <t>，跳过其中可能存在的注音
                foreach ($child->childNodes as $runChild) {
                    if ($runChild instanceof DOMElement && $runChild->localName === 't') {
                        $text .= $runChild->textContent;
                    }
                }
            }
            // <rPh> / <phoneticPr> 等注音节点一律跳过
        }

        return $text;
    }

    /**
     * Excel 单元格坐标（如 G4）转 0 起始的 [行, 列]
     *
     * @param  string  $coord  参数 coord
     * @return array{0:int,1:int}
     */
    private static function coordToIndex(string $coord): array
    {
        if (preg_match('/^([A-Z]+)(\d+)$/i', $coord, $matches) !== 1) {
            return [0, 0];
        }
        $col = 0;
        foreach (str_split(strtoupper($matches[1])) as $char) {
            $col = $col * 26 + (ord($char) - 64);
        }

        return [(int) $matches[2] - 1, $col - 1];
    }

    /**
     * 0 起始列索引转 Excel 列字母
     *
     * @param  int  $index  索引
     * @return string 字符串结果
     */
    private static function indexToColLetter(int $index): string
    {
        $letter = '';
        $index++;
        while ($index > 0) {
            $index--;
            $letter = chr(65 + ($index % 26)).$letter;
            $index = intdiv($index, 26);
        }

        return $letter;
    }

    /**
     * 判断数字格式 ID 是否为内置日期/时间格式
     *
     * @param  int  $numFmtId  参数 numFmtId
     * @return bool 成功返回 true，失败返回 false
     */
    private function isDateFormatId(int $numFmtId): bool
    {
        return ($numFmtId >= 14 && $numFmtId <= 22)
            || ($numFmtId >= 27 && $numFmtId <= 36)
            || ($numFmtId >= 45 && $numFmtId <= 47)
            || ($numFmtId >= 50 && $numFmtId <= 58);
    }

    /**
     * 判断自定义格式串是否包含日期/时间标记
     *
     * @param  string  $formatCode  参数 formatCode
     * @return bool 成功返回 true，失败返回 false
     */
    private function isDateFormatCode(string $formatCode): bool
    {
        // 去掉引号内文字、方括号条件与转义字符，避免误判
        $clean = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./u', '', $formatCode) ?? $formatCode;

        return preg_match('/[ymdhs]/i', $clean) === 1;
    }

    /**
     * Excel 日期序列号转日期时间字符串
     *
     * @param  float  $serial  参数 serial
     * @return string 字符串结果
     */
    private function serialToDateTime(float $serial): string
    {
        // 1904 系统序列号 0 是合法日期（1904-01-01），不能一概按 <=0 拒绝；
        // 仅负数无意义。1900 系统的 0 由调用方语义决定，这里统一允许 0 走转换。
        if ($serial < 0) {
            return '';
        }
        // 1900 系统：Unix 纪元(1970-01-01)对应序列号 25569；
        // 1904 系统：Unix 纪元对应序列号 24107（1904-01-01 = -2082844800 = -24107*86400）。
        // 二者必须用各自独立的偏移，不能从 1900 偏移二次换算。
        $epochSerial = $this->date1904 ? 24107 : 25569;
        $unix = ($serial - $epochSerial) * 86400;
        // 1900 系统存在虚构的 1900-02-29（序列号 60），序列号小于 60 时需补回 1 天；
        // 1904 系统无此问题，不做补偿。
        if (! $this->date1904 && $serial < 60) {
            $unix += 86400;
        }
        try {
            // Excel 序列号是无时区的墙上时钟，与 Export::toExcelSerial() 的 gmmktime 对应，
            // 必须固定以 UTC 还原，否则在 Asia/Shanghai 等环境下会被额外加上本地 UTC 偏移。
            $timezone = new DateTimeZone('UTC');

            return (new DateTimeImmutable('@'.(int) round($unix)))->setTimezone($timezone)->format($this->dateFormat);
        } catch (Throwable) {
            return (string) $serial;
        }
    }

    /**
     * 解析指定工作表的嵌入附件（oleObject 关系 + VML 锚点）
     *
     * @param  array<string,mixed>  $sheetInfo  resolveSheet() 返回的工作表信息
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
     *   - `csv`（array|null，默认 null）：CSV 解析选项：delimiter/encoding/bom 等
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析 xl/embeddings 附件
     *   - `attachment_binary`（bool，默认 false）：附件是否携带二进制
     *   - `attachment_path`（string|null，默认 null）：附件落盘目录（0444 只读）
     *   - `security`（Security|array|null，默认 null）：安全校验器实例或选项
     *
     * @return list<array<string,mixed>>
     */
    public function sheetAttachments(array $sheetInfo, array $options = []): array
    {
        $index = (int) ($sheetInfo['index'] ?? 0);
        $sheetName = (string) ($sheetInfo['name'] ?? '');
        $relsXml = $this->readEntry('xl/worksheets/_rels/sheet'.($index + 1).'.xml.rels');
        if ($relsXml === false || ! str_contains($relsXml, '/oleObject"')) {
            return [];
        }
        $relsDom = $this->loadXmlDom($relsXml);
        if ($relsDom === null) {
            return [];
        }
        $relsXpath = new DOMXPath($relsDom);
        $relsXpath->registerNamespace('p', 'http://schemas.openxmlformats.org/package/2006/relationships');
        $oleRels = [];
        foreach ($relsXpath->query('/p:Relationships/p:Relationship') ?: [] as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            $type = $node->getAttribute('Type');
            if (str_ends_with($type, '/oleObject')) {
                $oleRels[$node->getAttribute('Id')] = $this->resolveTarget('xl/worksheets', $node->getAttribute('Target'));
            }
        }
        if ($oleRels === []) {
            return [];
        }

        // VML 中 ObjectType="Ole" 的 shape 记录锚点单元格与显示名（按出现顺序与 oleObject 关系对应）
        $anchors = [];
        $vmlXml = $this->readEntry('xl/drawings/vmlDrawing'.($index + 1).'.vml');
        if ($vmlXml !== false) {
            $vmlDom = $this->loadXmlDom($vmlXml);
            if ($vmlDom !== null) {
                $vmlXpath = new DOMXPath($vmlDom);
                foreach ($vmlXpath->query('//*[local-name()="ClientData" and @ObjectType="Ole"]') ?: [] as $clientData) {
                    if (! $clientData instanceof DOMElement) {
                        continue;
                    }
                    $row = (int) $clientData->getElementsByTagName('Row')->item(0)?->textContent;
                    $col = (int) $clientData->getElementsByTagName('Column')->item(0)?->textContent;
                    $shape = $clientData->parentNode;
                    $title = '';
                    if ($shape instanceof DOMElement) {
                        foreach ($shape->getElementsByTagName('imagedata') as $imageData) {
                            $title = (string) $imageData->getAttribute('o:title');
                            break;
                        }
                    }
                    $anchors[] = [
                        'cell' => Cell::indexToColumn($col).($row + 1),
                        'row' => $row,
                        'col' => $col,
                        'name' => $title,
                    ];
                }
            }
        }

        $wantBinary = (bool) ($options['attachment_binary'] ?? false);
        $saveDir = isset($options['attachment_path']) && is_string($options['attachment_path']) && $options['attachment_path'] !== ''
            ? $options['attachment_path'] : null;
        $results = [];
        $order = 0;
        foreach ($oleRels as $part) {
            if (preg_match('#(^|/)xl/embeddings/#i', $part) !== 1) {
                continue;
            }
            $stat = $this->zip?->statName($part);
            if (! is_array($stat) || (int) ($stat['size'] ?? 0) > 20971520) {
                continue;
            }
            $binary = (string) $this->zip?->getFromName($part);
            $anchor = $anchors[$order] ?? [];
            $order++;
            $info = [
                'sheet' => $sheetName,
                'cell' => (string) ($anchor['cell'] ?? ''),
                'name' => (string) ($anchor['name'] ?? '') !== '' ? (string) $anchor['name'] : basename($part),
                'part' => $part,
                'size' => strlen($binary),
            ];
            if ($wantBinary) {
                $info['binary'] = $binary;
            }
            if ($saveDir !== null) {
                $target = $this->security->buildSavePath($saveDir, $info['name']);
                try {
                    FileGuard::writeReadOnly($target, $binary);
                } catch (\RuntimeException $exception) {
                    throw new WriteException($exception->getMessage(), 0, $exception);
                }
                $info['saved_path'] = $target;
            }
            unset($binary);
            $results[] = $info;
        }

        return $results;
    }

    /**
     * 读取工作簿全部嵌入附件的扁平清单（需先启用 attachments => true）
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
     *   - `csv`（array|null，默认 null）：CSV 解析选项：delimiter/encoding/bom 等
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析 xl/embeddings 附件
     *   - `attachment_binary`（bool，默认 false）：附件是否携带二进制
     *   - `attachment_path`（string|null，默认 null）：附件落盘目录（0444 只读）
     *   - `security`（Security|array|null，默认 null）：安全校验器实例或选项
     *
     * @return list<array<string,mixed>>
     */
    public static function attachments(string $filePath, array $options = []): array
    {
        $options['attachments'] = true;
        $data = self::read($filePath, $options);
        $all = [];
        foreach ($data as $sheet) {
            foreach ($sheet['attachments'] ?? [] as $attachment) {
                $all[] = $attachment;
            }
        }

        return $all;
    }

}
