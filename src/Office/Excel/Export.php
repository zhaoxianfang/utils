<?php

/**
 * ============================================================================
 * Excel / WPS 表格导出工具类
 * ============================================================================
 *
 * 纯 PHP 实现，使用共享 ZipWriter 在内存中直接打包 OOXML（xlsx），
 * 不产生服务器临时文件、无需 zip 扩展，也不依赖 PhpSpreadsheet 等任何第三方组件。
 *
 * 核心能力：
 * - 多工作表（sheet）导出
 * - 合并单元格（A1:D1 形式）
 * - 数组数据写入，自动识别字符串、数字、布尔、日期时间
 * - 列宽/行高、表头与区域样式、数字格式、冻结窗格、自动筛选
 * - 条件格式、数据验证、超链接、批注、隐藏行列、工作表保护与打印设置
 * - 单元格内嵌图片（Microsoft 365 richValue 与 WPS DISPIMG 两种原生模式），
 *   另保留标准 OOXML oneCellAnchor 浮动图片模式用于跨软件兼容
 * - 浏览器下载导出与保存到服务器本地
 * - 生成的 xlsx 可被 WPS 表格与 Microsoft Office Excel 正常打开
 *
 * @package     zxf\Utils\Office\Excel
 * @link        https://github.com/zhaoxianfang/utils
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use DateTimeInterface;
use InvalidArgumentException;
use zxf\Utils\Office\Excel\Exception\ExcelException;
use zxf\Utils\Office\Excel\Exception\InvalidFormatException;
use zxf\Utils\Office\Excel\Exception\LimitExceededException;
use zxf\Utils\Office\Excel\Exception\WriteException;
use zxf\Utils\Office\FileGuard;
use zxf\Utils\Office\OfficeUtil;
use zxf\Utils\Office\ZipWriter;

/**
 * Excel / WPS 表格导出工具类
 *
 * 典型用法（一行式快捷接口）：
 * ```php
 * // 保存到本地：图片自动嵌入单元格内
 * Export::saveAs('/path/report.xlsx', [
 *     '资产清单' => [
 *         'rows' => [['序号', '名称', '照片'], [1, '笔记本', null]],
 *         'merge' => ['A1:C1'],
 *         'images' => ['C2' => '/Users/aha/图片/8.png'],
 *     ],
 *     '汇总' => [['合计', 100]],
 * ]);
 *
 * // 浏览器直接下载
 * Export::downloadAs('资产清单.xlsx', ['资产清单' => $rows]);
 *
 * // 链式接口：细粒度控制
 * Export::make()
 *     ->setImageMode(Export::IMAGE_MODE_WPS)
 *     ->addSheet('资产清单', $rows, ['merge' => ['A1:C1'], 'widths' => ['A' => 8]])
 *     ->save('/path/report.xlsx');
 * ```
 *
 * @package zxf\Utils\Office\Excel
 */
final class Export
{
    /** @var string SpreadsheetML 主命名空间 */
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    /** @var string Office Document 关系命名空间 */
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @var string 包关系命名空间 */
    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** @var string 包内容类型命名空间 */
    private const NS_CONTENT = 'http://schemas.openxmlformats.org/package/2006/content-types';

    /** @var string 电子表格绘图命名空间（xdr） */
    private const NS_XDR = 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing';

    /** @var string DrawingML 主命名空间（a） */
    private const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    /** @var string WPS 单元格图片自定义数据命名空间（etc） */
    private const NS_ETC = 'http://www.wps.cn/officeDocument/2017/etCustomData';
    /** WPS 私有工作簿关系类型：指向 xl/cellimages.xml，缺失时 WPS 会丢弃整个单元格图片库 */
    private const WPS_CELLIMAGE_REL_TYPE = 'http://www.wps.cn/officeDocument/2020/cellImage';

    /** @var string Microsoft 365 富数据命名空间（2017 richdata） */
    private const NS_RICH_DATA = 'http://schemas.microsoft.com/office/spreadsheetml/2017/richdata';

    /** @var string Microsoft 365 富值关系命名空间（2022 richvaluerel） */
    private const NS_RICH_VALUE_REL = 'http://schemas.microsoft.com/office/spreadsheetml/2022/richvaluerel';

    /** @var string 图片导出模式：Microsoft Excel 365/2024 单元格内嵌图片（richValue 置入单元格，默认） */
    public const IMAGE_MODE_EXCEL = 'excel';

    /** @var string 图片导出模式：WPS 单元格内嵌图片（DISPIMG + cellimages.xml） */
    public const IMAGE_MODE_WPS = 'wps';

    /** @var string 图片导出模式：标准 OOXML 浮动图片（oneCellAnchor drawing，跨软件兼容） */
    public const IMAGE_MODE_DRAWING = 'drawing';

    /** @var int 96 DPI 下每像素对应的 EMU 数（OOXML 绘图长度单位） */
    private const EMU_PER_PIXEL = 9525;

    /** @var int 单张图片字节上限（10MB），防止误把超大文件打包进 xlsx */
    private const MAX_IMAGE_BYTES = 10485760;

    /** @var int 工作簿图片总数上限 */
    private const MAX_IMAGE_COUNT = 100;

    /** @var array<string,string> 图片扩展名 => MIME 类型（magic bytes 白名单） */
    private const IMAGE_MIME = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'gif' => 'image/gif',
        'bmp' => 'image/bmp',
        'webp' => 'image/webp',
    ];

    /** @var array<int,array{name:string,rows:array,options:array<string,mixed>}> 工作表集合 */
    private array $sheets = [];

    /** @var array<int,string> 共享字符串表 */
    private array $sharedStrings = [];

    /** @var array<string,int> 字符串 => 共享字符串索引 */
    private array $sharedStringIndex = [];

    /** @var array<string,array{index:int,extension:string,data:string}> 媒体去重表，键为 sha256 */
    private array $exportMedia = [];

    /** @var array<int,list<array{col:int,row:int,mediaKey:string,cx:int,cy:int,name:string,rId:string,wpsId:string}>> 各工作表图片锚点 */
    private array $sheetImages = [];

    /** @var array<int,list<array{cell:string,row:int,col:int,part:string,name:string,prog_id:string,size:int,rId:string}>> 各工作表嵌入附件 */
    private array $sheetAttachments = [];

    /** @var array<string,string> 附件部件路径 => 原始二进制（按 SHA-256 去重，多次构建幂等） */
    private array $attachmentBinaries = [];

    /** @var array<string,int> 附件 SHA-256 => 嵌入序号 */
    private array $attachmentHashes = [];

    /** @var array<string,int> 允许嵌入的附件扩展名白名单（拒绝脚本/可执行/压缩包） */
    private const ATTACHMENT_EXTENSIONS = [
        'pdf', 'txt', 'md', 'csv', 'json', 'xml', 'log',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'png', 'jpg', 'jpeg', 'gif', 'bmp', 'webp',
    ];

    /** @var array<int,array<string,string>> WPS 模式下「单元格坐标 => DISPIMG 图片 ID」映射 */
    private array $wpsImageCells = [];

    /** @var array<int,array<string,int>> Microsoft 365 模式下「单元格坐标 => vm 元数据序号」映射 */
    private array $richValueImageCells = [];

    /** @var string 图片导出模式（默认 excel = Microsoft 365 单元格内嵌） */
    private string $imageMode = self::IMAGE_MODE_EXCEL;

    /** @var string 默认下载文件名 */
    private string $fileName = 'export.xlsx';

    /** @var string 文档作者 */
    private string $creator = 'zxf/utils';

    /** @var array<int,array{font:int,fill:int,border:int,numFmt:int,alignment:array<string,string>}> 单元格样式表（cellXfs） */
    private array $styleXfs = [];

    /** @var array<string,int> 样式签名 => cellXfs 索引 */
    private array $styleIndex = [];

    /** @var array<string,int> 解析后 XF 签名 => cellXfs 索引（用于等价样式去重） */
    private array $xfIndex = [];

    /** @var array<int,array<string,mixed>> 字体表 */
    private array $styleFonts = [];

    /** @var array<string,int> 字体签名 => 索引 */
    private array $fontIndex = [];

    /** @var array<int,array<string,mixed>> 填充表 */
    private array $styleFills = [];

    /** @var array<string,int> 填充签名 => 索引 */
    private array $fillIndex = [];

    /** @var array<int,array<string,mixed>> 边框表 */
    private array $styleBorders = [];

    /** @var array<string,int> 边框签名 => 索引 */
    private array $borderIndex = [];

    /** @var array<int,string> 自定义数字格式表（numFmtId >= 164） */
    private array $customNumFmts = [];

    /** @var array<string,int> 格式代码 => numFmtId */
    private array $numFmtIndex = [];

    /** @var array<int,array<string,mixed>> 条件格式 dxf 表 */
    private array $dxfs = [];

    /** @var array<string,int> dxf 签名 => 索引 */
    private array $dxfIndex = [];

    /** @var array<string,mixed> 工作簿文档属性（title/subject/creator/keywords/description/category/company） */
    private array $properties = [];

    /** @var array<int,array<string,mixed>> 工作簿级定义名称 */
    private array $globalDefinedNames = [];

    /** @var string 工作簿公式计算属性 XML */
    private string $calcPrXml = '<calcPr calcId="0"/>';

    /** @var int 输出单元格总数上限（0 不限制） */
    private int $maxOutputCells = 0;

    /** @var int 输出文件字节上限（0 不限制） */
    private int $maxOutputBytes = 0;

    /** @var array<string,string> 写出时被标记的 medium 级公式：单元格引用 => 原因 */
    private array $flaggedFormulas = [];

    /** @var array<string,array{0:int,1:int,2:int,3:int}|null> 区域边界解析缓存 */
    private array $rangeBoundsCache = [];

    /** @var list<array<string,mixed>>|null 展平图片列表缓存 */
    private ?array $flattenedImagesCache = null;

    /** @var ?Formula 纯内存公式求值器（用于写入公式缓存值，杜绝公式表达式泄漏） */
    private ?Formula $formulaEngine = null;

    /** @var bool 是否自动计算并写入公式缓存值（默认开启） */
    private bool $evaluateFormulas = true;

    /** @var bool 工作簿级公式开关：开启后所有工作表均可把以 = 开头的文本写为公式（默认关闭防注入） */
    private bool $formulasEnabled = false;

    /**
     * 静态工厂
     *
     * @return static 当前实例（链式调用）
     */
    public static function make(): static
    {
        return new static;
    }

    /**
     * 一行式导出到文件（默认图片嵌入单元格内）
     *
     * $sheets 支持两种写法：
     * - ['表名' => $rows]（仅数据）
     * - ['表名' => ['rows' => $rows, 'merge' => [...], 'images' => ['C2' => '/a.png'], ...]]
     *
     * @param  string  $path  目标文件路径
     * @param  array<string,mixed>  $sheets  工作表集合
     * @param  array<string,mixed>  $options  全局选项：image_mode / file_name / creator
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
     * @return string 实际写入的绝对路径
     */
    public static function saveAs(string $path, array $sheets, array $options = []): string
    {
        return self::fromArray($sheets, $options)->save($path);
    }

    /**
     * 一行式浏览器下载（CLI 下自动落盘并提示）
     *
     * @param  string  $fileName  下载文件名
     * @param  array<string,mixed>  $sheets  工作表集合，格式同 saveAs()
     * @param  array<string,mixed>  $options  全局选项，格式同 saveAs()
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
     */
    public static function downloadAs(string $fileName, array $sheets, array $options = []): void
    {
        $options['file_name'] = $fileName;
        self::fromArray($sheets, $options)->download($fileName);
    }

    /**
     * 一行式生成 xlsx 二进制字符串
     *
     * @param  array<string,mixed>  $sheets  工作表集合，格式同 saveAs()
     * @param  array<string,mixed>  $options  全局选项，格式同 saveAs()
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
        return self::fromArray($sheets, $options)->output();
    }

    /**
     * 将简洁数组声明转换为链式导出实例
     *
     * @param  array<string,mixed>  $sheets
     * @param  array<string,mixed>  $options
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
     * @return static 当前实例（链式调用）
     */
    private static function fromArray(array $sheets, array $options = []): static
    {
        $instance = static::make();
        if (isset($options['image_mode'])) {
            $instance->setImageMode((string) $options['image_mode']);
        }
        if (isset($options['file_name'])) {
            $instance->setFileName((string) $options['file_name']);
        }
        if (isset($options['creator'])) {
            $instance->setCreator((string) $options['creator']);
        }
        if (isset($options['properties']) && is_array($options['properties'])) {
            $instance->setProperties($options['properties']);
        }
        if (isset($options['defined_names']) && is_array($options['defined_names'])) {
            $instance->setDefinedNames($options['defined_names']);
        }
        if (isset($options['calc_mode']) || isset($options['iterate'])) {
            $instance->setCalcMode(
                (string) ($options['calc_mode'] ?? 'auto'),
                (bool) ($options['full_calc_on_load'] ?? true),
                (bool) ($options['iterate'] ?? false),
                (int) ($options['iterate_count'] ?? 100),
                (float) ($options['iterate_delta'] ?? 0.001)
            );
        }
        if (isset($options['evaluate_formulas'])) {
            $instance->setEvaluateFormulas((bool) $options['evaluate_formulas']);
        }
        if (isset($options['formulas']) && is_bool($options['formulas'])) {
            $instance->setFormulas($options['formulas']);
        }
        if (isset($options['max_cells']) || isset($options['max_bytes'])) {
            $instance->setLimits((int) ($options['max_cells'] ?? 0), (int) ($options['max_bytes'] ?? 0));
        }
        foreach ($sheets as $name => $definition) {
            if (is_array($definition) && array_key_exists('rows', $definition)) {
                $sheetOptions = $definition;
                unset($sheetOptions['rows']);
                $instance->addSheet((string) $name, $definition['rows'], $sheetOptions);
            } else {
                $instance->addSheet((string) $name, is_array($definition) ? $definition : [$definition]);
            }
        }

        return $instance;
    }

    /**
     * 添加工作表
     *
     * 选项键：
     * - merge: array             合并单元格区域，如 ['A1:D1','A2:A5']
     * - widths: array            列宽，如 ['A'=>20,'B:C'=>30] 或 [20,30]
     * - rowHeights: array        行高，如 [1=>30,'2:5'=>22]
     * - header: bool             首行是否为表头（加粗），默认 false
     * - freeze: string           冻结窗格单元格，如 'A2'、'B2'
     * - autofilter: string       自动筛选区域，如 'A1:D10'
     * - formulas: bool           是否把以 = 开头的字符串写为公式，默认 false（防公式注入）
     * - images: array            单元格图片，极简写法 ['C2'=>'/a.png'] 或
     *                            ['C2'=>['path'=>'/a.png','width'=>80,'alt'=>'说明']]；
     *                            兼容列表写法 [['cell'=>'B2','data'=>$binary,'name'=>'a.png']]
     * - styles: array            区域样式，如 ['A1:F1'=>['bold'=>true,'fill'=>'4472C4','color'=>'FFFFFF']]，
     *                            支持 bold/italic/font_size/font/color/fill/align/valign/wrap/border/format
     * - numberFormats: array     数字格式，如 ['C2:C10'=>'#,##0.00','E2:E10'=>'yyyy-mm-dd']
     * - conditionalFormats: array 条件格式，每项 ['range'=>'B2:B10','type'=>'cellIs',
     *                            'operator'=>'greaterThan','formula'=>'100','fill'=>'FFC7CE']
     * - dataValidations: array   数据验证，每项 ['range'=>'B2:B10','type'=>'list','formula1'=>'"是,否"']
     * - hyperlinks: array        超链接，如 ['A2'=>'https://example.com']
     * - comments: array          单元格批注，如 ['C2'=>'审核说明']
     * - hiddenRows: array        隐藏行号，如 [5,6] 或 '5:6'
     * - hiddenCols: array        隐藏列，如 ['D'] 或 ['D:E']
     * - hidden: bool             是否隐藏工作表
     * - tabColor: string         工作表标签颜色（6 位 RGB，如 'FF0000'）
     * - protect: bool|string     工作表保护，true 或密码字符串
     * - printTitleRows: string   打印重复标题行，如 '1:1'
     * - printArea: string        打印区域，如 'A1:F20'
     * - pageOrientation: string  页面方向 'portrait' 或 'landscape'
     *
     * @param  string  $name  工作表名称
     * @param  array<int,mixed>  $rows  二维数组，每行可为数组或单个标量
     * @param  array<string,mixed>  $options  工作表选项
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
     * @return $this
     */
    public function addSheet(string $name, array $rows, array $options = []): static
    {
        $usedNames = array_column($this->sheets, 'name');
        $safeName = Cell::sanitizeSheetName($name);
        // 名称冲突时追加 _2、_3 ... 后缀；必须先为后缀预留字符空间再截断，
        // 否则当名称已达 31 字符上限时，截断会把后缀吃掉导致候选名恒等于 baseName 而死循环。
        if (in_array($safeName, $usedNames, true)) {
            $baseName = $safeName;
            $suffix = 2;
            do {
                $suffixText = '_'.$suffix;
                $reserved = 31 - strlen($suffixText);
                $candidate = mb_substr($baseName, 0, $reserved, 'UTF-8').$suffixText;
                $suffix++;
            } while (in_array($candidate, $usedNames, true));
            $safeName = $candidate;
        }

        $this->sheets[] = [
            'name' => $safeName,
            'rows' => array_values($rows),
            'options' => $options,
        ];

        return $this;
    }

    /**
     * addSheet 的别名
     *
     * @param  string  $name  工作表名称
     * @param  array<int,mixed>  $rows  数据
     * @param  array<string,mixed>  $options  选项
     * @return $this
     */
    public function sheet(string $name, array $rows, array $options = []): static
    {
        return $this->addSheet($name, $rows, $options);
    }

    /**
     * 给最后添加的工作表设置合并单元格
     *
     * @param  string ...$refs  合并区域，如 'A1:D1'
     * @return $this
     */
    public function merge(string ...$refs): static
    {
        $index = count($this->sheets) - 1;
        if ($index < 0) {
            throw new ExcelException('请先添加工作表再设置合并单元格');
        }
        $merges = $this->sheets[$index]['options']['merge'] ?? [];
        foreach ($refs as $ref) {
            if ($ref !== '' && ! in_array($ref, $merges, true)) {
                $merges[] = $ref;
            }
        }
        $this->sheets[$index]['options']['merge'] = $merges;

        return $this;
    }

    /**
     * 给最后添加的工作表设置列宽
     *
     * @param  array<int|string,int|float>  $widths  列宽映射
     * @return $this
     */
    public function setWidths(array $widths): static
    {
        $index = count($this->sheets) - 1;
        if ($index < 0) {
            throw new ExcelException('请先添加工作表再设置列宽');
        }
        $this->sheets[$index]['options']['widths'] = $widths;

        return $this;
    }

    /**
     * 给最后添加的工作表插入一张图片（从本地文件路径读取）
     *
     * 图片格式由 magic bytes 判定，仅支持 PNG/JPEG/GIF/BMP/WebP；
     * 尺寸默认按图片原始像素（96 DPI），可通过 width/height 显式指定（像素）。
     *
     * @param  string  $cell  锚点单元格，如 'B2'
     * @param  string  $path  图片文件路径
     * @param  int|null  $width  显示宽度（像素），为空时取图片原始宽度
     * @param  int|null  $height  显示高度（像素），为空时取图片原始高度
     * @return $this
     */
    public function addImage(string $cell, string $path, ?int $width = null, ?int $height = null): static
    {
        $index = count($this->sheets) - 1;
        if ($index < 0) {
            throw new ExcelException('请先添加工作表再插入图片');
        }
        $this->sheets[$index]['options']['images'][] = [
            'cell' => $cell,
            'path' => $path,
            'width' => $width,
            'height' => $height,
        ];

        return $this;
    }

    /**
     * 给最后添加的工作表插入一张图片（从二进制字符串写入）
     *
     * @param  string  $cell  锚点单元格，如 'B2'
     * @param  string  $data  图片二进制内容
     * @param  int|null  $width  显示宽度（像素），为空时取图片原始宽度
     * @param  int|null  $height  显示高度（像素），为空时取图片原始高度
     * @return $this
     */
    public function addImageData(string $cell, string $data, ?int $width = null, ?int $height = null): static
    {
        $index = count($this->sheets) - 1;
        if ($index < 0) {
            throw new ExcelException('请先添加工作表再插入图片');
        }
        $this->sheets[$index]['options']['images'][] = [
            'cell' => $cell,
            'data' => $data,
            'width' => $width,
            'height' => $height,
        ];

        return $this;
    }

    /**
     * 给最后添加的工作表嵌入一个安全附件（OLE Package，Excel / WPS 均支持双击打开）
     *
     * 仅接受白名单扩展名（文档/文本/图片），单文件 ≤ 20MB；内容按 SHA-256 去重后
     * 写入 xl/embeddings/oleObjectN.bin，并在锚点单元格绘制 VML 图标。
     * 导入侧默认拒绝嵌入对象，须显式 ['attachments' => true] 才解析。
     *
     * @param  string  $cell  锚点单元格，如 'D2'
     * @param  string|array<string,mixed>  $attachment  文件路径或 ['path'=>…, 'name'=>…, 'prog_id'=>…]
     * @param  array<string,mixed>  $options  附加选项（name/prog_id）
     * @return static 当前实例（链式调用）
     */
    public function addAttachment(string $cell, string|array $attachment, array $options = []): static
    {
        $index = count($this->sheets) - 1;
        if ($index < 0) {
            throw new ExcelException('请先添加工作表再嵌入附件');
        }
        if (is_string($attachment)) {
            $attachment = ['path' => $attachment];
        }
        $spec = array_merge($options, $attachment);
        $path = (string) ($spec['path'] ?? '');
        if ($path === '' || str_contains($path, "\0") || ! is_file($path)) {
            throw new InvalidArgumentException('附件文件不存在或路径非法');
        }
        $name = (string) ($spec['name'] ?? basename($path));
        if ($name === '' || preg_match('/[\\\\\/:*?"<>|\x00-\x1F]/', $name) === 1) {
            throw new InvalidArgumentException('附件名称包含非法字符');
        }
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if (! in_array($extension, self::ATTACHMENT_EXTENSIONS, true)) {
            throw new InvalidArgumentException("不允许嵌入的附件类型：.{$extension}");
        }
        $binary = @file_get_contents($path);
        if ($binary === false || $binary === '') {
            throw new InvalidArgumentException("无法读取附件内容：{$path}");
        }
        if (strlen($binary) > 20971520) {
            throw new LimitExceededException('附件超过 20MB 上限');
        }
        $parsed = Cell::parseRef($cell);
        if ($parsed === null) {
            throw new InvalidArgumentException("附件锚点单元格坐标非法：{$cell}");
        }
        $hash = hash('sha256', $binary);
        if (! isset($this->attachmentHashes[$hash])) {
            $part = 'xl/embeddings/oleObject'.(count($this->attachmentHashes) + 1).'.bin';
            $this->attachmentHashes[$hash] = count($this->attachmentHashes) + 1;
            $this->attachmentBinaries[$part] = $binary;
        }
        $part = 'xl/embeddings/oleObject'.$this->attachmentHashes[$hash].'.bin';
        // 关系 ID 按当前工作表的附件锚点序号递增，避免同内容附件共享哈希序号导致 rels 中 rId 重复
        $anchorOrder = count($this->sheetAttachments[$index] ?? []) + 1;
        $this->sheetAttachments[$index][] = [
            'cell' => $parsed['ref'],
            'row' => $parsed['row'],
            'col' => $parsed['col'],
            'part' => $part,
            'name' => $name,
            'prog_id' => (string) ($spec['prog_id'] ?? 'Package'),
            'size' => strlen($binary),
            'rId' => 'rIdOle'.$anchorOrder,
        ];
        unset($binary);

        return $this;
    }

    /**
     * 设置下载文件名
     *
     * @param  string  $fileName  文件名
     * @return $this
     */
    public function setFileName(string $fileName): static
    {
        $name = Cell::sanitizeFileName($fileName);
        if ($name === '') {
            throw new InvalidArgumentException('文件名不能为空');
        }
        $this->fileName = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'xlsx' ? $name : $name.'.xlsx';

        return $this;
    }

    /**
     * 设置文档作者
     *
     * @param  string  $creator  参数 creator
     * @return $this
     */
    public function setCreator(string $creator): static
    {
        $this->creator = $creator;

        return $this;
    }

    /**
     * 设置图片写入模式
     *
     * - excel（默认）：Microsoft Excel 365/2024「置入单元格」原生图片（richValue 链路），
     *   图片作为单元格内容、随单元格缩放；2021 及更早版本会显示 #VALUE! 兜底值
     * - wps：WPS 表格「嵌入单元格」原生图片（=_xlfn.DISPIMG("ID_xxx",1) + xl/cellimages.xml）
     * - drawing：标准 OOXML oneCellAnchor 浮动图片，Excel / WPS / openpyxl 全版本可见，
     *   但图片浮于单元格上方，不属于单元格内容
     *
     * @param  string  $mode  self::IMAGE_MODE_EXCEL / IMAGE_MODE_WPS / IMAGE_MODE_DRAWING
     * @return $this
     */
    public function setImageMode(string $mode): static
    {
        if (! in_array($mode, [self::IMAGE_MODE_EXCEL, self::IMAGE_MODE_WPS, self::IMAGE_MODE_DRAWING], true)) {
            throw new InvalidArgumentException('图片模式仅支持 excel / wps / drawing');
        }
        $this->imageMode = $mode;

        return $this;
    }

    /**
     * 设置工作簿文档属性（title / subject / creator / keywords / description / category / company / manager）
     *
     * @param  array<string,mixed>  $properties
     * @return $this
     */
    public function setProperties(array $properties): static
    {
        $this->properties = $properties;
        if (isset($properties['creator']) && is_string($properties['creator']) && $properties['creator'] !== '') {
            $this->creator = $properties['creator'];
        }

        return $this;
    }

    /**
     * 添加工作簿级定义名称（如 ['税率' => 'Sheet1!$B$2', '数据区' => 'Sheet1!$A$1:$D$20']）
     *
     * @param  array<string,string>  $definedNames
     * @return $this
     */
    public function setDefinedNames(array $definedNames): static
    {
        $this->globalDefinedNames = [];
        foreach ($definedNames as $name => $reference) {
            if (is_string($name) && $name !== '' && is_string($reference) && $reference !== '') {
                $this->globalDefinedNames[] = ['name' => $name, 'value' => $reference];
            }
        }

        return $this;
    }

    /**
     * 设置公式计算模式（auto / manual）、打开时是否全量重算与迭代计算参数
     *
     * 迭代计算适用于循环引用与数值求解（如 IRR / RATE 类迭代模型）。
     *
     * @param  string  $mode  计算模式：auto / manual，默认 'auto'
     * @param  bool  $fullCalcOnLoad  打开时是否全量重算，默认 true
     * @param  bool  $iterate  是否启用迭代计算，默认 false
     * @param  int  $iterateCount  最大迭代次数（1..1000），默认 100
     * @param  float  $iterateDelta  收敛误差（>0），默认 0.001
     * @return $this
     */
    public function setCalcMode(
        string $mode = 'auto',
        bool $fullCalcOnLoad = true,
        bool $iterate = false,
        int $iterateCount = 100,
        float $iterateDelta = 0.001
    ): static {
        $calcMode = strtolower($mode) === 'manual' ? 'manual' : 'auto';
        $this->calcPrXml = '<calcPr calcId="191029" calcMode="'.$calcMode.'"'
            .($fullCalcOnLoad ? ' fullCalcOnLoad="1"' : '')
            .($iterate ? ' iterate="1" iterateCount="'.max(1, min(1000, $iterateCount)).'"'
                .' iterateDelta="'.($iterateDelta > 0 ? $iterateDelta : 0.001).'"' : '')
            .'/>';

        return $this;
    }

    /**
     * 设置是否自动计算并写入公式缓存值（默认 true）。
     *
     * 关闭后仅写入 <f> 而不写 <v>，会让不支持公式计算的读取器看到空值；
     * 仅在明确需要由外部引擎填入缓存值时使用。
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
     * 工作簿级公式开关：开启后各工作表以 = 开头的文本统一写为 <f> 公式并计算 <v> 缓存值。
     *
     * 默认关闭以防公式注入；单表可通过 options['formulas'] => true/false 覆盖全局设置。
     * 高危公式（DDE/XLM 等）仍由 guardFormulaSafety() 拦截，不受此开关影响。
     *
     * @param  bool  $enabled  是否开启
     * @return $this
     */
    public function setFormulas(bool $enabled = true): static
    {
        $this->formulasEnabled = $enabled;

        return $this;
    }

    /**
     * 判定指定工作表是否启用「文本转公式」。
     *
     * @param  array<string,mixed>  $options  工作表选项
     * @return bool 是否启用
     */
    private function sheetFormulasEnabled(array $options): bool
    {
        if (isset($options['formulas']) && is_bool($options['formulas'])) {
            return $options['formulas'];
        }

        return $this->formulasEnabled;
    }

    /**
     * 设置导出资源上限（防止超大数组或过多图片耗尽内存）
     *
     * @param  int  $maxCells  允许写入的最大单元格数量（0 不限制）
     * @param  int  $maxBytes  允许生成的最大 xlsx 字节数（0 不限制）
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `max_cells`（int，默认 0）：导出单元格总数上限，0 使用默认
     *   - `max_bytes`（int，默认 0）：导出字节上限，0 使用默认
     *
     * @return $this
     */
    public function setLimits(int $maxCells = 0, int $maxBytes = 0): static
    {
        $this->maxOutputCells = max(0, $maxCells);
        $this->maxOutputBytes = max(0, $maxBytes);

        return $this;
    }

    /**
     * 生成 xlsx 二进制字符串
     *
     * @return string 字符串结果
     */
    public function output(): string
    {
        $this->assertHasSheets();

        return $this->buildBinary();
    }

    /**
     * 保存 xlsx 到服务器本地
     *
     * @param  string  $path  目标路径（含文件名）
     * @return string 实际保存路径
     */
    public function save(string $path): string
    {
        $this->assertHasSheets();
        // PHP 8.6 起 dirname/copy 遇 NUL 抛 ValueError 且 @ 无法抑制，前置检查保持一致
        if (str_contains($path, "\0")) {
            throw new InvalidArgumentException('导出路径包含非法的 NUL 字节');
        }
        // 扩展名安全白名单：产出的是 OOXML ZIP 包，非 xlsx/xlsm 扩展名（如用户传入
        // .php/.html，常见于"文件名可控 → 落盘"链路）一律改写为原名 + .xlsx，
        // 防止把本类库当任意文件写入原语使用（与 Word Export::save 同策略）
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension !== 'xlsx' && $extension !== 'xlsm') {
            $path .= '.xlsx';
        }
        $directory = dirname($path);
        // 落盘安全（先于建目录，避免对系统目录发起 mkdir）：拒绝系统关键目录
        try {
            FileGuard::assertSafeTarget($path);
        } catch (\RuntimeException $guardException) {
            throw new WriteException($guardException->getMessage(), 0, $guardException);
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new WriteException("无法创建导出目录：{$directory}");
        }
        FileGuard::assertDiskBudget($directory);

        // 纯内存生成后原子落盘（防 TOCTOU 与部分写入，0444 只读）
        $binary = $this->buildBinary();
        try {
            FileGuard::writeReadOnly($path, $binary);
        } catch (\RuntimeException $exception) {
            throw new WriteException($exception->getMessage(), 0, $exception);
        }
        // 写后复核文件真实存在且非空，避免磁盘写缓存或权限导致的静默失败
        clearstatcache(true, $path);
        if (! is_file($path)) {
            throw new WriteException("表格已写入但目标文件不存在：{$path}");
        }
        $size = @filesize($path);
        if ($size === false || $size <= 0) {
            throw new WriteException("表格已写入但目标文件为空：{$path}");
        }

        return $path;
    }

    /**
     * 输出到浏览器下载
     *
     * Web 环境：发送 HTTP 头后把 xlsx 二进制输出到响应体。
     * CLI 环境：没有"浏览器下载"语义，readfile 只会把压缩包二进制打到终端，
     * 既不落盘也不报错。因此 CLI 下改为落盘到当前工作目录，并向 STDERR 明确提示，
     * 避免"看似成功、既无文件也无报错"的困惑。需要指定路径时请直接使用 save()。
     *
     * @param  string|null  $fileName  下载文件名，为空时使用 setFileName() 设置的值
     */
    public function download(?string $fileName = null): void
    {
        $this->assertHasSheets();
        $name = Cell::sanitizeFileName($fileName !== null && $fileName !== '' ? $fileName : $this->fileName);
        if ($name === '') {
            // 文件名被清洗为空时兜底，避免生成 ".xlsx" 这类隐藏文件
            $name = 'export.xlsx';
        }
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'xlsx') {
            $name .= '.xlsx';
        }

        // 纯内存生成：Web 环境直接输出响应体，零服务器临时文件
        $binary = $this->buildBinary();
        if (PHP_SAPI === 'cli') {
            $directory = getcwd() ?: sys_get_temp_dir();
            $target = Response::saveCli($binary, $name, $directory);
            fwrite(STDERR, "检测到 CLI 环境，download() 已改为保存文件：{$target}（".strlen($binary)." 字节）\n");

            return;
        }
        if (headers_sent()) {
            throw new WriteException('HTTP 响应头已发送，无法输出表格下载内容');
        }
        foreach ((new Response($binary, $name, Response::MIME_XLSX))->headers() as $headerName => $headerValue) {
            header($headerName.': '.$headerValue, true);
        }
        echo $binary;
    }

    /* ------------------------------------------------------------------------
     * OOXML 打包
     * ---------------------------------------------------------------------- */

    /**
     * 纯内存构建完整 xlsx 二进制（零临时文件）
     *
     * @return string xlsx 二进制内容
     */
    private function buildBinary(): string
    {
        $this->resetStrings();
        $this->resetStyles();
        $this->normalizeImages();
        $this->initFormulaEngine();

        $zip = new ZipWriter;
        $zip->add('[Content_Types].xml', $this->buildContentTypes());
        $zip->add('_rels/.rels', $this->buildRootRels());
        $zip->add('docProps/app.xml', $this->buildAppProperties());
        $zip->add('docProps/core.xml', $this->buildCoreProperties());
        $zip->add('xl/workbook.xml', $this->buildWorkbook());
        $zip->add('xl/_rels/workbook.xml.rels', $this->buildWorkbookRels());

        // 逐表构建并立即写入压缩包，避免把所有工作表的 XML 同时常驻内存；
        // buildSheet 会按需注册共享字符串与样式，故 sharedStrings.xml / styles.xml 在循环之后写入。
        foreach ($this->sheets as $index => $sheet) {
            $drawingRid = $this->imageMode === self::IMAGE_MODE_DRAWING && ($this->sheetImages[$index] ?? []) !== []
                ? 'rId1' : null;
            $zip->add('xl/worksheets/sheet'.($index + 1).'.xml', $this->buildSheet($sheet, $index, $drawingRid));
            $sheetRels = $this->buildExtraSheetRels($index);
            if ($sheetRels !== '') {
                $zip->add('xl/worksheets/_rels/sheet'.($index + 1).'.xml.rels', $sheetRels);
            }
            $hasComments = ! empty($this->sheets[$index]['options']['comments']) && is_array($this->sheets[$index]['options']['comments']);
            $hasAttachments = ($this->sheetAttachments[$index] ?? []) !== [];
            if ($hasComments) {
                $zip->add('xl/comments'.($index + 1).'.xml', $this->buildCommentsXml($this->sheets[$index]['options']));
            }
            if ($hasComments || $hasAttachments) {
                $zip->add('xl/drawings/vmlDrawing'.($index + 1).'.vml', $this->buildVmlDrawingXml($index, $this->sheets[$index]['options']));
            }
        }
        $zip->add('xl/sharedStrings.xml', $this->buildSharedStrings());
        // 样式表须在全部 buildSheet 之后生成（样式按需注册）
        $zip->add('xl/styles.xml', $this->buildStyles());
        foreach ($this->tableDefinitions() as $tableDefinition) {
            $zip->add($tableDefinition['path'], $this->buildTableXml($tableDefinition));
        }

        // 图片媒体与三种承载部件
        foreach ($this->exportMedia as $media) {
            $zip->add('xl/media/image'.$media['index'].'.'.$media['extension'], $media['data']);
        }
        // 嵌入附件二进制与 VML 图标（附件图标纯 PHP 生成，无需 GD）
        if ($this->attachmentBinaries !== []) {
            $zip->add('xl/media/attachment_icon.png', self::attachmentIconPng());
            foreach ($this->attachmentBinaries as $part => $binary) {
                $zip->add($part, $binary);
            }
        }
        if ($this->imageMode === self::IMAGE_MODE_EXCEL) {
            $allImages = $this->flattenImages();
            if ($allImages !== []) {
                $zip->add('xl/metadata.xml', $this->buildRichValueMetadataXml(count($allImages)));
                $zip->add('xl/richData/rdrichvalue.xml', $this->buildRichValueDataXml($allImages));
                $zip->add('xl/richData/rdrichvaluestructure.xml', $this->buildRichValueStructureXml());
                $zip->add('xl/richData/rdRichValueTypes.xml', $this->buildRichValueTypesXml());
                $zip->add('xl/richData/richValueRel.xml', $this->buildRichValueRelXml());
                $zip->add('xl/richData/_rels/richValueRel.xml.rels', $this->buildRichValueRelRelsXml());
            }
        } elseif ($this->imageMode === self::IMAGE_MODE_WPS) {
            $allImages = $this->flattenImages();
            if ($allImages !== []) {
                $zip->add('xl/cellimages.xml', $this->buildWpsCellImagesXml($allImages));
                $zip->add('xl/_rels/cellimages.xml.rels', $this->buildWpsCellImagesRels($allImages));
            }
        } else {
            foreach ($this->sheetImages as $index => $images) {
                if ($images === []) {
                    continue;
                }
                $drawingIndex = $index + 1;
                $zip->add('xl/drawings/drawing'.$drawingIndex.'.xml', $this->buildDrawingXml($images));
                $zip->add('xl/drawings/_rels/drawing'.$drawingIndex.'.xml.rels', $this->buildDrawingRels($images));
            }
        }

        $binary = $zip->archive();
        if ($this->maxOutputBytes > 0 && strlen($binary) > $this->maxOutputBytes) {
            throw new LimitExceededException('导出文件大小超过上限（'.strlen($binary)." > {$this->maxOutputBytes} 字节）");
        }

        return $binary;
    }

    /**
     * 生成纯 PHP 附件图标 PNG（16×16 蓝框，无需 GD 扩展）
     *
     * @return string 字符串结果
     */
    private static function attachmentIconPng(): string
    {
        $width = 16;
        $height = 16;
        $raw = '';
        for ($y = 0; $y < $height; $y++) {
            $raw .= "\x00";
            for ($x = 0; $x < $width; $x++) {
                $raw .= ($x === 0 || $y === 0 || $x === $width - 1 || $y === $height - 1)
                    ? "\x2E\x74\xB5\xFF" : "\xE8\xF1\xFA\xFF";
            }
        }
        $chunk = static fn (string $type, string $data): string =>
            pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
            .$chunk('IDAT', (string) gzcompress($raw, 9))
            .$chunk('IEND', '');
    }

    /**
     * 构建 [Content_Types].xml
     *
     * @return string 字符串结果
     */
    private function buildContentTypes(): string
    {
        $overrides = [
            '/xl/workbook.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
            '/xl/styles.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml',
            '/xl/sharedStrings.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml',
            '/docProps/core.xml' => 'application/vnd.openxmlformats-package.core-properties+xml',
            '/docProps/app.xml' => 'application/vnd.openxmlformats-officedocument.extended-properties+xml',
        ];
        foreach ($this->sheets as $index => $sheet) {
            $overrides['/xl/worksheets/sheet'.($index + 1).'.xml'] = 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml';
            if ($this->imageMode === self::IMAGE_MODE_DRAWING && $this->sheetImages[$index] !== []) {
                $overrides['/xl/drawings/drawing'.($index + 1).'.xml'] = 'application/vnd.openxmlformats-officedocument.drawing+xml';
            }
            $hasComments = ! empty($sheet['options']['comments']) && is_array($sheet['options']['comments']);
            if ($hasComments || ($this->sheetAttachments[$index] ?? []) !== []) {
                $overrides['/xl/drawings/vmlDrawing'.($index + 1).'.vml'] = 'application/vnd.openxmlformats-officedocument.vmlDrawing';
            }
        }
        if ($this->attachmentBinaries !== []) {
            $overrides['/xl/media/attachment_icon.png'] = 'image/png';
        }
        $allImages = $this->flattenImages();
        if ($this->imageMode === self::IMAGE_MODE_WPS && $allImages !== []) {
            $overrides['/xl/cellimages.xml'] = 'application/vnd.wps-officedocument.cellimage+xml';
        }
        if ($this->imageMode === self::IMAGE_MODE_EXCEL && $allImages !== []) {
            $overrides['/xl/metadata.xml'] = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheetMetadata+xml';
            $overrides['/xl/richData/rdrichvalue.xml'] = 'application/vnd.ms-excel.rdrichvalue+xml';
            $overrides['/xl/richData/rdrichvaluestructure.xml'] = 'application/vnd.ms-excel.rdrichvaluestructure+xml';
            $overrides['/xl/richData/rdRichValueTypes.xml'] = 'application/vnd.ms-excel.rdrichvaluetypes+xml';
            $overrides['/xl/richData/richValueRel.xml'] = 'application/vnd.ms-excel.richvaluerel+xml';
        }
        foreach ($this->sheets as $index => $sheet) {
            if (! empty($sheet['options']['comments']) && is_array($sheet['options']['comments'])) {
                $overrides['/xl/comments'.($index + 1).'.xml'] = 'application/vnd.openxmlformats-officedocument.spreadsheetml.comments+xml';
            }
        }
        foreach ($this->tableDefinitions() as $definition) {
            $overrides['/'.$definition['path']] = 'application/vnd.openxmlformats-officedocument.spreadsheetml.table+xml';
        }

        $xml = $this->xmlHeader();
        $xml .= '<Types xmlns="'.self::NS_CONTENT.'">';
        $xml .= '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
        $xml .= '<Default Extension="xml" ContentType="application/xml"/>';
        if ($this->attachmentBinaries !== []) {
            $xml .= '<Default Extension="bin" ContentType="application/vnd.openxmlformats-officedocument.oleObject"/>';
        }
        $usedExtensions = [];
        foreach ($this->exportMedia as $media) {
            $usedExtensions[$media['extension']] = true;
        }
        foreach (array_keys($usedExtensions) as $extension) {
            $xml .= '<Default Extension="'.$extension.'" ContentType="'.self::IMAGE_MIME[$extension].'"/>';
        }
        foreach ($overrides as $partName => $contentType) {
            $xml .= '<Override PartName="'.$partName.'" ContentType="'.$contentType.'"/>';
        }
        $xml .= '</Types>';

        return $xml;
    }

    /**
     * 构建包根关系文件
     *
     * @return string 字符串结果
     */
    private function buildRootRels(): string
    {
        $xml = $this->xmlHeader();
        $xml .= '<Relationships xmlns="'.self::NS_PKG_REL.'">';
        $xml .= '<Relationship Id="rId1" Type="'.self::NS_REL.'/officeDocument" Target="xl/workbook.xml"/>';
        $xml .= '<Relationship Id="rId2" Type="'.self::NS_REL.'/metadata/core-properties" Target="docProps/core.xml"/>';
        $xml .= '<Relationship Id="rId3" Type="'.self::NS_REL.'/extended-properties" Target="docProps/app.xml"/>';
        $xml .= '</Relationships>';

        return $xml;
    }

    /**
     * 构建工作表附加关系（drawing / 外部超链接 / 批注与 VML）
     *
     * @param  int  $index  工作表索引
     * @return string 字符串结果
     */
    private function buildExtraSheetRels(int $index): string
    {
        $sheet = $this->sheets[$index];
        $options = $sheet['options'];
        $rels = [];
        if ($this->imageMode === self::IMAGE_MODE_DRAWING && ($this->sheetImages[$index] ?? []) !== []) {
            $rels[] = '<Relationship Id="rId1" Type="'.self::NS_REL.'/drawing" Target="../drawings/drawing'.($index + 1).'.xml"/>';
        }
        $linkIndex = 0;
        if (isset($options['hyperlinks']) && is_array($options['hyperlinks'])) {
            foreach ($options['hyperlinks'] as $target) {
                if (is_string($target) && $target !== '' && ! str_starts_with($target, '#')) {
                    $rels[] = '<Relationship Id="rIdLink'.(++$linkIndex).'" Type="'.self::NS_REL.'/hyperlink"'
                        .' Target="'.Cell::escapeXml($target).'" TargetMode="External"/>';
                }
            }
        }
        $hasComments = ! empty($options['comments']) && is_array($options['comments']);
        $sheetAttachments = $this->sheetAttachments[$index] ?? [];
        if ($hasComments) {
            $rels[] = '<Relationship Id="rIdComments1" Type="'.self::NS_REL.'/comments" Target="../comments'.($index + 1).'.xml"/>';
        }
        if ($hasComments || $sheetAttachments !== []) {
            $rels[] = '<Relationship Id="rIdVml1" Type="'.self::NS_REL.'/vmlDrawing" Target="../drawings/vmlDrawing'.($index + 1).'.vml"/>';
        }
        if ($sheetAttachments !== []) {
            $rels[] = '<Relationship Id="rIdOleIcon1" Type="'.self::NS_REL.'/image" Target="../media/attachment_icon.png"/>';
            foreach ($sheetAttachments as $attachment) {
                $rels[] = '<Relationship Id="'.$attachment['rId'].'" Type="'.self::NS_REL.'/oleObject"'
                    .' Target="../embeddings/'.basename($attachment['part']).'"/>';
            }
        }
        foreach ($this->tableDefinitionsForSheet($index) as $tableOrder => $definition) {
            $rels[] = '<Relationship Id="rIdTable'.($tableOrder + 1).'" Type="'.self::NS_REL.'/table" Target="../tables/table'.$definition['table_id'].'.xml"/>';
        }
        if ($rels === []) {
            return '';
        }

        return $this->xmlHeader()
            .'<Relationships xmlns="'.self::NS_PKG_REL.'">'.implode('', $rels).'</Relationships>';
    }

    /**
     * 规范化单元格批注配置：支持纯文本或含 author/width/height 的数组
     *
     * @param  array<string,mixed>  $options
     * @return array<string,array{text:string,author:string,width:int,height:int}>
     */
    private function normalizeComments(array $options): array
    {
        $result = [];
        foreach ($options['comments'] ?? [] as $ref => $spec) {
            if (! is_string($ref)) {
                continue;
            }
            $ref = strtoupper(trim($ref));
            if (Cell::parseRef($ref) === null) {
                continue;
            }
            if (is_string($spec)) {
                $text = $spec;
                $author = $this->creator;
                $width = 120;
                $height = 60;
            } elseif (is_array($spec) && is_string($spec['text'] ?? null)) {
                $text = $spec['text'];
                $author = isset($spec['author']) && is_scalar($spec['author'])
                    ? trim((string) $spec['author']) : $this->creator;
                $width = (int) ($spec['width'] ?? 120);
                $height = (int) ($spec['height'] ?? 60);
            } else {
                continue;
            }
            $author = mb_substr($author !== '' ? $author : $this->creator, 0, 64, 'UTF-8');
            $result[$ref] = [
                'text' => $text,
                'author' => $author,
                'width' => max(40, min(800, $width)),
                'height' => max(30, min(600, $height)),
            ];
        }

        return $result;
    }

    /**
     * 构建 xl/commentsN.xml
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildCommentsXml(array $options): string
    {
        $comments = $this->normalizeComments($options);
        $authors = [];
        $authorIds = [];
        $items = '';
        foreach ($comments as $ref => $comment) {
            $author = $comment['author'];
            if (! isset($authorIds[$author])) {
                $authorIds[$author] = count($authors);
                $authors[] = $author;
            }
            $items .= '<comment ref="'.$ref.'" authorId="'.$authorIds[$author].'"><text><r>'
                .'<t xml:space="preserve">'.Cell::escapeXml($comment['text']).'</t></r></text></comment>';
        }
        $authorXml = '';
        foreach ($authors as $author) {
            $authorXml .= '<author>'.Cell::escapeXml($author).'</author>';
        }

        return $this->xmlHeader()
            .'<comments xmlns="'.self::NS_MAIN.'"><authors>'.$authorXml
            .'</authors><commentList>'.$items.'</commentList></comments>';
    }

    /**
     * 构建批注与嵌入附件对应的 VML 绘图锚点（Excel / WPS 显示批注与 OLE 图标所必需）
     *
     * @param  array<string,mixed>  $options
     * @param  int  $sheetIndex  工作表索引
     * @return string 字符串结果
     */
    private function buildVmlDrawingXml(int $sheetIndex, array $options): string
    {
        $shapes = '';
        $shapeId = 1025;
        if (! empty($options['comments']) && is_array($options['comments'])) {
            foreach ($this->normalizeComments($options) as $ref => $comment) {
                $parsed = Cell::parseRef($ref);
                if ($parsed === null) {
                    continue;
                }
                $col = $parsed['col'];
                $row = $parsed['row'];
                $anchor = ($col + 1).', 0, 0, 0, '.($col + 4).', 0, '.($row + 4).', 0';
                $shapes .= '<v:shape id="_x0000_s'.$shapeId++.'" type="#_x0000_t202"'
                    .' style="position:absolute;margin-left:0;margin-top:0;width:'.$comment['width'].'pt;height:'.$comment['height'].'pt;z-index:1;visibility:hidden"'
                    .' fillcolor="#ffffe1" o:insetmode="auto">'
                    .'<v:fill color2="#ffffe1"/><v:shadow on="t" color="black" obscured="t"/>'
                    .'<v:path o:connecttype="none"/><v:textbox style="mso-direction-alt:auto"><div style="text-align:left"></div></v:textbox>'
                    .'<x:ClientData ObjectType="Note"><x:MoveWithCells/><x:SizeWithCells/>'
                    .'<x:Anchor>'.$anchor.'</x:Anchor><x:AutoFill>False</x:AutoFill>'
                    .'<x:Row>'.$row.'</x:Row><x:Column>'.$col.'</x:Column></x:ClientData>'
                    .'</v:shape>';
            }
        }
        $hasOle = ($this->sheetAttachments[$sheetIndex] ?? []) !== [];
        if ($hasOle) {
            foreach ($this->sheetAttachments[$sheetIndex] as $attachment) {
                $col = $attachment['col'];
                $row = $attachment['row'];
                $anchor = ($col + 1).', 0, 0, 0, '.($col + 2).', 0, '.($row + 2).', 0';
                $shapes .= '<v:shape id="_x0000_s'.$shapeId++.'" type="#_x0000_t75"'
                    .' style="width:32px;height:32px;z-index:2" o:ole="">'
                    .'<v:imagedata r:id="rIdOleIcon1" o:title="'.Cell::escapeXml($attachment['name']).'"/>'
                    .'<x:ClientData ObjectType="Ole"><x:MoveWithCells/><x:SizeWithCells/>'
                    .'<x:Anchor>'.$anchor.'</x:Anchor>'
                    .'<x:Row>'.$row.'</x:Row><x:Column>'.$col.'</x:Column></x:ClientData>'
                    .'</v:shape>';
            }
        }

        return '<xml xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office"'
            .' xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns:r="'.self::NS_REL.'">'
            .'<o:shapelayout v:ext="edit"><o:idmap v:ext="edit" data="1"/></o:shapelayout>'
            .'<v:shapetype id="_x0000_t202" coordsize="21600,21600" o:spt="202" path="m,l,21600r21600,l21600,xe">'
            .'<v:stroke joinstyle="miter"/><v:path gradientshapeok="t" o:connecttype="rect"/></v:shapetype>'
            .($hasOle ? '<v:shapetype id="_x0000_t75" coordsize="21600,21600" o:spt="75" o:preferrelative="t" path="m@4@5l@4@11@9@11@9@5xe" filled="f" stroked="f"><v:stroke joinstyle="miter"/><v:formulas/><v:path o:extrusionok="f" gradientshapeok="t" o:connecttype="rect"/><o:lock v:ext="edit" aspectratio="t"/></v:shapetype>' : '')
            .$shapes.'</xml>';
    }

    /**
     * 构建 workbook.xml
     *
     * @return string 字符串结果
     */
    private function buildWorkbook(): string
    {
        $xml = $this->xmlHeader();
        $xml .= '<workbook xmlns="'.self::NS_MAIN.'" xmlns:r="'.self::NS_REL.'">';
        $xml .= '<bookViews><workbookView xWindow="0" yWindow="0" windowWidth="24000" windowHeight="12000"/></bookViews>';
        $xml .= '<sheets>';
        foreach ($this->sheets as $index => $sheet) {
            $state = ($sheet['options']['hidden'] ?? false) === true ? ' state="hidden"' : '';
            $xml .= '<sheet name="'.Cell::escapeXml($sheet['name']).'" sheetId="'.($index + 1).'"'.$state.' r:id="rId'.($index + 1).'"/>';
        }
        $xml .= '</sheets>';
        $definedNames = '';
        $localSheetId = 0;
        foreach ($this->sheets as $sheet) {
            $options = $sheet['options'];
            $printTitles = $options['printTitleRows'] ?? '';
            if (is_string($printTitles) && $printTitles !== '') {
                $parts = array_map(
                    static fn (string $part): string => '$'.ltrim(trim($part), '$'),
                    explode(':', $printTitles)
                );
                $ref = "'".str_replace("'", "''", $sheet['name'])."'!".implode(':', $parts);
                $definedNames .= '<definedName name="_xlnm.Print_Titles" localSheetId="'.$localSheetId.'">'.Cell::escapeXml($ref).'</definedName>';
            }
            $printArea = $options['printArea'] ?? '';
            if (is_string($printArea) && $printArea !== '') {
                $ref = "'".str_replace("'", "''", $sheet['name'])."'!".str_replace('$', '', $printArea);
                $definedNames .= '<definedName name="_xlnm.Print_Area" localSheetId="'.$localSheetId.'">'.Cell::escapeXml($ref).'</definedName>';
            }
            $localSheetId++;
        }
        foreach ($this->globalDefinedNames as $definedName) {
            $definedNames .= '<definedName name="'.Cell::escapeXml($definedName['name']).'">'
                .Cell::escapeXml($definedName['value']).'</definedName>';
        }
        if ($definedNames !== '') {
            $xml .= '<definedNames>'.$definedNames.'</definedNames>';
        }
        $xml .= $this->calcPrXml;
        $xml .= '</workbook>';

        return $xml;
    }

    /**
     * 构建 workbook.xml.rels
     *
     * @return string 字符串结果
     */
    private function buildWorkbookRels(): string
    {
        $xml = $this->xmlHeader();
        $xml .= '<Relationships xmlns="'.self::NS_PKG_REL.'">';
        foreach ($this->sheets as $index => $sheet) {
            $xml .= '<Relationship Id="rId'.($index + 1).'" Type="'.self::NS_REL.'/worksheet" Target="worksheets/sheet'.($index + 1).'.xml"/>';
        }
        $relId = count($this->sheets) + 1;
        $xml .= '<Relationship Id="rId'.$relId.'" Type="'.self::NS_REL.'/styles" Target="styles.xml"/>';
        $xml .= '<Relationship Id="rId'.($relId + 1).'" Type="'.self::NS_REL.'/sharedStrings" Target="sharedStrings.xml"/>';
        $relId += 2;
        if ($this->imageMode === self::IMAGE_MODE_WPS && $this->flattenImages() !== []) {
            // WPS 通过 workbook.xml.rels 的私有类型识别 cellimages.xml：
            // 仅写 [Content_Types].xml Override 与 cellimages.xml.rels 时，WPS 打开后
            // 会把 cellimages.xml 当作孤立部件丢弃，导致单元格内嵌图片全部不显示。
            $xml .= '<Relationship Id="rId'.$relId++.'" Type="'.self::WPS_CELLIMAGE_REL_TYPE.'" Target="cellimages.xml"/>';
        }
        if ($this->imageMode === self::IMAGE_MODE_EXCEL && $this->flattenImages() !== []) {
            $richRels = [
                ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/sheetMetadata', 'metadata.xml'],
                ['http://schemas.microsoft.com/office/2017/06/relationships/rdRichValue', 'richData/rdrichvalue.xml'],
                ['http://schemas.microsoft.com/office/2017/06/relationships/rdRichValueStructure', 'richData/rdrichvaluestructure.xml'],
                ['http://schemas.microsoft.com/office/2017/06/relationships/rdRichValueTypes', 'richData/rdRichValueTypes.xml'],
                ['http://schemas.microsoft.com/office/2022/10/relationships/richValueRel', 'richData/richValueRel.xml'],
            ];
            foreach ($richRels as [$type, $target]) {
                $xml .= '<Relationship Id="rId'.$relId++.'" Type="'.$type.'" Target="'.$target.'"/>';
            }
        }
        $xml .= '</Relationships>';

        return $xml;
    }

    /**
     * 汇总全部工作表的 Excel 表格对象（ListObject / Table）定义
     *
     * @return array<int,array<string,mixed>>
     */
    private function tableDefinitions(): array
    {
        $definitions = [];
        $usedNames = [];
        foreach ($this->sheets as $sheetIndex => $sheet) {
            $tables = $sheet['options']['tables'] ?? [];
            if (! is_array($tables)) {
                continue;
            }
            foreach ($tables as $definition) {
                if (! is_array($definition)) {
                    continue;
                }
                $bounds = Cell::parseRange((string) ($definition['ref'] ?? ''));
                if ($bounds === null) {
                    continue;
                }
                $baseName = preg_replace('/[^A-Za-z0-9_]/', '_', (string) ($definition['name'] ?? 'Table'.(count($definitions) + 1))) ?? 'Table';
                if ($baseName === '' || ! preg_match('/^[A-Za-z_]/', $baseName)) {
                    $baseName = 'Table_'.$baseName;
                }
                $baseName = substr($baseName, 0, 200);
                $name = $baseName;
                $suffix = 2;
                while (in_array(strtolower($name), $usedNames, true)) {
                    $name = substr($baseName, 0, 190).'_'.$suffix++;
                }
                $usedNames[] = strtolower($name);
                $definitions[] = [
                    'sheet_index' => $sheetIndex,
                    'table_id' => count($definitions) + 1,
                    'name' => $name,
                    'ref' => $bounds['ref'],
                    'bounds' => $bounds,
                    'style' => (string) ($definition['style'] ?? 'TableStyleMedium2'),
                    'banded_rows' => (bool) ($definition['banded_rows'] ?? true),
                    'banded_cols' => (bool) ($definition['banded_cols'] ?? false),
                    'first_column' => (bool) ($definition['first_column'] ?? false),
                    'last_column' => (bool) ($definition['last_column'] ?? false),
                    'filter_button' => (bool) ($definition['filter_button'] ?? true),
                    'totals_row' => (bool) ($definition['totals_row'] ?? false),
                    'columns' => is_array($definition['columns'] ?? null) ? $definition['columns'] : [],
                    'header_row' => is_array($sheet['rows'][0] ?? null) ? array_values($sheet['rows'][0]) : [],
                    'path' => 'xl/tables/table'.(count($definitions) + 1).'.xml',
                ];
            }
        }

        return $definitions;
    }

    /**
     * 获取指定工作表的表格对象定义（保持与 tableDefinitions 一致的顺序）
     *
     * @param  int  $sheetIndex  工作表索引
     * @return array<int,array<string,mixed>>
     */
    private function tableDefinitionsForSheet(int $sheetIndex): array
    {
        return array_values(array_filter(
            $this->tableDefinitions(),
            static fn (array $definition): bool => $definition['sheet_index'] === $sheetIndex
        ));
    }

    /**
     * 构建 xl/tables/tableN.xml（Excel / WPS 均原生支持的标准表格对象）
     *
     * @param  array<string,mixed>  $definition
     * @return string 字符串结果
     */
    private function buildTableXml(array $definition): string
    {
        $bounds = $definition['bounds'];
        $columnCount = $bounds['width'];
        $columnsXml = '';
        $usedColumnNames = [];
        for ($columnNumber = 1; $columnNumber <= $columnCount; $columnNumber++) {
            $provided = $definition['columns'][$columnNumber - 1] ?? null;
            $headerValue = $definition['header_row'][$bounds['start_col'] + $columnNumber - 1] ?? null;
            $columnName = is_array($provided) ? ($provided['name'] ?? null) : $provided;
            if (! is_string($columnName) || trim($columnName) === '') {
                $columnName = is_scalar($headerValue) ? (string) $headerValue : '';
            }
            $columnName = trim(preg_replace('/[\r\n\t]/', ' ', $columnName) ?? '');
            if ($columnName === '') {
                $columnName = 'Column'.$columnNumber;
            }
            $columnName = mb_substr($columnName, 0, 255, 'UTF-8');
            $candidate = $columnName;
            $duplicateIndex = 2;
            while (isset($usedColumnNames[strtolower($candidate)])) {
                $candidate = $columnName.'_'.$duplicateIndex++;
            }
            $usedColumnNames[strtolower($candidate)] = true;

            $attributes = ' id="'.$columnNumber.'" name="'.Cell::escapeXml($candidate).'"';
            if (is_array($provided) && isset($provided['totals_row_function'])) {
                $attributes .= ' totalsRowFunction="'.Cell::escapeXml((string) $provided['totals_row_function']).'"';
            }
            if (is_array($provided) && isset($provided['totals_row_label'])) {
                $attributes .= ' totalsRowLabel="'.Cell::escapeXml((string) $provided['totals_row_label']).'"';
            }
            $columnsXml .= '<tableColumn'.$attributes.'/>';
        }
        $autoFilter = $definition['filter_button'] ? '<autoFilter ref="'.Cell::escapeXml($definition['ref']).'"/>' : '';
        $styleName = preg_replace('/[^A-Za-z0-9_ ]/', '', $definition['style']) ?: 'TableStyleMedium2';

        return $this->xmlHeader()
            .'<table xmlns="'.self::NS_MAIN.'" id="'.$definition['table_id'].'"'
            .' name="'.Cell::escapeXml($definition['name']).'"'
            .' displayName="'.Cell::escapeXml($definition['name']).'"'
            .' ref="'.Cell::escapeXml($definition['ref']).'"'
            .' totalsRowShown="'.($definition['totals_row'] ? '1' : '0').'">'
            .$autoFilter
            .'<tableColumns count="'.$columnCount.'">'.$columnsXml.'</tableColumns>'
            .'<tableStyleInfo name="'.Cell::escapeXml($styleName).'"'
            .' showFirstColumn="'.($definition['first_column'] ? '1' : '0').'"'
            .' showLastColumn="'.($definition['last_column'] ? '1' : '0').'"'
            .' showRowStripes="'.($definition['banded_rows'] ? '1' : '0').'"'
            .' showColumnStripes="'.($definition['banded_cols'] ? '1' : '0').'"/>'
            .'</table>';
    }

    /**
     * 构建 styles.xml（按需注册的字体、填充、边框、数字格式与条件格式 dxf）
     *
     * @return string 字符串结果
     */
    private function buildStyles(): string
    {
        $xml = $this->xmlHeader();
        $xml .= '<styleSheet xmlns="'.self::NS_MAIN.'">';

        if ($this->customNumFmts !== []) {
            $xml .= '<numFmts count="'.count($this->customNumFmts).'">';
            foreach ($this->customNumFmts as $numFmtId => $formatCode) {
                $xml .= '<numFmt numFmtId="'.$numFmtId.'" formatCode="'.Cell::escapeXml($formatCode).'"/>';
            }
            $xml .= '</numFmts>';
        }

        $xml .= '<fonts count="'.count($this->styleFonts).'">';
        foreach ($this->styleFonts as $font) {
            $xml .= '<font>';
            if (! empty($font['bold'])) {
                $xml .= '<b/>';
            }
            if (! empty($font['italic'])) {
                $xml .= '<i/>';
            }
            if (! empty($font['strike'])) {
                $xml .= '<strike/>';
            }
            if (! empty($font['outline'])) {
                $xml .= '<outline/>';
            }
            if (! empty($font['shadow'])) {
                $xml .= '<shadow/>';
            }
            if (isset($font['underline'])) {
                $xml .= $font['underline'] === 'single'
                    ? '<u/>' : '<u val="'.Cell::escapeXml($font['underline']).'"/>';
            }
            if (isset($font['vertAlign'])) {
                $xml .= '<vertAlign val="'.Cell::escapeXml($font['vertAlign']).'"/>';
            }
            if (isset($font['size'])) {
                $xml .= '<sz val="'.$font['size'].'"/>';
            }
            if (isset($font['color'])) {
                $xml .= '<color rgb="'.$font['color'].'"/>';
            }
            $xml .= '<name val="'.Cell::escapeXml($font['name']).'"/><family val="2"/>';
            $xml .= '</font>';
        }
        $xml .= '</fonts>';

        $xml .= '<fills count="'.count($this->styleFills).'">';
        foreach ($this->styleFills as $fill) {
            if ($fill['type'] === 'none' || $fill['type'] === 'gray125') {
                $xml .= '<fill><patternFill patternType="'.$fill['type'].'"/></fill>';
            } else {
                $xml .= '<fill><patternFill patternType="'.Cell::escapeXml($fill['type']).'"><fgColor rgb="'.$fill['color'].'"/>'
                    .'<bgColor indexed="64"/></patternFill></fill>';
            }
        }
        $xml .= '</fills>';

        $xml .= '<borders count="'.count($this->styleBorders).'">';
        foreach ($this->styleBorders as $border) {
            $xml .= '<border>';
            foreach (['left', 'right', 'top', 'bottom'] as $side) {
                $sideSpec = $border[$side] ?? null;
                $xml .= is_array($sideSpec)
                    ? '<'.$side.' style="'.Cell::escapeXml($sideSpec['style']).'"><color rgb="'.$sideSpec['color'].'"/></'.$side.'>'
: '<'.$side.'/>';
            }
            $xml .= '<diagonal/></border>';
        }
        $xml .= '</borders>';

        $xml .= '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>';
        $xml .= '<cellXfs count="'.count($this->styleXfs).'">';
        foreach ($this->styleXfs as $xf) {
            $attrs = 'numFmtId="'.$xf['numFmt'].'" fontId="'.$xf['font'].'" fillId="'.$xf['fill'].'"'
                .' borderId="'.$xf['border'].'" xfId="0"';
            if ($xf['numFmt'] !== 0) {
                $attrs .= ' applyNumberFormat="1"';
            }
            if ($xf['font'] !== 0) {
                $attrs .= ' applyFont="1"';
            }
            if ($xf['fill'] !== 0) {
                $attrs .= ' applyFill="1"';
            }
            if ($xf['border'] !== 0) {
                $attrs .= ' applyBorder="1"';
            }
            $alignment = '';
            foreach ($xf['alignment'] as $key => $value) {
                $alignment .= ' '.$key.'="'.$value.'"';
            }
            $protection = $xf['protection'] ?? [];
            $protectionXml = $protection !== []
                ? '<protection '.implode(' ', array_map(static fn (string $key, string $value): string => $key.'="'.$value.'"', array_keys($protection), array_values($protection))).'/>'
                : '';
            $xml .= '<xf '.$attrs.($alignment !== '' ? ' applyAlignment="1"' : '').($protectionXml !== '' ? ' applyProtection="1"' : '').'>'
                .($alignment !== '' ? '<alignment'.$alignment.'/>' : '').$protectionXml.'</xf>';
        }
        $xml .= '</cellXfs>';
        $xml .= '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>';

        if ($this->dxfs !== []) {
            $xml .= '<dxfs count="'.count($this->dxfs).'">';
            foreach ($this->dxfs as $dxf) {
                $xml .= '<dxf>';
                if (isset($dxf['font'])) {
                    $xml .= '<font>'.(isset($dxf['font']['bold']) ? '<b/>' : '')
                        .(isset($dxf['font']['color']) ? '<color rgb="'.$dxf['font']['color'].'"/>' : '').'</font>';
                }
                if (isset($dxf['fill'])) {
                    $xml .= '<fill><patternFill><bgColor rgb="'.$dxf['fill'].'"/></patternFill></fill>';
                }
                $xml .= '</dxf>';
            }
            $xml .= '</dxfs>';
        }

        $xml .= '</styleSheet>';

        return $xml;
    }

    /**
     * 重置样式表并写入内置的默认、表头加粗、日期三种样式（保留原有索引 0/1/2）
     */
    private function resetStyles(): void
    {
        $this->styleXfs = [];
        $this->styleIndex = [];
        $this->xfIndex = [];
        $this->styleFonts = [];
        $this->fontIndex = [];
        $this->styleFills = [];
        $this->fillIndex = [];
        $this->styleBorders = [];
        $this->borderIndex = [];
        $this->customNumFmts = [];
        $this->numFmtIndex = [];
        $this->dxfs = [];
        $this->dxfIndex = [];
        $this->rangeBoundsCache = [];

        $this->styleFonts[] = ['name' => 'Calibri', 'size' => 11];
        $this->fontIndex[(string) json_encode(['name' => 'Calibri', 'size' => 11])] = 0;
        $this->styleFonts[] = ['name' => 'Calibri', 'size' => 11, 'bold' => true];
        $this->fontIndex[(string) json_encode(['name' => 'Calibri', 'size' => 11, 'bold' => true])] = 1;
        $this->styleFills[] = ['type' => 'none'];
        $this->styleFills[] = ['type' => 'gray125'];
        $this->fillIndex['gray125'] = 1;
        $this->styleBorders[] = [];
        $this->borderIndex[(string) json_encode(['left' => null, 'right' => null, 'top' => null, 'bottom' => null])] = 0;
        $this->styleXfs[] = ['numFmt' => 0, 'font' => 0, 'fill' => 0, 'border' => 0, 'alignment' => []];
        $this->styleXfs[] = ['numFmt' => 0, 'font' => 1, 'fill' => 0, 'border' => 0, 'alignment' => []];
        $this->styleXfs[] = ['numFmt' => 164, 'font' => 0, 'fill' => 0, 'border' => 0, 'alignment' => []];
        $this->customNumFmts[164] = 'yyyy\\-mm\\-dd\\ hh:mm:ss';
        $this->numFmtIndex['yyyy\\-mm\\-dd\\ hh:mm:ss'] = 164;
        $this->numFmtIndex['yyyy-mm-dd hh:mm:ss'] = 164;
    }

    /**
     * 注册单元格样式并返回 cellXfs 索引
     *
     * @param  array<string,mixed>  $spec
     * @return int 整数结果（字节数/索引/数量）
     */
    private function registerStyle(array $spec): int
    {
        if ($spec === []) {
            return 0;
        }
        ksort($spec);
        $signature = json_encode($spec, JSON_UNESCAPED_UNICODE);
        if ($signature !== false && isset($this->styleIndex[$signature])) {
            return $this->styleIndex[$signature];
        }

        $fontName = isset($spec['font']) && is_string($spec['font']) ? trim($spec['font']) : 'Calibri';
        $fontName = mb_substr($fontName !== '' ? $fontName : 'Calibri', 0, 255, 'UTF-8');
        $fontSize = isset($spec['font_size']) && is_numeric($spec['font_size']) ? (float) $spec['font_size'] : 11.0;
        if (! is_finite($fontSize) || $fontSize <= 0) {
            $fontSize = 11.0;
        }
        // OOXML CT_Font sz 合法范围 1..409 磅
        $fontSize = max(1.0, min(409.0, $fontSize));
        $fontSpec = [
            'name' => $fontName,
            'size' => $fontSize,
        ];
        if (! empty($spec['bold'])) {
            $fontSpec['bold'] = true;
        }
        if (! empty($spec['italic'])) {
            $fontSpec['italic'] = true;
        }
        if (! empty($spec['strike'])) {
            $fontSpec['strike'] = true;
        }
        if (isset($spec['underline']) && $spec['underline'] !== false && $spec['underline'] !== '') {
            $underline = strtolower((string) $spec['underline']);
            $fontSpec['underline'] = in_array($underline, ['double', 'singleAccounting', 'doubleAccounting'], true)
                ? $underline : 'single';
        }
        if (isset($spec['color'])) {
            $fontSpec['color'] = $this->normalizeArgb((string) $spec['color']);
        }
        if (! empty($spec['font_outline'])) {
            $fontSpec['outline'] = true;
        }
        if (! empty($spec['font_shadow'])) {
            $fontSpec['shadow'] = true;
        }
        $vertAlign = $spec['vert_align'] ?? $spec['vertAlign'] ?? null;
        if (in_array($vertAlign, ['superscript', 'subscript', 'baseline'], true)) {
            $fontSpec['vertAlign'] = $vertAlign;
        }
        $fontKey = json_encode($fontSpec);
        if (! isset($this->fontIndex[$fontKey])) {
            $this->fontIndex[$fontKey] = count($this->styleFonts);
            $this->styleFonts[] = $fontSpec;
        }

        $fill = 0;
        if (isset($spec['fill']) && is_string($spec['fill']) && $spec['fill'] !== '') {
            $argb = $this->normalizeArgb($spec['fill']);
            $pattern = strtolower((string) ($spec['fill_pattern'] ?? 'solid'));
            if (! in_array($pattern, ['solid', 'gray125', 'lightGray', 'darkGray', 'lightHorizontal', 'lightVertical'], true)) {
                $pattern = 'solid';
            }
            $fillKey = $pattern.':'.$argb;
            if (! isset($this->fillIndex[$fillKey])) {
                $this->fillIndex[$fillKey] = count($this->styleFills);
                $this->styleFills[] = ['type' => $pattern, 'color' => $argb];
            }
            $fill = $this->fillIndex[$fillKey];
        }

        $border = 0;
        if (! empty($spec['border']) || ! empty($spec['border_sides'])) {
            $borderColor = isset($spec['border_color'])
                ? $this->normalizeArgb((string) $spec['border_color']) : 'FFD9D9D9';
            $borderStyle = strtolower((string) ($spec['border_style'] ?? 'thin'));
            if (! in_array($borderStyle, ['thin', 'medium', 'thick', 'dotted', 'dashed', 'double', 'hair', 'mediumDashed'], true)) {
                $borderStyle = 'thin';
            }
            $sides = [];
            foreach (['left', 'right', 'top', 'bottom'] as $side) {
                $sides[$side] = ['style' => $borderStyle, 'color' => $borderColor];
                if (! empty($spec['border'])) {
                    continue;
                }
                $sideSpec = is_array($spec['border_sides']) ? ($spec['border_sides'][$side] ?? null) : null;
                if ($sideSpec === false || $sideSpec === null) {
                    $sides[$side] = null;
                } elseif (is_array($sideSpec)) {
                    $sideStyle = strtolower((string) ($sideSpec['style'] ?? $borderStyle));
                    $sides[$side] = [
                        'style' => in_array($sideStyle, ['thin', 'medium', 'thick', 'dotted', 'dashed', 'double', 'hair'], true) ? $sideStyle : $borderStyle,
                        'color' => isset($sideSpec['color']) ? $this->normalizeArgb((string) $sideSpec['color']) : $borderColor,
                    ];
                }
            }
            $borderKey = json_encode($sides);
            if (! isset($this->borderIndex[$borderKey])) {
                $this->borderIndex[$borderKey] = count($this->styleBorders);
                $this->styleBorders[] = $sides;
            }
            $border = $this->borderIndex[$borderKey];
        }

        $numFmt = 0;
        if (isset($spec['format']) && is_string($spec['format']) && $spec['format'] !== '') {
            $numFmt = $this->registerNumFmt($spec['format']);
        }

        $alignment = [];
        $horizontalMap = [
            'general' => 'general', 'left' => 'left', 'center' => 'center', 'right' => 'right',
            'fill' => 'fill', 'justify' => 'justify', 'centercontinuous' => 'centerContinuous',
            'center_continuous' => 'centerContinuous', 'distributed' => 'distributed',
        ];
        $verticalMap = [
            'top' => 'top', 'center' => 'center', 'bottom' => 'bottom',
            'justify' => 'justify', 'distributed' => 'distributed',
        ];
        if (isset($spec['align']) && is_string($spec['align'])) {
            $horizontal = strtolower(trim($spec['align']));
            if (isset($horizontalMap[$horizontal])) {
                $alignment['horizontal'] = $horizontalMap[$horizontal];
            }
        }
        if (isset($spec['valign']) && is_string($spec['valign'])) {
            $vertical = strtolower(trim($spec['valign']));
            if (isset($verticalMap[$vertical])) {
                $alignment['vertical'] = $verticalMap[$vertical];
            }
        }
        if (! empty($spec['wrap'])) {
            $alignment['wrapText'] = '1';
        }
        if (isset($spec['indent'])) {
            $alignment['indent'] = (string) max(0, min(250, (int) $spec['indent']));
        }
        if (isset($spec['rotation'])) {
            $alignment['textRotation'] = (string) max(0, min(180, (int) $spec['rotation']));
        }
        if (! empty($spec['shrinkToFit'])) {
            $alignment['shrinkToFit'] = '1';
        }
        if (! empty($spec['quote_prefix']) || ! empty($spec['quotePrefix'])) {
            $alignment['quotePrefix'] = '1';
        }
        if (! empty($spec['justify_last_line'])) {
            $alignment['justifyLastLine'] = '1';
        }
        if (isset($spec['reading_order']) && (int) $spec['reading_order'] > 0) {
            $alignment['readingOrder'] = (string) min(2, (int) $spec['reading_order']);
        }

        $protection = [];
        if (isset($spec['protection']) && is_array($spec['protection'])) {
            if (isset($spec['protection']['locked'])) {
                $protection['locked'] = ! empty($spec['protection']['locked']) ? '1' : '0';
            }
            if (isset($spec['protection']['hidden'])) {
                $protection['hidden'] = ! empty($spec['protection']['hidden']) ? '1' : '0';
            }
        }

        $xf = [
            'numFmt' => $numFmt,
            'font' => $this->fontIndex[$fontKey],
            'fill' => $fill,
            'border' => $border,
            'alignment' => $alignment,
            'protection' => $protection,
        ];
        // 按解析后的 XF 去重：不同键名/无效键产生相同样式时复用同一 cellXf，防止样式表膨胀
        $xfSignature = (string) json_encode($xf);
        if (isset($this->xfIndex[$xfSignature])) {
            $index = $this->xfIndex[$xfSignature];
            if ($signature !== false) {
                $this->styleIndex[$signature] = $index;
            }

            return $index;
        }
        $index = count($this->styleXfs);
        $this->xfIndex[$xfSignature] = $index;
        $this->styleXfs[] = $xf;
        if ($signature !== false) {
            $this->styleIndex[$signature] = $index;
        }

        return $index;
    }

    /**
     * 注册数字格式代码，内置格式复用标准 numFmtId，其余自动分配 >= 164
     *
     * @param  string  $formatCode  参数 formatCode
     * @return int 整数结果（字节数/索引/数量）
     */
    private function registerNumFmt(string $formatCode): int
    {
        // 自定义数字格式受 OOXML 长度与字符约束，拦截控制字符与超长代码，防止样式表畸形
        if ($formatCode === '' || strlen($formatCode) > 255 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $formatCode) === 1) {
            throw new InvalidArgumentException('非法的自定义数字格式代码');
        }
        $builtin = [
            'General' => 0, '0' => 1, '0.00' => 2, '#,##0' => 3, '#,##0.00' => 4,
            '0%' => 9, '0.00%' => 10, 'd-mmm-yy' => 15, 'mmm-yy' => 16,
            'h:mm' => 20, 'h:mm:ss' => 21, 'm/d/yy h:mm' => 22, '@' => 49,
        ];
        if (isset($builtin[$formatCode])) {
            return $builtin[$formatCode];
        }
        if (isset($this->numFmtIndex[$formatCode])) {
            return $this->numFmtIndex[$formatCode];
        }
        $numFmtId = 165 + count($this->customNumFmts);
        $this->customNumFmts[$numFmtId] = $formatCode;
        $this->numFmtIndex[$formatCode] = $numFmtId;

        return $numFmtId;
    }

    /**
     * 把 6 位 RGB 或 8 位 ARGB 归一化为 8 位 ARGB
     *
     * @param  string  $color  颜色值（6 位十六进制 RGB，不带 #）
     * @return string 字符串结果
     */
    private function normalizeArgb(string $color): string
    {
        $color = strtoupper(ltrim(trim($color), '#'));
        if (preg_match('/^[0-9A-F]{6}$/', $color) === 1) {
            return 'FF'.$color;
        }
        if (preg_match('/^[0-9A-F]{8}$/', $color) === 1) {
            return $color;
        }

        return 'FF000000';
    }

    /**
     * 解析区域字符串为 0 起始的 [startRow, endRow, startCol, endCol]
     *
     * 支持 'A1'、'A1:C3'、'1:3'、'A:C'
     *
     * @param  string  $range  区域引用（如 A1:C3）
     * @return array{0:int,1:int,2:int,3:int}|null
     */
    private function parseRangeBounds(string $range): ?array
    {
        $range = strtoupper(trim($range));
        if ($range === '') {
            return null;
        }
        if (array_key_exists($range, $this->rangeBoundsCache)) {
            return $this->rangeBoundsCache[$range];
        }
        $parts = explode(':', $range);
        $result = null;
        if (count($parts) <= 2) {
            $parsePoint = static function (string $point): ?array {
                if (preg_match('/^([A-Z]{1,3})?(\d+)?$/', $point, $matches) !== 1
                    || (($matches[1] ?? '') === '' && ($matches[2] ?? '') === '')) {
                    return null;
                }

                $row = ($matches[2] ?? '') !== '' ? (int) $matches[2] - 1 : null;
                // 行号钳制在 Excel 合法范围内，杜绝超大范围字符串导致异常边界
                if ($row !== null && ($row < 0 || $row >= Cell::MAX_ROWS)) {
                    return null;
                }

                return [
                    'col' => ($matches[1] ?? '') !== '' ? $matches[1] : null,
                    'row' => $row,
                ];
            };
            $first = $parsePoint($parts[0]);
            $second = isset($parts[1]) ? $parsePoint($parts[1]) : $first;
            if ($first !== null && $second !== null) {
                $startRow = $first['row'] ?? ($second['row'] ?? 0);
                $endRow = $second['row'] ?? ($first['row'] ?? 1048575);
                $startColLetter = $first['col'] ?? $second['col'];
                $endColLetter = $second['col'] ?? $first['col'];
                if ($startColLetter === null || $endColLetter === null) {
                    // 纯行范围（如 '1:3'）覆盖全部列
                    $result = [$startRow, $endRow, 0, 16383];
                } else {
                    $startCol = Cell::columnToIndex($startColLetter);
                    $endCol = Cell::columnToIndex($endColLetter);
                    if ($startCol >= 0 && $endCol >= 0 && $endCol >= $startCol && $endRow >= $startRow) {
                        $result = [$startRow, $endRow, $startCol, $endCol];
                    }
                }
            }
        }
        $this->rangeBoundsCache[$range] = $result;

        return $result;
    }

    /**
     * 按区域选项收集单元格样式规格（数字格式与区域样式可叠加）
     *
     * @param  array<string,mixed>  $options
     * @param  int  $rowIndex  行索引（0 起始）
     * @param  int  $colIndex  参数 colIndex
     * @return array<string,mixed>
     */
    private function resolveCellStyle(int $rowIndex, int $colIndex, array $options): array
    {
        $spec = [];
        foreach (['numberFormats' => 'format', 'styles' => null] as $optionKey => $formatKey) {
            $ranges = $options[$optionKey] ?? [];
            if (! is_array($ranges)) {
                continue;
            }
            foreach ($ranges as $range => $value) {
                if (! is_string($range)) {
                    continue;
                }
                $bounds = $this->parseRangeBounds($range);
                if ($bounds === null || $rowIndex < $bounds[0] || $rowIndex > $bounds[1]
                    || $colIndex < $bounds[2] || $colIndex > $bounds[3]) {
                    continue;
                }
                if ($formatKey !== null) {
                    $spec['format'] = (string) $value;
                } elseif (is_array($value)) {
                    $spec = array_merge($spec, $value);
                }
            }
        }

        return $spec;
    }

    /**
     * 构建 sharedStrings.xml
     *
     * @return string 字符串结果
     */
    private function buildSharedStrings(): string
    {
        $count = count($this->sharedStrings);
        $xml = $this->xmlHeader();
        $xml .= '<sst xmlns="'.self::NS_MAIN.'" count="'.$count.'" uniqueCount="'.$count.'">';
        foreach ($this->sharedStrings as $string) {
            $xml .= '<si><t xml:space="preserve">'.Cell::escapeXml($string).'</t></si>';
        }
        $xml .= '</sst>';

        return $xml;
    }

    /**
     * 构建 docProps/app.xml
     *
     * @return string 字符串结果
     */
    private function buildAppProperties(): string
    {
        $titles = '';
        foreach ($this->sheets as $sheet) {
            $titles .= '<vt:lpstr>'.Cell::escapeXml($sheet['name']).'</vt:lpstr>';
        }
        $sheetCount = count($this->sheets);

        $company = isset($this->properties['company']) ? '<Company>'.Cell::escapeXml((string) $this->properties['company']).'</Company>' : '';
        $manager = isset($this->properties['manager']) ? '<Manager>'.Cell::escapeXml((string) $this->properties['manager']).'</Manager>' : '';

        return $this->xmlHeader()
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            .'<Application>zxf/utils</Application>'
            .$company
            .'<HeadingPairs><vt:vector size="2" baseType="variant"><vt:variant><vt:lpstr>工作表</vt:lpstr></vt:variant><vt:variant><vt:i4>'.$sheetCount.'</vt:i4></vt:variant></vt:vector></HeadingPairs>'
            .'<TitlesOfParts><vt:vector size="'.$sheetCount.'" baseType="lpstr">'.$titles.'</vt:vector></TitlesOfParts>'
            .$manager
            .'</Properties>';
    }

    /**
     * 构建 docProps/core.xml
     *
     * @return string 字符串结果
     */
    private function buildCoreProperties(): string
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $keywords = $this->properties['keywords'] ?? [];
        if (is_array($keywords)) {
            $keywords = implode(', ', array_map('strval', $keywords));
        }
        $fields = [
            'dc:title' => $this->properties['title'] ?? null,
            'dc:subject' => $this->properties['subject'] ?? null,
            'dc:creator' => $this->creator,
            'dc:description' => $this->properties['description'] ?? null,
            'cp:keywords' => $keywords !== '' ? $keywords : null,
            'cp:category' => $this->properties['category'] ?? null,
            'cp:contentStatus' => $this->properties['contentStatus'] ?? null,
            'cp:lastModifiedBy' => $this->creator,
        ];
        $body = '';
        foreach ($fields as $tag => $value) {
            if ($value !== null && $value !== '') {
                $body .= '<'.$tag.'>'.Cell::escapeXml((string) $value).'</'.$tag.'>';
            }
        }
        $body .= '<dcterms:created xsi:type="dcterms:W3CDTF">'.$now.'</dcterms:created>'
            .'<dcterms:modified xsi:type="dcterms:W3CDTF">'.$now.'</dcterms:modified>';

        return $this->xmlHeader()
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .$body.'</cp:coreProperties>';
    }

    /* ------------------------------------------------------------------------
     * 工作表 XML 构建
     * ---------------------------------------------------------------------- */

    /**
     * 构建纯内存公式求值上下文：登记全部工作表原始值与公式定义。
     *
     * 三条公式入口统一注册：formulas 映射、cellTypes=formula、formulas=true 值转公式。
     * 显式给定的 ['formula'=>..., 'value'=>...] 缓存值优先作为该格原始值。
     */
    private function initFormulaEngine(): void
    {
        $this->formulaEngine = null;
        if (! $this->evaluateFormulas) {
            return;
        }
        $sheetRows = [];
        $sheetFormulas = [];
        foreach ($this->sheets as $sheet) {
            $name = $sheet['name'];
            $options = $sheet['options'];
            $formulasEnabled = $this->sheetFormulasEnabled($options);
            $formulaMap = is_array($options['formulas'] ?? null) ? $options['formulas'] : [];
            $cellTypes = is_array($options['cellTypes'] ?? null) ? $options['cellTypes'] : [];
            $rows = [];
            foreach ($sheet['rows'] as $rowIndex => $row) {
                if (! is_array($row)) {
                    $row = [$row];
                }
                $row = array_values($row);
                foreach ($row as $colIndex => $value) {
                    $ref = Cell::indexToColumn($colIndex).($rowIndex + 1);
                    $explicit = $formulaMap[$ref] ?? null;
                    $type = $cellTypes[$ref] ?? null;
                    $formulaText = null;
                    $hasExplicitValue = false;
                    if (is_string($explicit) && $explicit !== '') {
                        $formulaText = ltrim($explicit, '=');
                    } elseif (is_array($explicit) && is_string($explicit['formula'] ?? null) && $explicit['formula'] !== '') {
                        $formulaText = ltrim($explicit['formula'], '=');
                        // 调用方提供了精确缓存值：以该值作为依赖该格的其他公式的输入
                        if (array_key_exists('value', $explicit)) {
                            $value = $explicit['value'];
                            $hasExplicitValue = true;
                        }
                    } elseif (is_string($type) && in_array(strtolower(trim($type)), ['formula', 'f'], true)) {
                        $formulaText = ltrim(is_scalar($value) ? (string) $value : '', '=');
                    } elseif ($formulasEnabled && is_string($value) && str_starts_with($value, '=')) {
                        $formulaText = substr($value, 1);
                    }
                    // 日期对象转为 Excel 序列号，使 =G5-G2 / =YEAR(G5) 等日期公式可正确参与计算
                    if ($value instanceof DateTimeInterface) {
                        $value = $this->toExcelSerialNumber($value);
                    }
                    $rows[$rowIndex][$colIndex] = $value;
                    // 显式给定 value 时以权威缓存值作为依赖输入，不再由引擎重算覆盖
                    if (! $hasExplicitValue && $formulaText !== null && $formulaText !== '' && Security::formulaRisk($formulaText) === null) {
                        $sheetFormulas[$name][$ref] = $formulaText;
                    }
                }
            }
            $sheetRows[$name] = $rows;
        }
        // 工作簿级定义名称注入公式引擎，使 =税率*C2 / =SUM(收入区域) 等可直接求值
        $defined = [];
        foreach ($this->globalDefinedNames as $entry) {
            if (! str_starts_with($entry['name'], '_xlnm.')) {
                $defined[$entry['name']] = $entry['value'];
            }
        }
        $this->formulaEngine = new Formula($sheetRows, $sheetFormulas, $defined);
    }

    /**
     * 构建单个工作表 XML
     *
     * @param  array{name:string,rows:array,options:array<string,mixed>}  $sheet
     * @param  string|null  $drawingRid  图片绘图关系 ID，无图片时为 null
     * @param  int  $index  索引
     * @return string 字符串结果
     */
    private function buildSheet(array $sheet, int $index, ?string $drawingRid = null): string
    {
        $options = $sheet['options'];
        $rows = [];
        $maxCol = 0;
        foreach ($sheet['rows'] as $row) {
            if (! is_array($row)) {
                $row = [$row];
            }
            $row = array_values($row);
            $rows[] = $row;
            $maxCol = max($maxCol, count($row));
        }
        $maxRow = count($rows);

        // 单元格内嵌图片：把图片直接绑定到对应单元格，纳入维度计算
        $imageCellsByRow = [];
        $imageRefs = $this->imageMode === self::IMAGE_MODE_WPS
            ? ($this->wpsImageCells[$index] ?? [])
: ($this->imageMode === self::IMAGE_MODE_EXCEL ? ($this->richValueImageCells[$index] ?? []) : []);
        foreach ($imageRefs as $ref => $imageToken) {
            if (preg_match('/^([A-Z]+)([1-9]\d*)$/', $ref, $matches) !== 1) {
                continue;
            }
            $colIndex = Cell::columnToIndex($matches[1]);
            $rowIndex = (int) $matches[2] - 1;
            if ($colIndex < 0 || $rowIndex < 0) {
                continue;
            }
            $imageCellsByRow[$rowIndex][$colIndex] = $imageToken;
            $maxCol = max($maxCol, $colIndex + 1);
            $maxRow = max($maxRow, $rowIndex + 1);
        }

        $xml = $this->xmlHeader();
        $xml .= '<worksheet xmlns="'.self::NS_MAIN.'" xmlns:r="'.self::NS_REL.'">';
        $xml .= $this->buildSheetPr($options);
        $xml .= '<dimension ref="A1:'.Cell::indexToColumn(max($maxCol - 1, 0)).max($maxRow, 1).'"/>';
        $xml .= $this->buildSheetViews($options);
        $defaultRowHeight = isset($options['defaultRowHeight']) && is_numeric($options['defaultRowHeight'])
            ? max(0, (float) $options['defaultRowHeight']) : 15.0;
        $formatAttrs = ' defaultRowHeight="'.rtrim(rtrim(sprintf('%.2f', $defaultRowHeight), '0'), '.').'"';
        if (isset($options['defaultColWidth']) && is_numeric($options['defaultColWidth'])) {
            $formatAttrs .= ' defaultColWidth="'.rtrim(rtrim(sprintf('%.2f', max(0, (float) $options['defaultColWidth'])), '0'), '.').'"';
        }
        $xml .= '<sheetFormatPr'.$formatAttrs.'/>';
        $xml .= $this->buildColumns($options, $maxCol, $rows);

        $rowHeights = is_array($options['rowHeights'] ?? null) ? $options['rowHeights'] : [];
        $hiddenRows = $options['hiddenRows'] ?? [];
        if (is_string($hiddenRows)) {
            $hiddenRows = [$hiddenRows];
        }
        $hiddenRowSet = [];
        if (is_array($hiddenRows)) {
            foreach ($hiddenRows as $rowRange) {
                $bounds = $this->parseRangeBounds((string) $rowRange);
                if ($bounds === null) {
                    continue;
                }
                for ($rowNumber = $bounds[0]; $rowNumber <= min($bounds[1], $maxRow - 1); $rowNumber++) {
                    $hiddenRowSet[$rowNumber] = true;
                }
            }
        }
        $formulaMap = is_array($options['formulas'] ?? null) ? $options['formulas'] : [];
        $cellTypes = is_array($options['cellTypes'] ?? null) ? $options['cellTypes'] : [];
        $richTexts = is_array($options['rich_text'] ?? null) ? $options['rich_text'] : [];
        $outlineRowLevels = $this->buildOutlineRowLevels($options, $maxRow);
        $rowStyles = is_array($options['rowStyles'] ?? null) ? $options['rowStyles'] : [];
        $writtenCells = 0;

        $xml .= '<sheetData>';
        for ($rowIndex = 0; $rowIndex < $maxRow; $rowIndex++) {
            $cellMap = [];
            $row = $rows[$rowIndex] ?? [];
            $hasVisibleCell = false;
            for ($colIndex = 0; $colIndex < $maxCol; $colIndex++) {
                $ref = Cell::indexToColumn($colIndex).($rowIndex + 1);
                $value = $row[$colIndex] ?? null;
                $explicitFormula = $formulaMap[$ref] ?? null;
                $richRuns = $richTexts[$ref] ?? null;
                $cellType = $cellTypes[$ref] ?? null;
                if ($richRuns === null && is_array($value)
                    && is_string($cellType) && in_array(strtolower(trim($cellType)), ['richtext', 'rich'], true)) {
                    $richRuns = $value;
                }
                $hasFormula = is_string($explicitFormula) && $explicitFormula !== ''
                    || is_array($explicitFormula) && isset($explicitFormula['formula']);
                if (is_array($richRuns) && $explicitFormula === null) {
                    if ($this->maxOutputCells > 0 && ++$writtenCells > $this->maxOutputCells) {
                        throw new LimitExceededException("导出单元格总数超过上限（{$this->maxOutputCells}）");
                    }
                    $style = $this->resolveCellStyle($rowIndex, $colIndex, $options);
                    if (($options['header'] ?? false) === true && $rowIndex === 0) {
                        $style = array_merge(['bold' => true], $style);
                    }
                    $cellMap[$colIndex] = $this->buildRichTextCell(
                        $ref, $richRuns, $this->registerStyle($style)
                    );
                    $hasVisibleCell = true;

                    continue;
                }
                if (($value === null || $value === '') && ! $hasFormula) {
                    continue;
                }
                if ($this->maxOutputCells > 0 && ++$writtenCells > $this->maxOutputCells) {
                    throw new LimitExceededException("导出单元格总数超过上限（{$this->maxOutputCells}）");
                }
                $style = $this->resolveCellStyle($rowIndex, $colIndex, $options);
                if (($options['header'] ?? false) === true && $rowIndex === 0) {
                    $style = array_merge(['bold' => true], $style);
                }
                // 自定义区域样式叠加时，日期值必须保留日期数字格式，否则读回会退化为 Excel 序列号
                if ($value instanceof DateTimeInterface && ! isset($style['format'])) {
                    $style['format'] = 'yyyy-mm-dd hh:mm:ss';
                }
                $styleId = $this->registerStyle($style);
                $cellMap[$colIndex] = $this->buildCell(
                    $value,
                    $colIndex,
                    $rowIndex,
                    $options,
                    $styleId,
                    $explicitFormula,
                    $cellTypes[$ref] ?? null,
                    $sheet['name']
                );
                $hasVisibleCell = true;
            }
            foreach ($imageCellsByRow[$rowIndex] ?? [] as $colIndex => $imageToken) {
                $ref = Cell::indexToColumn($colIndex).($rowIndex + 1);
                $cellStyle = $this->registerStyle($this->resolveCellStyle($rowIndex, $colIndex, $options));
                $styleAttr = $cellStyle > 0 ? ' s="'.$cellStyle.'"' : '';
                if ($this->imageMode === self::IMAGE_MODE_WPS) {
                    $formula = Cell::escapeXml('_xlfn.DISPIMG("'.$imageToken.'",1)');
                    $cache = Cell::escapeXml('=DISPIMG("'.$imageToken.'",1)');
                    $cellMap[$colIndex] = '<c r="'.$ref.'"'.$styleAttr.' t="str"><f>'.$formula.'</f><v>'.$cache.'</v></c>';
                } else {
                    // Microsoft 365「置入单元格」：#VALUE! 是给旧版阅读器的兜底值，
                    // 真实图片由 vm 指向 xl/metadata.xml → richData 链路
                    $cellMap[$colIndex] = '<c r="'.$ref.'"'.$styleAttr.' t="e" vm="'.$imageToken.'"><v>#VALUE!</v></c>';
                }
                $hasVisibleCell = true;
            }
            if (! $hasVisibleCell && ! isset($hiddenRowSet[$rowIndex])) {
                continue;
            }
            $rowAttrs = ' r="'.($rowIndex + 1).'"';
            foreach ($rowHeights as $rowKey => $height) {
                $bounds = is_int($rowKey)
                    ? ($rowKey >= 1 ? [$rowKey - 1, $rowKey - 1, 0, 0] : null)
: $this->parseRangeBounds((string) $rowKey);
                if ($bounds === null || $bounds[2] !== 0) {
                    continue;
                }
                if ($rowIndex >= $bounds[0] && $rowIndex <= $bounds[1] && (float) $height > 0) {
                    $rowAttrs .= ' ht="'.rtrim(rtrim(sprintf('%.2f', (float) $height), '0'), '.').'" customHeight="1"';
                    break;
                }
            }
            if (isset($hiddenRowSet[$rowIndex])) {
                $rowAttrs .= ' hidden="1"';
            }
            if (isset($outlineRowLevels[$rowIndex])) {
                $rowAttrs .= ' outlineLevel="'.$outlineRowLevels[$rowIndex]['level'].'"';
                if ($outlineRowLevels[$rowIndex]['collapsed']) {
                    $rowAttrs .= ' collapsed="1" hidden="1"';
                }
            }
            // 行级默认样式（仅匹配纯行范围，如 '1:3' 或 2）
            foreach ($rowStyles as $rowRange => $styleSpec) {
                if (! is_array($styleSpec)) {
                    continue;
                }
                $bounds = $this->parseRangeBounds((string) $rowRange);
                if ($bounds !== null && $bounds[2] === 0 && $bounds[3] === 16383
                    && $rowIndex >= $bounds[0] && $rowIndex <= $bounds[1]) {
                    $rowAttrs .= ' s="'.$this->registerStyle($styleSpec).'" customFormat="1"';
                    break;
                }
            }
            ksort($cellMap);
            $xml .= '<row'.$rowAttrs.'>'.implode('', $cellMap).'</row>';
        }
        $xml .= '</sheetData>';

        $xml .= $this->buildSheetProtection($options);

        // CT_Worksheet schema 要求 autoFilter 位于 mergeCells 之前（autoFilter → ... → mergeCells → pageMargins），
        // 顺序颠倒会导致严格解析器 / WPS / Excel 报错或忽略其中一个元素。
        // autofilter=true 自动取数据区（含表头行）；字符串仍为显式区域
        $autofilter = $options['autofilter'] ?? false;
        if ($autofilter === true && $maxRow >= 1 && $maxCol >= 1) {
            $autofilter = 'A1:'.Cell::indexToColumn($maxCol - 1).$maxRow;
        }
        if (! empty($autofilter) && is_string($autofilter)) {
            $xml .= '<autoFilter ref="'.Cell::escapeXml($autofilter).'"/>';
        }

        $merges = $options['merge'] ?? [];
        if (is_array($merges) && $merges !== []) {
            $xml .= '<mergeCells count="'.count($merges).'">';
            foreach ($merges as $ref) {
                $xml .= '<mergeCell ref="'.Cell::escapeXml((string) $ref).'"/>';
            }
            $xml .= '</mergeCells>';
        }

        $xml .= $this->buildConditionalFormatting($options);
        $xml .= $this->buildDataValidations($options);
        $xml .= $this->buildHyperlinks($options);
        $xml .= $this->buildPrintOptions($options);
        $xml .= $this->buildPageMargins($options);
        $xml .= $this->buildPageSetup($options);
        $xml .= $this->buildHeaderFooter($options);
        $xml .= $this->buildRowBreaks($options);
        $xml .= $this->buildColumnBreaks($options);
        // CT_Worksheet 要求 drawing 位于 pageMargins 之后
        if ($drawingRid !== null) {
            $xml .= '<drawing r:id="'.$drawingRid.'"/>';
        }
        if ((! empty($options['comments']) && is_array($options['comments'])) || ($this->sheetAttachments[$index] ?? []) !== []) {
            $xml .= '<legacyDrawing r:id="rIdVml1"/>';
        }
        $sheetTables = $this->tableDefinitionsForSheet($index);
        if ($sheetTables !== []) {
            $parts = '';
            foreach (array_keys($sheetTables) as $tableOrder) {
                $parts .= '<tablePart r:id="rIdTable'.($tableOrder + 1).'"/>';
            }
            $xml .= '<tableParts count="'.count($sheetTables).'">'.$parts.'</tableParts>';
        }
        $xml .= '</worksheet>';

        return $xml;
    }

    /**
     * 构建 sheetPr（工作表标签颜色与页面适配属性）
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildSheetPr(array $options): string
    {
        $tabColor = '';
        if (isset($options['tabColor']) && is_string($options['tabColor']) && $options['tabColor'] !== '') {
            $tabColor = '<tabColor rgb="'.$this->normalizeArgb($options['tabColor']).'"/>';
        }
        $outlinePr = '';
        if (isset($options['outline']) && is_array($options['outline'])) {
            $summaryBelow = array_key_exists('summaryBelow', $options['outline'])
                ? ((bool) $options['outline']['summaryBelow'] ? '1' : '0') : '1';
            $summaryRight = array_key_exists('summaryRight', $options['outline'])
                ? ((bool) $options['outline']['summaryRight'] ? '1' : '0') : '1';
            $outlinePr = '<outlinePr summaryBelow="'.$summaryBelow.'" summaryRight="'.$summaryRight.'"/>';
        }
        $fitToPage = isset($options['fitToWidth']) || isset($options['fitToHeight']) ? '<pageSetUpPr fitToPage="1"/>' : '';
        if ($tabColor === '' && $outlinePr === '' && $fitToPage === '') {
            return '';
        }

        return '<sheetPr>'.$tabColor.$outlinePr.$fitToPage.'</sheetPr>';
    }

    /**
     * 构建工作表保护
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildSheetProtection(array $options): string
    {
        $protect = $options['protect'] ?? false;
        if ($protect === false || $protect === null || $protect === '') {
            return '';
        }
        $password = is_string($protect) ? $protect : '';
        $hash = '';
        if ($password !== '') {
            // Excel 传统 16 位工作表保护哈希（与 openpyxl.utils.protection.hash_password 一致）
            // 注意：该算法按字节位移，密码应使用 ASCII 字符
            $passwordHash = 0x0000;
            foreach (str_split($password) as $offset => $char) {
                $value = ord($char) << ($offset + 1);
                $rotatedBits = $value >> 15;
                $value &= 0x7FFF;
                $passwordHash ^= ($value | $rotatedBits);
            }
            $passwordHash ^= strlen($password);
            $passwordHash ^= 0xCE4B;
            $hash = strtoupper(str_pad(dechex($passwordHash), 4, '0', STR_PAD_LEFT));
        }

        return '<sheetProtection sheet="1" objects="1" scenarios="1"'
            .($hash !== '' ? ' password="'.$hash.'"' : '').'/>';
    }

    /**
     * 构建条件格式并按需注册 dxf 样式
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildConditionalFormatting(array $options): string
    {
        $rules = $options['conditionalFormats'] ?? [];
        if (! is_array($rules) || $rules === []) {
            return '';
        }
        $grouped = [];
        $priority = 1;
        foreach ($rules as $rule) {
            if (! is_array($rule) || ! isset($rule['range']) || ! is_string($rule['range'])) {
                continue;
            }
            $sqref = strtoupper(trim($rule['range']));
            $type = isset($rule['type']) ? (string) $rule['type'] : 'cellIs';
            $dxfSpec = [];
            if (isset($rule['fill'])) {
                $dxfSpec['fill'] = $this->normalizeArgb((string) $rule['fill']);
            }
            if (isset($rule['color'])) {
                $dxfSpec['font'] = ['color' => $this->normalizeArgb((string) $rule['color'])];
            }
            if (! empty($rule['bold'])) {
                $dxfSpec['font']['bold'] = true;
            }
            $dxfId = 0;
            if ($dxfSpec !== []) {
                $signature = json_encode($dxfSpec);
                if (! isset($this->dxfIndex[$signature])) {
                    $this->dxfIndex[$signature] = count($this->dxfs);
                    $this->dxfs[] = $dxfSpec;
                }
                $dxfId = $this->dxfIndex[$signature];
            }
            $attrs = 'type="'.Cell::escapeXml($type).'" dxfId="'.$dxfId.'" priority="'.$priority++.'"';
            $bodyXml = '';
            if ($type === 'cellIs') {
                $attrs .= ' operator="'.Cell::escapeXml((string) ($rule['operator'] ?? 'greaterThan')).'"';
                foreach (['formula', 'formula2'] as $formulaKey) {
                    if (isset($rule[$formulaKey])) {
                        $bodyXml .= '<formula>'.Cell::escapeXml((string) $rule[$formulaKey]).'</formula>';
                    }
                }
            } elseif ($type === 'containsText') {
                $attrs .= ' operator="containsText" text="'.Cell::escapeXml((string) ($rule['text'] ?? '')).'"';
            } elseif ($type === 'top10') {
                $attrs .= ' rank="'.max(1, (int) ($rule['rank'] ?? 10)).'"'
                    .' percent="'.(! empty($rule['percent']) ? '1' : '0').'"'
                    .' bottom="'.(! empty($rule['bottom']) ? '1' : '0').'"';
                if (isset($rule['formula'])) {
                    $bodyXml .= '<formula>'.Cell::escapeXml((string) $rule['formula']).'</formula>';
                }
            } elseif ($type === 'colorScale') {
                $bodyXml .= $this->buildColorScaleXml($rule);
            } elseif ($type === 'dataBar') {
                $bodyXml .= $this->buildDataBarXml($rule);
            } elseif ($type === 'iconSet') {
                $bodyXml .= $this->buildIconSetXml($rule);
            } elseif (isset($rule['formula'])) {
                $bodyXml .= '<formula>'.Cell::escapeXml((string) $rule['formula']).'</formula>';
            }
            $grouped[$sqref][] = '<cfRule '.$attrs.'>'.$bodyXml.'</cfRule>';
        }
        if ($grouped === []) {
            return '';
        }
        $xml = '';
        foreach ($grouped as $sqref => $cfRules) {
            $xml .= '<conditionalFormatting sqref="'.Cell::escapeXml($sqref).'">'.implode('', $cfRules).'</conditionalFormatting>';
        }

        return $xml;
    }

    /**
     * 构建三色阶条件格式 XML
     *
     * @param  array<string,mixed>  $rule
     * @return string 字符串结果
     */
    private function buildColorScaleXml(array $rule): string
    {
        $cfvos = is_array($rule['cfvo'] ?? null) ? $rule['cfvo'] : [
            ['type' => 'min'],
            ['type' => 'percentile', 'val' => 50],
            ['type' => 'max'],
        ];
        $colors = is_array($rule['colors'] ?? null) ? $rule['colors'] : ['F8696B', 'FFEB84', '63BE7B'];
        $cfvoXml = '';
        foreach ($cfvos as $cfvo) {
            if (! is_array($cfvo)) {
                continue;
            }
            $attrs = ' type="'.Cell::escapeXml((string) ($cfvo['type'] ?? 'min')).'"';
            if (isset($cfvo['val'])) {
                $attrs .= ' val="'.Cell::escapeXml((string) $cfvo['val']).'"';
            }
            $cfvoXml .= '<cfvo'.$attrs.'/>';
        }
        $colorXml = '';
        foreach ($colors as $color) {
            $colorXml .= '<color rgb="'.$this->normalizeArgb((string) $color).'"/>';
        }

        return '<colorScale>'.$cfvoXml.$colorXml.'</colorScale>';
    }

    /**
     * 构建数据条条件格式 XML
     *
     * @param  array<string,mixed>  $rule
     * @return string 字符串结果
     */
    private function buildDataBarXml(array $rule): string
    {
        $attrs = '';
        if (isset($rule['minLength'])) {
            $attrs .= ' minLength="'.max(0, min(100, (int) $rule['minLength'])).'"';
        }
        if (isset($rule['maxLength'])) {
            $attrs .= ' maxLength="'.max(0, min(100, (int) $rule['maxLength'])).'"';
        }
        if (array_key_exists('showValue', $rule)) {
            $attrs .= ' showValue="'.((bool) $rule['showValue'] ? '1' : '0').'"';
        }
        $cfvo = is_array($rule['cfvo'] ?? null) ? $rule['cfvo'] : [
            ['type' => 'min'],
            ['type' => 'max'],
        ];
        $cfvoXml = '';
        foreach ($cfvo as $item) {
            if (! is_array($item)) {
                continue;
            }
            $itemAttrs = ' type="'.Cell::escapeXml((string) ($item['type'] ?? 'min')).'"';
            if (isset($item['val'])) {
                $itemAttrs .= ' val="'.Cell::escapeXml((string) $item['val']).'"';
            }
            $cfvoXml .= '<cfvo'.$itemAttrs.'/>';
        }
        $color = isset($rule['color']) ? (string) $rule['color'] : '638EC6';

        return '<dataBar'.$attrs.'>'.$cfvoXml.'<color rgb="'.$this->normalizeArgb($color).'"/></dataBar>';
    }

    /**
     * 构建图标集条件格式 XML
     *
     * @param  array<string,mixed>  $rule
     * @return string 字符串结果
     */
    private function buildIconSetXml(array $rule): string
    {
        $iconSet = preg_replace('/[^A-Za-z0-9]/', '', (string) ($rule['iconSet'] ?? '3TrafficLights1')) ?: '3TrafficLights1';
        $attrs = ' iconSet="'.Cell::escapeXml($iconSet).'"';
        if (array_key_exists('showValue', $rule)) {
            $attrs .= ' showValue="'.((bool) $rule['showValue'] ? '1' : '0').'"';
        }
        if (! empty($rule['reverse'])) {
            $attrs .= ' reverse="1"';
        }
        $cfvos = is_array($rule['cfvo'] ?? null) ? $rule['cfvo'] : [
            ['type' => 'percent', 'val' => 0],
            ['type' => 'percent', 'val' => 33],
            ['type' => 'percent', 'val' => 67],
        ];
        $cfvoXml = '';
        foreach ($cfvos as $cfvo) {
            if (! is_array($cfvo)) {
                continue;
            }
            $cfvoXml .= '<cfvo type="'.Cell::escapeXml((string) ($cfvo['type'] ?? 'percent')).'"'
                .' val="'.Cell::escapeXml((string) ($cfvo['val'] ?? 0)).'"/>';
        }

        return '<iconSet'.$attrs.'>'.$cfvoXml.'</iconSet>';
    }

    /**
     * 构建数据验证规则
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildDataValidations(array $options): string
    {
        $rules = $options['dataValidations'] ?? [];
        if (! is_array($rules) || $rules === []) {
            return '';
        }
        $items = '';
        $count = 0;
        foreach ($rules as $rule) {
            if (! is_array($rule) || ! isset($rule['range']) || ! is_string($rule['range'])) {
                continue;
            }
            $attrs = 'type="'.Cell::escapeXml((string) ($rule['type'] ?? 'list'))
                .'" sqref="'.Cell::escapeXml(strtoupper(trim($rule['range']))).'"';
            if (isset($rule['operator'])) {
                $attrs .= ' operator="'.Cell::escapeXml((string) $rule['operator']).'"';
            }
            if (isset($rule['allowBlank']) && $rule['allowBlank'] === false) {
                $attrs .= ' allowBlank="0"';
            } else {
                $attrs .= ' allowBlank="1"';
            }
            $attrs .= ' showErrorMessage="'.(($rule['showErrorMessage'] ?? true) ? '1' : '0').'"';
            if (isset($rule['errorStyle']) && in_array(strtolower((string) $rule['errorStyle']), ['stop', 'warning', 'information'], true)) {
                $attrs .= ' errorStyle="'.strtolower((string) $rule['errorStyle']).'"';
            }
            if (array_key_exists('showInputMessage', $rule)) {
                $attrs .= ' showInputMessage="'.((bool) $rule['showInputMessage'] ? '1' : '0').'"';
            }
            if (! empty($rule['showDropDown'])) {
                $attrs .= ' showDropDown="1"';
            }
            foreach (['errorTitle' => 'errorTitle', 'error' => 'error', 'promptTitle' => 'promptTitle', 'prompt' => 'prompt'] as $ruleKey => $attrName) {
                if (isset($rule[$ruleKey]) && is_string($rule[$ruleKey])) {
                    $attrs .= ' '.$attrName.'="'.Cell::escapeXml($rule[$ruleKey]).'"';
                }
            }
            $formula1 = isset($rule['formula1']) ? '<formula1>'.Cell::escapeXml((string) $rule['formula1']).'</formula1>' : '';
            $formula2 = isset($rule['formula2']) ? '<formula2>'.Cell::escapeXml((string) $rule['formula2']).'</formula2>' : '';
            $items .= '<dataValidation '.$attrs.'>'.$formula1.$formula2.'</dataValidation>';
            $count++;
        }

        return $count > 0 ? '<dataValidations count="'.$count.'">'.$items.'</dataValidations>' : '';
    }

    /**
     * 构建单元格超链接
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildHyperlinks(array $options): string
    {
        $links = $options['hyperlinks'] ?? [];
        if (! is_array($links) || $links === []) {
            return '';
        }
        $items = '';
        $count = 0;
        foreach ($links as $ref => $target) {
            if (! is_string($ref) || ! is_string($target) || $target === '') {
                continue;
            }
            $ref = strtoupper(trim($ref));
            if (preg_match('/^([A-Z]{1,3})([1-9]\d{0,6})$/', $ref) !== 1) {
                continue;
            }
            if (str_starts_with($target, '#')) {
                $items .= '<hyperlink ref="'.$ref.'" location="'.Cell::escapeXml(substr($target, 1)).'" display="'.Cell::escapeXml($ref).'"/>';
            } else {
                $items .= '<hyperlink ref="'.$ref.'" r:id="rIdLink'.($count + 1).'" display="'.Cell::escapeXml($ref).'"/>';
            }
            $count++;
        }

        return $count > 0 ? '<hyperlinks>'.$items.'</hyperlinks>' : '';
    }

    /**
     * 构建页面设置
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildPageSetup(array $options): string
    {
        $orientation = ($options['pageOrientation'] ?? '') === 'landscape' ? 'landscape' : null;
        $fitToWidth = isset($options['fitToWidth']) ? (int) $options['fitToWidth'] : null;
        $fitToHeight = isset($options['fitToHeight']) ? (int) $options['fitToHeight'] : null;
        $paperSize = isset($options['paperSize']) ? (int) $options['paperSize'] : null;
        $scale = isset($options['scale']) ? (int) $options['scale'] : null;
        $firstPageNumber = isset($options['firstPageNumber']) ? (int) $options['firstPageNumber'] : null;
        $pageOrder = isset($options['pageOrder']) && strtolower((string) $options['pageOrder']) === 'overThenDown'
            ? 'overThenDown' : null;
        if ($orientation === null && $fitToWidth === null && $fitToHeight === null
            && $paperSize === null && $scale === null && $firstPageNumber === null && $pageOrder === null) {
            return '';
        }
        $attrs = '';
        if ($paperSize !== null && $paperSize > 0) {
            $attrs .= ' paperSize="'.$paperSize.'"';
        }
        if ($orientation !== null) {
            $attrs .= ' orientation="'.$orientation.'"';
        }
        if ($fitToWidth !== null) {
            $attrs .= ' fitToWidth="'.$fitToWidth.'"';
        }
        if ($fitToHeight !== null) {
            $attrs .= ' fitToHeight="'.$fitToHeight.'"';
        }
        if ($scale !== null && $scale > 0) {
            $attrs .= ' scale="'.min(400, max(10, $scale)).'"';
        }
        if ($firstPageNumber !== null && $firstPageNumber > 0) {
            $attrs .= ' firstPageNumber="'.$firstPageNumber.'" useFirstPageNumber="1"';
        }
        if ($pageOrder !== null) {
            $attrs .= ' pageOrder="'.$pageOrder.'"';
        }

        return '<pageSetup'.$attrs.'/>';
    }

    /**
     * 构建打印选项（居中、网格线、行号列标）
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildPrintOptions(array $options): string
    {
        $printOptions = $options['printOptions'] ?? [];
        if (! is_array($printOptions) || $printOptions === []) {
            return '';
        }
        $attrs = '';
        foreach (['horizontalCentered', 'verticalCentered', 'gridLines', 'headings'] as $name) {
            if (array_key_exists($name, $printOptions)) {
                $attrs .= ' '.$name.'="'.((bool) $printOptions[$name] ? '1' : '0').'"';
            }
        }

        return $attrs !== '' ? '<printOptions'.$attrs.'/>' : '';
    }

    /**
     * 构建自定义页边距
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildPageMargins(array $options): string
    {
        $margins = $options['pageMargins'] ?? [];
        $defaults = ['left' => 0.7, 'right' => 0.7, 'top' => 0.75, 'bottom' => 0.75, 'header' => 0.3, 'footer' => 0.3];
        if (is_array($margins)) {
            foreach ($defaults as $key => $default) {
                if (isset($margins[$key]) && is_numeric($margins[$key])) {
                    $defaults[$key] = max(0, (float) $margins[$key]);
                }
            }
        }
        $attrs = '';
        foreach ($defaults as $key => $value) {
            $attrs .= ' '.$key.'="'.rtrim(rtrim(sprintf('%.2f', $value), '0'), '.').'"';
        }

        return '<pageMargins'.$attrs.'/>';
    }

    /**
     * 构建页眉页脚（支持 &L &C &R 与 &P &N &D 等 Excel 占位符）
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildHeaderFooter(array $options): string
    {
        $headerFooter = $options['headerFooter'] ?? [];
        if (! is_array($headerFooter) || $headerFooter === []) {
            return '';
        }
        $allowed = ['oddHeader', 'oddFooter', 'evenHeader', 'evenFooter', 'firstHeader', 'firstFooter'];
        $content = '';
        foreach ($allowed as $key) {
            if (isset($headerFooter[$key]) && is_string($headerFooter[$key])) {
                $content .= '<'.$key.'>'.Cell::escapeXml($headerFooter[$key]).'</'.$key.'>';
            }
        }
        if ($content === '') {
            return '';
        }
        $attrs = '';
        if (! empty($headerFooter['differentOddEven'])) {
            $attrs .= ' differentOddEven="1"';
        }
        if (! empty($headerFooter['differentFirst'])) {
            $attrs .= ' differentFirst="1"';
        }

        return '<headerFooter'.$attrs.'>'.$content.'</headerFooter>';
    }

    /**
     * 构建手动水平分页符
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildRowBreaks(array $options): string
    {
        $breaks = $options['breakRows'] ?? [];
        if (! is_array($breaks) || $breaks === []) {
            return '';
        }
        $items = '';
        $count = 0;
        foreach ($breaks as $rowNumber) {
            $rowNumber = (int) $rowNumber;
            if ($rowNumber < 1 || $rowNumber > Cell::MAX_ROWS) {
                continue;
            }
            $items .= '<brk id="'.($rowNumber - 1).'" max="16383" man="1"/>';
            $count++;
        }

        return $count > 0 ? '<rowBreaks count="'.$count.'" manualBreakCount="'.$count.'">'.$items.'</rowBreaks>' : '';
    }

    /**
     * 构建手动垂直分页符
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildColumnBreaks(array $options): string
    {
        $breaks = $options['breakCols'] ?? [];
        if (! is_array($breaks) || $breaks === []) {
            return '';
        }
        $items = '';
        $count = 0;
        foreach ($breaks as $column) {
            $columnIndex = is_int($column) ? $column : Cell::columnToIndex((string) $column);
            if ($columnIndex < 1 || $columnIndex >= Cell::MAX_COLUMNS) {
                continue;
            }
            $items .= '<brk id="'.($columnIndex - 1).'" max="1048575" man="1"/>';
            $count++;
        }

        return $count > 0 ? '<colBreaks count="'.$count.'" manualBreakCount="'.$count.'">'.$items.'</colBreaks>' : '';
    }

    /**
     * 构建 sheetViews（冻结窗格）
     *
     * @param  array<string,mixed>  $options
     * @return string 字符串结果
     */
    private function buildSheetViews(array $options): string
    {
        $viewAttrs = ' workbookViewId="0"';
        if (array_key_exists('showGridLines', $options)) {
            $viewAttrs .= ' showGridLines="'.((bool) $options['showGridLines'] ? '1' : '0').'"';
        }
        if (isset($options['zoomScale'])) {
            $viewAttrs .= ' zoomScale="'.min(400, max(10, (int) $options['zoomScale'])).'"';
        }
        if (! empty($options['tabSelected'])) {
            $viewAttrs .= ' tabSelected="1"';
        }
        if (! empty($options['rtl'])) {
            $viewAttrs .= ' rightToLeft="1"';
        }
        $freeze = $options['freeze'] ?? '';
        if (! is_string($freeze) || preg_match('/^([A-Z]+)(\d+)$/i', $freeze, $matches) !== 1) {
            return '<sheetViews><sheetView'.$viewAttrs.'/></sheetViews>';
        }

        $colIndex = Cell::columnToIndex($matches[1]);
        $row = (int) $matches[2] - 1;
        if ($colIndex < 0 || $row < 0) {
            return '<sheetViews><sheetView'.$viewAttrs.'/></sheetViews>';
        }
        $activePane = match (true) {
            $colIndex > 0 && $row > 0 => 'bottomRight',
            $colIndex > 0 => 'topRight',
            default => 'bottomLeft',
        };

        return '<sheetViews><sheetView'.$viewAttrs.'><pane xSplit="'.$colIndex.'" ySplit="'.$row
            .'" topLeftCell="'.Cell::escapeXml(strtoupper($matches[1].$matches[2])).'" activePane="'.$activePane
            .'" state="frozen"/></sheetView></sheetViews>';
    }

    /**
     * 单列显示宽度估算
     *
     * 取样前 200 行该列范围单元格的显示串长度（CJK 全角按 2 计，日期按 Y-m-d，
     * 数字按最短表示），取最大值 +2 作留白，钳制 8~60。
     *
     * @param  array<int,array<int,mixed>>  $rows
     * @param  int  $fromCol  起始列索引（含）
     * @param  int  $toCol  结束列索引（含）
     * @return float 浮点数结果
     */
    private function estimateAutoWidth(array $rows, int $fromCol, int $toCol): float
    {
        $displayLength = static function (mixed $value): int {
            if ($value === null) {
                return 0;
            }
            if ($value instanceof DateTimeInterface) {
                return 10; // 近似 yyyy-mm-dd
            }
            if (is_bool($value)) {
                return 5;
            }
            if (is_int($value) || is_float($value)) {
                return strlen((string) $value);
            }
            $text = (string) $value;
            $halfWidth = 0;
            for ($charIndex = 0, $length = mb_strlen($text, 'UTF-8'); $charIndex < $length; $charIndex++) {
                $char = mb_substr($text, $charIndex, 1, 'UTF-8');
                $halfWidth += strlen($char) > 1 ? 2 : 1;
            }

            return $halfWidth;
        };

        $max = 0;
        $sampleRows = array_slice($rows, 0, 200);
        foreach ($sampleRows as $row) {
            if (! is_array($row)) {
                continue;
            }
            for ($colIndex = $fromCol; $colIndex <= $toCol; $colIndex++) {
                $max = max($max, $displayLength($row[$colIndex] ?? null));
            }
        }

        return (float) max(8, min(60, $max + 2));
    }

    /**
     * 构建列宽定义
     *
     * widths 支持 'auto' 自适应——整表 `'widths' => 'auto'` 或单列
     * `'widths' => ['A' => 'auto', 'B' => 14]`。按单元格显示宽度（CJK 全角按 2
     * 计）取样前 200 行估算，钳制在 8~60 字符宽之间。
     *
     * @param  array<string,mixed>  $options
     * @param  array<int,array<int,mixed>>  $rows
     * @param  int  $maxCol  参数 maxCol
     * @return string 字符串结果
     */
    private function buildColumns(array $options, int $maxCol, array $rows = []): string
    {
        $widths = $options['widths'] ?? [];
        $columns = [];
        // 整表自适应：'widths' => 'auto' 展开为逐列 auto
        if ($widths === 'auto') {
            $widths = [];
            for ($expandIndex = 0; $expandIndex < $maxCol; $expandIndex++) {
                $widths[Cell::indexToColumn($expandIndex)] = 'auto';
            }
        }
        if (is_array($widths)) {
            foreach ($widths as $key => $setting) {
                $bounds = is_int($key)
                    ? [$key, $key, $key, $key]
: $this->parseRangeBounds((string) $key);
                if ($bounds === null) {
                    continue;
                }
                $width = is_array($setting) ? ($setting['width'] ?? null) : $setting;
                $hidden = is_array($setting) && ! empty($setting['hidden']);
                $outlineLevel = is_array($setting) ? (int) ($setting['outlineLevel'] ?? 0) : 0;
                if ($width === 'auto') {
                    $width = $this->estimateAutoWidth($rows, $bounds[2], $bounds[3]);
                }
                $collapsed = is_array($setting) && ! empty($setting['collapsed']);
                $widthValue = $width !== null ? (float) $width : 0.0;
                if ($widthValue <= 0 && ! $hidden && $outlineLevel === 0) {
                    continue;
                }
                $columns[] = [
                    'min' => $bounds[2] + 1,
                    'max' => $bounds[3] + 1,
                    'width' => $widthValue,
                    'hidden' => $hidden,
                    'outline_level' => $outlineLevel,
                    'collapsed' => $collapsed,
                ];
            }
        }
        $hiddenCols = $options['hiddenCols'] ?? [];
        if (is_string($hiddenCols)) {
            $hiddenCols = [$hiddenCols];
        }
        if (is_array($hiddenCols)) {
            foreach ($hiddenCols as $range) {
                $bounds = $this->parseRangeBounds((string) $range);
                if ($bounds !== null) {
                    $columns[] = [
                        'min' => $bounds[2] + 1,
                        'max' => $bounds[3] + 1,
                        'width' => 0.0,
                        'hidden' => true,
                    ];
                }
            }
        }
        $outline = $options['outline'] ?? [];
        if (is_array($outline) && isset($outline['cols']) && is_array($outline['cols'])) {
            foreach ($outline['cols'] as $group) {
                if (! is_array($group) || ! isset($group['range'])) {
                    continue;
                }
                $bounds = Cell::parseColumnRange((string) $group['range']);
                if ($bounds === null) {
                    continue;
                }
                $columns[] = [
                    'min' => $bounds[0] + 1,
                    'max' => min($bounds[1] + 1, 16384),
                    'width' => 0.0,
                    'hidden' => ! empty($group['collapsed']),
                    'outline_level' => min(7, max(1, (int) ($group['level'] ?? 1))),
                    'collapsed' => (bool) ($group['collapsed'] ?? false),
                ];
            }
        }
        // 列级默认样式：按列区间注册 xf 索引，支持与宽度/隐藏/分级折叠组合使用
        $columnStyles = is_array($options['columnStyles'] ?? null) ? $options['columnStyles'] : [];
        $styleById = [];
        if ($columnStyles !== []) {
            foreach ($columnStyles as $colRange => $styleSpec) {
                if (! is_array($styleSpec)) {
                    continue;
                }
                $bounds = $this->parseRangeBounds((string) $colRange);
                if ($bounds === null || ($bounds[0] !== 0 || $bounds[1] !== 1048575)) {
                    continue;
                }
                $styleById[] = [
                    'min' => $bounds[2] + 1,
                    'max' => $bounds[3] + 1,
                    'style' => $this->registerStyle($styleSpec),
                ];
            }
        }
        if ($columns === [] && $styleById === []) {
            return '';
        }

        $resolveColumnStyle = static function (int $min, int $max) use ($styleById): int {
            foreach ($styleById as $item) {
                if ($item['min'] <= $min && $item['max'] >= $max) {
                    return $item['style'];
                }
            }

            return 0;
        };
        $covered = array_fill(0, 16385, false);
        $xml = '<cols>';
        foreach ($columns as $column) {
            if ($column['min'] > 16384 || $column['max'] > 16384 || $column['min'] > $column['max']) {
                continue;
            }
            $attrs = ' min="'.$column['min'].'" max="'.$column['max'].'" customWidth="1"';
            if ($column['width'] > 0) {
                $attrs .= ' width="'.rtrim(rtrim(sprintf('%.2f', $column['width']), '0'), '.').'"';
            }
            if ($column['hidden']) {
                $attrs .= ' hidden="1"';
            }
            if (($column['outline_level'] ?? 0) > 0) {
                $attrs .= ' outlineLevel="'.$column['outline_level'].'"';
                if ($column['collapsed'] ?? false) {
                    $attrs .= ' collapsed="1"';
                }
            }
            $styleId = $resolveColumnStyle($column['min'], $column['max']);
            if ($styleId > 0) {
                $attrs .= ' style="'.$styleId.'" customFormat="1"';
            }
            for ($colNumber = $column['min']; $colNumber <= $column['max']; $colNumber++) {
                $covered[$colNumber] = true;
            }
            $xml .= '<col'.$attrs.'/>';
        }
        // 未出现在宽度/隐藏配置中的纯样式列区间：单独输出 <col> 条目
        if ($styleById !== []) {
            $colNumber = 1;
            while ($colNumber <= 16384) {
                $styleId = $resolveColumnStyle($colNumber, $colNumber);
                if ($styleId === 0 || $covered[$colNumber]) {
                    $colNumber++;
                    continue;
                }
                $start = $colNumber;
                while ($colNumber <= 16384 && ! $covered[$colNumber] && $resolveColumnStyle($colNumber, $colNumber) === $styleId) {
                    $colNumber++;
                }
                $xml .= '<col min="'.$start.'" max="'.($colNumber - 1).'" style="'.$styleId.'" customFormat="1"/>';
            }
        }
        $xml .= '</cols>';

        return $xml;
    }

    /**
     * 写出侧公式安全闸（与读侧 Security::checkFormula 共用 formulaRisk 分类）
     *
     * 策略：高危（DDE/XLM/命令管道）一律拒绝写出——导出的是数据表格，不存在合法
     * 使用场景；medium（WEBSERVICE 等外带函数）默认放行但计入 $this->flaggedFormulas，
     * 由 meta()['flagged_formulas'] 透出供上层告警。
     *
     * @param  string  $formula  公式文本（不含前导 =）
     * @param  string  $ref  单元格引用
     */
    private function guardFormulaSafety(string $formula, string $ref): void
    {
        $hit = Security::formulaRisk($formula);
        if ($hit === null) {
            return;
        }
        if ($hit['level'] === 'high') {
            throw new WriteException("单元格 {$ref} 的公式被安全策略拒绝写出（{$hit['reason']}）");
        }
        $this->flaggedFormulas[$ref] = $hit['reason'];
    }

    /**
     * 写出时被标记的 medium 级外带公式清单（高危公式会直接抛异常拒绝写出）
     *
     * @return array<string,string> 单元格引用 => 原因
     *
     * @example $builder->flaggedFormulas() → ['B2' => '外带/远程数据函数']
     * @scenario 导出后审计：把不可信业务数据转 xlsx 时收集被放行的外带函数告警
     */
    public function flaggedFormulas(): array
    {
        return $this->flaggedFormulas;
    }

    /**
     * 构建富文本单元格（inlineStr + 多段 rPr，导入端可按纯文本完整读回）
     *
     * 每个片段支持 text / bold / italic / strike / underline / color / size / font / vert_align。
     *
     * @param  string  $ref  单元格坐标
     * @param  array<int,mixed>  $runs  富文本片段列表
     * @param  int  $style  单元格样式索引
     * @return string XML 片段
     */
    private function buildRichTextCell(string $ref, array $runs, int $style): string
    {
        $styleAttr = $style > 0 ? ' s="'.$style.'"' : '';
        $runXml = '';
        $totalLength = 0;
        $maxRuns = 100;
        $underlineMap = ['single' => 'single', 'double' => 'double', 'singleaccounting' => 'singleAccounting', 'doubleaccounting' => 'doubleAccounting'];
        foreach ($runs as $run) {
            if (! is_array($run) || $totalLength >= 32767 || $maxRuns-- <= 0) {
                continue;
            }
            $text = is_scalar($run['text'] ?? null) ? (string) $run['text'] : '';
            if ($text === '') {
                continue;
            }
            $totalLength += mb_strlen($text, 'UTF-8');
            $rPr = '';
            if (isset($run['font']) && is_string($run['font']) && trim($run['font']) !== '') {
                $rPr .= '<rFont val="'.Cell::escapeXml(mb_substr(trim($run['font']), 0, 255, 'UTF-8')).'"/>';
            }
            if (! empty($run['bold'])) {
                $rPr .= '<b/>';
            }
            if (! empty($run['italic'])) {
                $rPr .= '<i/>';
            }
            if (! empty($run['strike'])) {
                $rPr .= '<strike/>';
            }
            if (isset($run['underline']) && is_string($run['underline'])) {
                $underlineKey = strtolower(trim($run['underline']));
                if (isset($underlineMap[$underlineKey])) {
                    $rPr .= '<u val="'.$underlineMap[$underlineKey].'"/>';
                }
            }
            $vertAlign = $run['vert_align'] ?? null;
            if (in_array($vertAlign, ['superscript', 'subscript', 'baseline'], true)) {
                $rPr .= '<vertAlign val="'.$vertAlign.'"/>';
            }
            if (isset($run['size']) && is_numeric($run['size'])) {
                $size = (float) $run['size'];
                if (is_finite($size) && $size > 0) {
                    $rPr .= '<sz val="'.max(1, min(409, $size)).'"/>';
                }
            }
            if (isset($run['color'])) {
                $rPr .= '<color rgb="'.$this->normalizeArgb((string) $run['color']).'"/>';
            }
            $runXml .= '<r>'.($rPr !== '' ? '<rPr>'.$rPr.'</rPr>' : '')
                .'<t xml:space="preserve">'.Cell::escapeXml($text).'</t></r>';
        }
        if ($runXml === '') {
            return '<c r="'.$ref.'"'.$styleAttr.' t="inlineStr"><is><t></t></is></c>';
        }

        return '<c r="'.$ref.'"'.$styleAttr.' t="inlineStr"><is>'.$runXml.'</is></c>';
    }

    /**
     * 构建单个单元格（支持显式公式与单元格类型控制）
     *
     * @param  array<string,mixed>  $options
     * @param  mixed  $explicitFormula  formulas 映射中该单元格的公式定义（字符串或 ['formula'=>'...','value'=>...]）
     * @param  string|null  $cellType  cellTypes 映射中该单元格的显式类型
     * @param  string  $sheetName  当前工作表名，用于公式求值上下文
     */
    private function buildCell(
        mixed $value,
        int $colIndex,
        int $rowIndex,
        array $options,
        int $style = 0,
        mixed $explicitFormula = null,
        ?string $cellType = null,
        string $sheetName = ''
    ): string {
        $ref = Cell::indexToColumn($colIndex).($rowIndex + 1);
        $styleAttr = $style > 0 ? ' s="'.$style.'"' : '';

        // 显式公式单元格（formulas 映射优先于值）
        if ($explicitFormula !== null) {
            $formulaText = is_array($explicitFormula)
                ? (string) ($explicitFormula['formula'] ?? '')
: (string) $explicitFormula;
            $formulaText = ltrim($formulaText, '=');
            $this->guardFormulaSafety($formulaText, $ref);
            $cachedValue = is_array($explicitFormula) && array_key_exists('value', $explicitFormula)
                ? $explicitFormula['value']
                : $this->computeCachedValue($sheetName, $ref);

            return '<c r="'.$ref.'"'.$styleAttr.$this->cachedValueXml($cachedValue).'>'
                .'<f>'.Cell::escapeXml($formulaText).'</f>'.$this->cachedValueElement($cachedValue).'</c>';
        }

        $normalizedType = $cellType !== null ? strtolower(trim($cellType)) : '';
        if (in_array($normalizedType, ['text', 's', 'inlineStr'], true)) {
            $text = is_scalar($value) ? (string) $value : '';
            if ($normalizedType === 'inlinestr') {
                return '<c r="'.$ref.'"'.$styleAttr.' t="inlineStr"><is><t xml:space="preserve">'
                    .Cell::escapeXml($text).'</t></is></c>';
            }

            return '<c r="'.$ref.'"'.$styleAttr.' t="s"><v>'.$this->addSharedString($text).'</v></c>';
        }
        if (in_array($normalizedType, ['error', 'e'], true)) {
            $error = is_scalar($value) ? strtoupper(trim((string) $value)) : '#VALUE!';
            $allowedErrors = ['#NULL!', '#DIV/0!', '#VALUE!', '#REF!', '#NAME?', '#NUM!', '#N/A', '#GETTING_DATA', '#SPILL!', '#CALC!'];
            if (! in_array($error, $allowedErrors, true)) {
                $error = '#VALUE!';
            }

            return '<c r="'.$ref.'"'.$styleAttr.' t="e"><v>'.$error.'</v></c>';
        }
        if (in_array($normalizedType, ['formula', 'f'], true)) {
            $formulaText = ltrim(is_scalar($value) ? (string) $value : '', '=');
            $this->guardFormulaSafety($formulaText, $ref);
            $cachedValue = $this->computeCachedValue($sheetName, $ref);

            return '<c r="'.$ref.'"'.$styleAttr.$this->cachedValueXml($cachedValue).'><f>'
                .Cell::escapeXml($formulaText).'</f>'.$this->cachedValueElement($cachedValue).'</c>';
        }

        if ($value instanceof DateTimeInterface || $normalizedType === 'date') {
            $dateStyle = $style > 0 ? $style : 2;
            if ($value instanceof DateTimeInterface) {
                $serial = $this->toExcelSerial($value);
            } elseif (is_numeric($value)) {
                $serial = Cell::formatNumber((float) $value);
            } else {
                try {
                    $serial = $this->toExcelSerial(new \DateTimeImmutable((string) $value));
                } catch (\Throwable) {
                    // 非法日期字符串降级为文本，避免破坏整个工作簿
                    return '<c r="'.$ref.'"'.$styleAttr.' t="s"><v>'.$this->addSharedString((string) $value).'</v></c>';
                }
            }

            // Excel 1900 日期序列号合法区间 0..2958465（1900-01-01..9999-12-31），越界降级为文本
            $numericSerial = is_numeric($serial) ? (float) $serial : NAN;
            if (! is_finite($numericSerial) || $numericSerial < 0 || $numericSerial > 2958465.99999999) {
                $fallback = is_scalar($value) ? (string) $value : '';

                return '<c r="'.$ref.'"'.$styleAttr.' t="s"><v>'.$this->addSharedString($fallback).'</v></c>';
            }

            return '<c r="'.$ref.'" s="'.$dateStyle.'"><v>'.$serial.'</v></c>';
        }
        if (is_bool($value) || $normalizedType === 'boolean') {
            $trueValue = is_bool($value) ? $value : in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);

            return '<c r="'.$ref.'"'.$styleAttr.' t="b"><v>'.($trueValue ? '1' : '0').'</v></c>';
        }
        if (is_int($value) || is_float($value) || $normalizedType === 'number') {
            if (is_float($value) && ! is_finite($value)) {
                // NAN / INF 写入 Excel 会损坏文件，降级为错误值
                return '<c r="'.$ref.'"'.$styleAttr.' t="e"><v>#NUM!</v></c>';
            }
            $scalarText = is_int($value) || is_float($value)
                ? OfficeUtil::formatNumber($value) // 避免受 php.ini precision 影响截断有效数字
                : (is_scalar($value) ? (string) $value : null);
            $parsed = OfficeUtil::parseNumberText($scalarText);
            // 超长数字字符串一旦按数值写入 Excel 会丢失末位精度，降级为文本精确保留
            if (is_string($parsed)) {
                return '<c r="'.$ref.'"'.$styleAttr.' t="s"><v>'.$this->addSharedString($parsed).'</v></c>';
            }
            $number = $parsed ?? 0;

            return '<c r="'.$ref.'"'.$styleAttr.'><v>'.Cell::formatNumber($number).'</v></c>';
        }

        $string = is_string($value) ? $value : (is_scalar($value) ? (string) $value : '');
        if ($this->sheetFormulasEnabled($options) && str_starts_with($string, '=')) {
            // 显式开启时才写入公式，默认按纯文本处理以防公式注入
            $this->guardFormulaSafety(substr($string, 1), $ref);
            $cachedValue = $this->computeCachedValue($sheetName, $ref);

            return '<c r="'.$ref.'"'.$styleAttr.$this->cachedValueXml($cachedValue).'><f>'
                .Cell::escapeXml(substr($string, 1)).'</f>'.$this->cachedValueElement($cachedValue).'</c>';
        }

        return '<c r="'.$ref.'"'.$styleAttr.' t="s"><v>'.$this->addSharedString($string).'</v></c>';
    }

    /**
     * 计算单个公式单元格的缓存值（未登记公式或禁用求值时返回 null）。
     *
     * @param  string  $sheetName  工作表名
     * @param  string  $ref  单元格坐标
     * @return mixed 计算结果
     */
    private function computeCachedValue(string $sheetName, string $ref): mixed
    {
        if ($this->formulaEngine === null || ! $this->formulaEngine->hasFormula($sheetName, $ref)) {
            return null;
        }

        return $this->formulaEngine->value($sheetName, $ref);
    }

    /**
     * 根据缓存值类型生成单元格 t 属性（Excel 标准：str/b/e/数值默认）。
     *
     * @param  mixed  $value  缓存值
     * @return string 类型属性片段
     */
    private function cachedValueXml(mixed $value): string
    {
        if (Formula::isError($value)) {
            return ' t="e"';
        }
        if (is_string($value)) {
            return ' t="str"';
        }
        if (is_bool($value)) {
            return ' t="b"';
        }

        return '';
    }

    /**
     * 根据缓存值类型生成 <v> 元素内容。
     *
     * @param  mixed  $value  缓存值
     * @return string <v> XML 片段
     */
    private function cachedValueElement(mixed $value): string
    {
        if ($value === null) {
            return '<v></v>';
        }
        if (is_bool($value)) {
            return '<v>'.($value ? '1' : '0').'</v>';
        }
        if (is_int($value) || is_float($value)) {
            return is_float($value) && ! is_finite($value)
                ? '<v>#NUM!</v>' : '<v>'.Cell::formatNumber($value).'</v>';
        }

        return '<v>'.Cell::escapeXml((string) $value).'</v>';
    }

    /**
     * 解析并构建行分组大纲级别映射
     *
     * @param  array<string,mixed>  $options
     * @param  int  $maxRow  参数 maxRow
     * @return array<int,array{level:int,collapsed:bool}>
     */
    private function buildOutlineRowLevels(array $options, int $maxRow): array
    {
        $outline = $options['outline'] ?? [];
        if (! is_array($outline) || ! isset($outline['rows']) || ! is_array($outline['rows'])) {
            return [];
        }
        $levels = [];
        foreach ($outline['rows'] as $group) {
            if (! is_array($group) || ! isset($group['range'])) {
                continue;
            }
            $bounds = Cell::parseRowRange((string) $group['range']);
            if ($bounds === null) {
                continue;
            }
            $level = min(7, max(1, (int) ($group['level'] ?? 1)));
            $collapsed = (bool) ($group['collapsed'] ?? false);
            for ($rowIndex = $bounds[0]; $rowIndex <= min($bounds[1], $maxRow - 1); $rowIndex++) {
                $collapsedHere = $collapsed && $rowIndex === $bounds[1];
                if (! isset($levels[$rowIndex]) || $level > $levels[$rowIndex]['level']) {
                    $levels[$rowIndex] = ['level' => $level, 'collapsed' => $collapsedHere];
                } elseif ($collapsedHere) {
                    $levels[$rowIndex]['collapsed'] = true;
                }
            }
        }

        return $levels;
    }

    /* ------------------------------------------------------------------------
     * 单元格图片导出（Excel richValue / WPS DISPIMG / 标准 drawing）
     * ---------------------------------------------------------------------- */

    /**
     * 按工作表顺序展平全部图片项
     *
     * @return list<array<string,mixed>>
     */
    private function flattenImages(): array
    {
        if ($this->flattenedImagesCache !== null) {
            return $this->flattenedImagesCache;
        }
        $result = [];
        foreach ($this->sheetImages as $images) {
            foreach ($images as $image) {
                $result[] = $image;
            }
        }
        $this->flattenedImagesCache = $result;

        return $result;
    }

    /**
     * 构建 Microsoft Excel 365「置入单元格」元数据链路：xl/metadata.xml
     *
     * 结构与 Excel 365 真实文件一致：valueMetadata/bk[index] → futureMetadata/bk[v]/rvb[i]
     *
     * @param  int  $count  数量
     * @return string 字符串结果
     */
    private function buildRichValueMetadataXml(int $count): string
    {
        $future = '';
        $values = '';
        for ($index = 0; $index < $count; $index++) {
            $future .= '<bk><extLst><ext uri="{3e2802c4-a4d2-4d8b-9148-e3be6c30e623}">'
                .'<xlrd:rvb i="'.$index.'"/></ext></extLst></bk>';
            $values .= '<bk><rc t="1" v="'.$index.'"/></bk>';
        }

        return $this->xmlHeader()
            .'<metadata xmlns="'.self::NS_MAIN.'" xmlns:xlrd="'.self::NS_RICH_DATA.'">'
            .'<metadataTypes count="1"><metadataType name="XLRICHVALUE" minSupportedVersion="120000"'
            .' copy="1" pasteAll="1" pasteValues="1" merge="1" splitFirst="1" rowColShift="1"'
            .' clearFormats="1" clearComments="1" assign="1" coerce="1"/></metadataTypes>'
            .'<futureMetadata name="XLRICHVALUE" count="'.$count.'">'.$future.'</futureMetadata>'
            .'<valueMetadata count="'.$count.'">'.$values.'</valueMetadata>'
            .'</metadata>';
    }

    /**
     * 构建 xl/richData/rdrichvalue.xml：单元格图片值序列
     *
     * @param  list<array<string,mixed>>  $images
     * @return string 字符串结果
     */
    private function buildRichValueDataXml(array $images): string
    {
        $relIndex = [];
        $index = 0;
        foreach (array_keys($this->exportMedia) as $mediaKey) {
            $relIndex[$mediaKey] = $index++;
        }

        $xml = $this->xmlHeader();
        $xml .= '<rvData xmlns="'.self::NS_RICH_DATA.'" count="'.count($images).'">';
        foreach ($images as $image) {
            $alt = (string) ($image['alt'] ?? '');
            $structure = $alt !== '' ? 0 : 1;
            $xml .= '<rv s="'.$structure.'"><v>'.($relIndex[$image['mediaKey']] ?? 0).'</v><v>5</v>';
            if ($alt !== '') {
                $xml .= '<v>'.Cell::escapeXml($alt).'</v>';
            }
            $xml .= '</rv>';
        }
        $xml .= '</rvData>';

        return $xml;
    }

    /**
     * 构建 xl/richData/rdrichvaluestructure.xml：_localImage 结构定义
     *
     * @return string 字符串结果
     */
    private function buildRichValueStructureXml(): string
    {
        return $this->xmlHeader()
            .'<rvStructures xmlns="'.self::NS_RICH_DATA.'" count="2">'
            .'<s t="_localImage"><k n="_rvRel:LocalImageIdentifier" t="i"/><k n="CalcOrigin" t="i"/><k n="Text" t="s"/></s>'
            .'<s t="_localImage"><k n="_rvRel:LocalImageIdentifier" t="i"/><k n="CalcOrigin" t="i"/></s>'
            .'</rvStructures>';
    }

    /**
     * 构建 xl/richData/rdRichValueTypes.xml：富值全局键定义
     *
     * @return string 字符串结果
     */
    private function buildRichValueTypesXml(): string
    {
        return $this->xmlHeader()
            .'<rvTypesInfo xmlns="http://schemas.microsoft.com/office/spreadsheetml/2017/richdata2"'
            .' xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" mc:Ignorable="x"'
            .' xmlns:x="'.self::NS_MAIN.'"><global><keyFlags>'
            .'<key name="_Self"><flag name="ExcludeFromFile" value="1"/><flag name="ExcludeFromCalcComparison" value="1"/></key>'
            .'<key name="_DisplayString"><flag name="ExcludeFromCalcComparison" value="1"/></key>'
            .'</keyFlags></global></rvTypesInfo>';
    }

    /**
     * 构建 xl/richData/richValueRel.xml：富值关系序号列表
     *
     * @return string 字符串结果
     */
    private function buildRichValueRelXml(): string
    {
        $rels = '';
        for ($index = 1; $index <= count($this->exportMedia); $index++) {
            $rels .= '<rel r:id="rId'.$index.'"/>';
        }

        return $this->xmlHeader()
            .'<richValueRels xmlns="'.self::NS_RICH_VALUE_REL.'" xmlns:r="'.self::NS_REL.'">'
            .$rels.'</richValueRels>';
    }

    /**
     * 构建 xl/richData/_rels/richValueRel.xml.rels：关系 ID 到媒体文件
     *
     * @return string 字符串结果
     */
    private function buildRichValueRelRelsXml(): string
    {
        $xml = $this->xmlHeader();
        $xml .= '<Relationships xmlns="'.self::NS_PKG_REL.'">';
        $index = 1;
        foreach ($this->exportMedia as $media) {
            $xml .= '<Relationship Id="rId'.$index++.'" Type="'.self::NS_REL.'/image"'
                .' Target="../media/image'.$media['index'].'.'.$media['extension'].'"/>';
        }
        $xml .= '</Relationships>';

        return $xml;
    }

    /**
     * 规范化全部工作表的图片配置，校验 magic bytes、尺寸并去重媒体
     */
    private function normalizeImages(): void
    {
        $this->exportMedia = [];
        $this->sheetImages = [];
        $this->wpsImageCells = [];
        $this->richValueImageCells = [];
        $this->flattenedImagesCache = null;
        $mediaIndex = 0;
        $globalRid = 0;
        $total = 0;

        foreach ($this->sheets as $sheetIndex => $sheet) {
            $this->sheetImages[$sheetIndex] = [];
            $this->wpsImageCells[$sheetIndex] = [];
            $this->richValueImageCells[$sheetIndex] = [];
            $images = $sheet['options']['images'] ?? [];
            if (! is_array($images)) {
                throw new InvalidArgumentException('工作表 images 选项必须为数组');
            }

            // 兼容简洁写法：['C2' => '/path/a.png'] 或 ['C2' => ['path' => '/a.png', ...]]
            $normalizedImages = [];
            foreach ($images as $imageKey => $image) {
                if (is_string($imageKey) && preg_match('/^([A-Z]{1,3}[1-9]\d{0,6})$/i', $imageKey) === 1) {
                    if (is_string($image)) {
                        $normalizedImages[] = ['cell' => strtoupper($imageKey), 'path' => $image];
                        continue;
                    }
                    if (is_array($image) && ! isset($image['cell'])) {
                        // 多图同单元格：['C2' => ['/a.png', '/b.png']] 或 ['C2' => [['path'=>...], ['path'=>...]]]
                        if (! isset($image['path']) && ! isset($image['data'])) {
                            foreach ($image as $multipleImage) {
                                if (is_string($multipleImage)) {
                                    $normalizedImages[] = ['cell' => strtoupper($imageKey), 'path' => $multipleImage];
                                } elseif (is_array($multipleImage)) {
                                    $multipleImage['cell'] = strtoupper($imageKey);
                                    $normalizedImages[] = $multipleImage;
                                }
                            }
                            continue;
                        }
                        $image['cell'] = strtoupper($imageKey);
                        $normalizedImages[] = $image;
                        continue;
                    }
                }
                $normalizedImages[] = $image;
            }

            $rId = 0;
            foreach ($normalizedImages as $image) {
                if (! is_array($image)) {
                    throw new InvalidArgumentException('工作表图片配置必须为数组');
                }
                if (++$total > self::MAX_IMAGE_COUNT) {
                    throw new LimitExceededException('导出图片数量超过上限（'.self::MAX_IMAGE_COUNT.'）');
                }

                $cell = strtoupper(trim((string) ($image['cell'] ?? '')));
                if (preg_match('/^([A-Z]{1,3})([1-9]\d{0,6})$/', $cell, $matches) !== 1) {
                    throw new InvalidArgumentException("图片锚点单元格坐标非法：{$cell}");
                }
                $col = Cell::columnToIndex($matches[1]);
                $row = (int) $matches[2] - 1;
                if ($col < 0 || $col > 16383 || $row < 0 || $row > 1048575) {
                    throw new InvalidArgumentException("图片锚点单元格超出 Excel 范围：{$cell}");
                }

                // 只接受真实图片字节：path 与 data 二选一，绝不根据扩展名猜测格式
                if (isset($image['data']) && is_string($image['data'])) {
                    $data = $image['data'];
                } elseif (isset($image['path']) && is_string($image['path'])) {
                    $path = $image['path'];
                    if (str_contains($path, "\0")) {
                        throw new InvalidArgumentException('图片路径包含非法的 NUL 字节');
                    }
                    if (! is_file($path) || ! is_readable($path)) {
                        throw new InvalidFormatException("图片文件不存在或不可读：{$path}");
                    }
                    // 读取前先做体积预检，避免把超大文件先整份载入内存再判定超限
                    $fileSize = @filesize($path);
                    if ($fileSize !== false && $fileSize > self::MAX_IMAGE_BYTES) {
                        throw new LimitExceededException("图片超过大小上限（{$fileSize} > ".self::MAX_IMAGE_BYTES.' 字节）');
                    }
                    $data = file_get_contents($path);
                    if ($data === false) {
                        throw new InvalidFormatException("无法读取图片文件：{$path}");
                    }
                } else {
                    throw new InvalidArgumentException('图片配置必须提供 path 或 data');
                }

                $size = strlen($data);
                if ($size > self::MAX_IMAGE_BYTES) {
                    throw new LimitExceededException("图片超过大小上限（{$size} > ".self::MAX_IMAGE_BYTES.' 字节）');
                }
                $extension = $this->detectImageExtension($data);
                if ($extension === null) {
                    throw new InvalidFormatException('图片不是受支持的格式（仅 PNG/JPEG/GIF/BMP/WebP）');
                }

                // 相同图片字节复用同一媒体文件，避免重复入包膨胀体积
                $mediaKey = hash('sha256', $data);
                if (! isset($this->exportMedia[$mediaKey])) {
                    $mediaIndex++;
                    $this->exportMedia[$mediaKey] = [
                        'index' => $mediaIndex,
                        'extension' => $extension,
                        'data' => $data,
                    ];
                }

                [$naturalWidth, $naturalHeight] = $this->detectImageDimensions($data, $extension);
                $width = isset($image['width']) ? (int) $image['width'] : $naturalWidth;
                $height = isset($image['height']) ? (int) $image['height'] : $naturalHeight;
                if ($width <= 0 || $height <= 0 || $width > 10000 || $height > 10000) {
                    throw new InvalidArgumentException("图片显示尺寸非法：{$width}×{$height}");
                }

                $offsetX = isset($image['offset_x']) && is_numeric($image['offset_x'])
                    ? max(0, (int) ((float) $image['offset_x'] * self::EMU_PER_PIXEL)) : 0;
                $offsetY = isset($image['offset_y']) && is_numeric($image['offset_y'])
                    ? max(0, (int) ((float) $image['offset_y'] * self::EMU_PER_PIXEL)) : 0;
                $scale = isset($image['scale']) && is_numeric($image['scale']) && (float) $image['scale'] > 0
                    ? min(10.0, (float) $image['scale']) : 1.0;

                $rId++;
                $globalRid++;
                // WPS 所有工作表共用一份 cellimages.xml.rels，关系 ID 必须全局唯一；
                // drawing 模式每个工作表有独立 drawingN.xml.rels，按工作表从 rId1 起即可
                $relId = $this->imageMode === self::IMAGE_MODE_WPS ? 'rId'.$globalRid : 'rId'.$rId;
                // WPS 图片 ID 与真实样本一致：ID_ + 32 位大写十六进制，
                // 由工作表、坐标与媒体哈希派生，保证同一工作簿内唯一且可复现
                $wpsId = 'ID_'.strtoupper(substr(hash('sha256', $sheetIndex.':'.$cell.':'.$mediaKey), 0, 32));
                $this->sheetImages[$sheetIndex][] = [
                    'col' => $col,
                    'row' => $row,
                    'ref' => $cell,
                    'mediaKey' => $mediaKey,
                    'cx' => (int) round($width * self::EMU_PER_PIXEL * $scale),
                    'cy' => (int) round($height * self::EMU_PER_PIXEL * $scale),
                    'offset_x' => $offsetX,
                    'offset_y' => $offsetY,
                    'name' => '图片 '.$rId,
                    'rId' => $relId,
                    'wpsId' => $wpsId,
                    'alt' => isset($image['alt']) && is_string($image['alt']) ? $image['alt'] : '',
                ];
                if ($this->imageMode === self::IMAGE_MODE_WPS) {
                    if (isset($this->wpsImageCells[$sheetIndex][$cell])) {
                        throw new InvalidArgumentException("WPS 单元格内嵌模式每个单元格仅支持一张图片（{$cell}），多图请使用 IMAGE_MODE_DRAWING");
                    }
                    $this->wpsImageCells[$sheetIndex][$cell] = $wpsId;
                }
            }
        }

        // Microsoft 365 单元格内嵌图片：vm 为 1 起始的全局元数据序号，与 rdrichvalue.xml 顺序一致
        if ($this->imageMode === self::IMAGE_MODE_EXCEL) {
            $vmIndex = 0;
            foreach ($this->sheetImages as $sheetIndex => $items) {
                foreach ($items as $item) {
                    $vmIndex++;
                    if (isset($this->richValueImageCells[$sheetIndex][$item['ref']])) {
                        throw new InvalidArgumentException("Excel 单元格内嵌模式每个单元格仅支持一张图片（{$item['ref']}），多图请使用 IMAGE_MODE_DRAWING");
                    }
                    $this->richValueImageCells[$sheetIndex][$item['ref']] = $vmIndex;
                }
            }
        }
    }

    /**
     * 通过 magic bytes 识别图片真实格式
     *
     * @param  string  $data  数据
     * @return ?string ?string 类型结果
     */
    private function detectImageExtension(string $data): ?string
    {
        if (strlen($data) < 12) {
            return null;
        }
        if (substr($data, 0, 8) === "\x89PNG\r\n\x1a\n") {
            return 'png';
        }
        if (substr($data, 0, 3) === "\xFF\xD8\xFF") {
            return 'jpg';
        }
        if (substr($data, 0, 6) === 'GIF87a' || substr($data, 0, 6) === 'GIF89a') {
            return 'gif';
        }
        if (substr($data, 0, 2) === 'BM') {
            return 'bmp';
        }
        if (substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP') {
            return 'webp';
        }

        return null;
    }

    /**
     * 从图片文件头解析原始像素尺寸，失败时返回 100×100 兜底
     *
     * 复用共享 OfficeUtil::imageSize()，与 Word 侧规则完全一致，
     * 覆盖 PNG/JPEG/GIF/BMP（含 OS/2 DIB12）/WebP 并内置截断安全校验。
     *
     * @param  string  $data  数据
     * @param  string  $extension  参数 extension
     * @return array{0:int,1:int}
     */
    private function detectImageDimensions(string $data, string $extension): array
    {
        return OfficeUtil::imageSize($data) ?? [100, 100];
    }

    /**
     * 构建工作表 → drawing 关系文件
     *
     * @param  int  $sheetIndex  工作表索引
     * @return string 字符串结果
     */
    private function buildSheetRels(int $sheetIndex): string
    {
        return $this->xmlHeader()
            .'<Relationships xmlns="'.self::NS_PKG_REL.'">'
            .'<Relationship Id="rId1" Type="'.self::NS_REL.'/drawing" Target="../drawings/drawing'.($sheetIndex + 1).'.xml"/>'
            .'</Relationships>';
    }

    /**
     * 构建 drawing XML：每张图片使用 oneCellAnchor 锚定到指定单元格左上角
     *
     * @param  list<array{col:int,row:int,mediaKey:string,cx:int,cy:int,name:string,rId:string}>  $images
     * @return string 字符串结果
     */
    private function buildDrawingXml(array $images): string
    {
        $xml = $this->xmlHeader();
        $xml .= '<xdr:wsDr xmlns:xdr="'.self::NS_XDR.'" xmlns:a="'.self::NS_A.'" xmlns:r="'.self::NS_REL.'">';
        $picId = 1;
        foreach ($images as $image) {
            $picId++;
            $xml .= '<xdr:oneCellAnchor>';
            $xml .= '<xdr:from><xdr:col>'.$image['col'].'</xdr:col><xdr:colOff>'.($image['offset_x'] ?? 0).'</xdr:colOff>'
                .'<xdr:row>'.$image['row'].'</xdr:row><xdr:rowOff>'.($image['offset_y'] ?? 0).'</xdr:rowOff></xdr:from>';
            $xml .= '<xdr:ext cx="'.$image['cx'].'" cy="'.$image['cy'].'"/>';
            $xml .= '<xdr:pic>';
            $xml .= '<xdr:nvPicPr><xdr:cNvPr id="'.$picId.'" name="'.Cell::escapeXml($image['name']).'"/>'
                .'<xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>';
            $xml .= '<xdr:blipFill><a:blip r:embed="'.$image['rId'].'"/>'
                .'<a:stretch><a:fillRect/></a:stretch></xdr:blipFill>';
            $xml .= '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$image['cx'].'" cy="'.$image['cy'].'"/></a:xfrm>'
                .'<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>';
            $xml .= '</xdr:pic>';
            $xml .= '<xdr:clientData/>';
            $xml .= '</xdr:oneCellAnchor>';
        }
        $xml .= '</xdr:wsDr>';

        return $xml;
    }

    /**
     * 构建 drawing → 图片媒体关系文件
     *
     * @param  list<array{col:int,row:int,mediaKey:string,cx:int,cy:int,name:string,rId:string}>  $images
     * @return string 字符串结果
     */
    private function buildDrawingRels(array $images): string
    {
        $xml = $this->xmlHeader();
        $xml .= '<Relationships xmlns="'.self::NS_PKG_REL.'">';
        foreach ($images as $image) {
            $media = $this->exportMedia[$image['mediaKey']];
            $xml .= '<Relationship Id="'.$image['rId'].'" Type="'.self::NS_REL.'/image" '
                .'Target="../media/image'.$media['index'].'.'.$media['extension'].'"/>';
        }
        $xml .= '</Relationships>';

        return $xml;
    }

    /**
     * 构建 WPS 单元格内嵌图片定义（xl/cellimages.xml）
     *
     * 结构严格对照真实 WPS 样本：etc:cellImages → etc:cellImage → xdr:pic →
     * xdr:cNvPr@name（DISPIMG 图片 ID）→ a:blip@r:embed（关系 ID）。
     *
     * @param  list<array{col:int,row:int,mediaKey:string,cx:int,cy:int,name:string,rId:string,wpsId:string}>  $images
     * @return string 字符串结果
     */
    private function buildWpsCellImagesXml(array $images): string
    {
        $xml = $this->xmlHeader();
        $xml .= '<etc:cellImages xmlns:xdr="'.self::NS_XDR.'" xmlns:r="'.self::NS_REL
            .'" xmlns:a="'.self::NS_A.'" xmlns:etc="'.self::NS_ETC.'">';

        $picId = 1;
        foreach ($images as $image) {
            $picId++;
            $wpsId = Cell::escapeXml($image['wpsId']);
            // 严格对齐 WPS 原生样本：cNvPr@name 与 @descr 同为 DISPIMG 图片 ID，
            // a:blip 仅带 r:embed，a:xfrm 偏移固定 0,0（归属由单元格 DISPIMG 公式决定），
            // 尺寸由 a:ext 提供；命名空间只在根节点声明一次，避免部分 WPS 版本解析失败。
            $xml .= '<etc:cellImage><xdr:pic>'
                .'<xdr:nvPicPr><xdr:cNvPr id="'.$picId.'" name="'.$wpsId.'" descr="'.$wpsId.'"/>'
                .'<xdr:cNvPicPr/></xdr:nvPicPr>'
                .'<xdr:blipFill><a:blip r:embed="'.$image['rId'].'"/>'
                .'<a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
                .'<xdr:spPr><a:xfrm><a:off x="0" y="0"/>'
                .'<a:ext cx="'.$image['cx'].'" cy="'.$image['cy'].'"/></a:xfrm>'
                .'<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>'
                .'<a:noFill/><a:ln w="9525"><a:noFill/></a:ln></xdr:spPr>'
                .'</xdr:pic></etc:cellImage>';
        }
        $xml .= '</etc:cellImages>';

        return $xml;
    }

    /**
     * 构建 WPS 单元格图片关系文件（xl/_rels/cellimages.xml.rels）
     *
     * @param  list<array{col:int,row:int,mediaKey:string,cx:int,cy:int,name:string,rId:string,wpsId:string}>  $images
     * @return string 字符串结果
     */
    private function buildWpsCellImagesRels(array $images): string
    {
        $xml = $this->xmlHeader();
        $xml .= '<Relationships xmlns="'.self::NS_PKG_REL.'">';
        foreach ($images as $image) {
            $media = $this->exportMedia[$image['mediaKey']];
            $xml .= '<Relationship Id="'.$image['rId'].'" Type="'.self::NS_REL.'/image" '
                .'Target="media/image'.$media['index'].'.'.$media['extension'].'"/>';
        }
        $xml .= '</Relationships>';

        return $xml;
    }

    /* ------------------------------------------------------------------------
     * 通用工具
     * ---------------------------------------------------------------------- */

    /**
     * 确保至少添加了一个工作表（空工作簿结构不明确，显式拒绝以免生成歧义文件）
     */
    private function assertHasSheets(): void
    {
        if ($this->sheets === []) {
            throw new ExcelException('请先添加至少一个工作表');
        }
    }

    /**
     * 重置共享字符串表
     */
    private function resetStrings(): void
    {
        $this->sharedStrings = [];
        $this->sharedStringIndex = [];
    }

    /**
     * 添加共享字符串并返回索引（相同字符串复用）
     *
     * @param  string  $value  值
     * @return int 整数结果（字节数/索引/数量）
     */
    private function addSharedString(string $value): int
    {
        // Excel 单元格文本上限 32767 字符，超限会损坏文件，按字符数安全截断
        if (mb_strlen($value, 'UTF-8') > 32767) {
            $value = mb_substr($value, 0, 32767, 'UTF-8');
        }
        if (isset($this->sharedStringIndex[$value])) {
            return $this->sharedStringIndex[$value];
        }
        $index = count($this->sharedStrings);
        $this->sharedStrings[] = $value;
        $this->sharedStringIndex[$value] = $index;

        return $index;
    }

    /**
     * 数字转字符串：完整保留浮点精度
     *
     * PHP 的 (string)$float 受 ini precision（默认 14）限制，会截断有效数字
     * （实测 0.12345678901234566 → 0.12345678901235），导致写入 Excel 的数值失真。
     * json_encode 使用 serialize_precision（默认 -1，最短往返表示）保留完整精度，
     * 是 PHP 官方推荐的浮点无损序列化方式。
     *
     * @param  int|float  $value  值
     * @return string 字符串结果
     */
    private static function formatNumber(int|float $value): string
    {
        $encoded = json_encode($value);

        return $encoded === false ? (string) $value : $encoded;
    }

    /**
     * XML 声明头
     *
     * @return string 字符串结果
     */
    private function xmlHeader(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    }

    /**
     * XML 文本转义
     *
     * 除标准实体转义外，必须剔除 XML 1.0 不允许的控制字符，
     * 否则用户输入中的 U+0000~U+0008 等字节会写入非法 XML，导致文件打不开。
     *
     * @param  string  $value  值
     * @return string 字符串结果
     */
    private static function xmlEscape(string $value): string
    {
        // 保留制表符(09)、换行(0A)、回车(0D)，剔除其余 C0 控制字符
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? $value;
        // 剔除 UTF-8 中孤立的代理项编码（ED A0 80 ~ ED BF BF），这类字节序列非法且会破坏 XML。
        // 不能用 \x{D800}-\x{DFFF} 配合 /u（PCRE 拒绝该范围），改按字节匹配。
        $value = preg_replace('/\xED[\xA0-\xBF][\x80-\xBF]/', '', $value) ?? $value;

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * 清理工作表名称（Excel 限制 31 字符且禁用部分符号）
     *
     * @param  string  $name  名称
     * @return string 字符串结果
     */
    private function sanitizeSheetName(string $name): string
    {
        // 控制字符会破坏 XML 与 Excel 布局，先剔除
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', trim($name)) ?? '';
        $name = str_replace(['\\', '/', '?', '*', '[', ']', ':'], '_', $name);
        $name = mb_substr($name, 0, 31);

        return $name !== '' ? $name : 'Sheet';
    }

    /**
     * 清洗下载文件名：移除路径分隔符、控制字符与 HTTP 头危险字符
     *
     * @param  string  $name  名称
     * @return string 字符串结果
     */
    private function sanitizeFileName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', trim($name)) ?? '';
        $name = str_replace(['/', '\\', '"', ';', ':', '*', '?', '<', '>', '|'], '_', $name);
        $name = trim($name, '. ');

        return $name !== '' ? mb_substr($name, 0, 120) : '';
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
     * Excel 列字母转 0 起始列索引
     *
     * @param  string  $letters  参数 letters
     * @return int 整数结果（字节数/索引/数量）
     */
    private function colLetterToIndex(string $letters): int
    {
        if (preg_match('/^[A-Z]+$/i', $letters) !== 1) {
            return -1;
        }
        $index = 0;
        foreach (str_split(strtoupper($letters)) as $char) {
            $index = $index * 26 + (ord($char) - 64);
        }

        return $index - 1;
    }

    /**
     * PHP 日期转 Excel 日期序列号（1900 日期系统）
     *
     * Excel 序列号是「与 timezone 无关的墙上时钟天数」：1900-01-01 = 1，
     * 1970-01-01 = 25569。因此必须取对象的年/月/日/时/分/秒「原样」计算，
     * 不能用 getTimestamp()——后者是 UTC 瞬时时间，会引入时区偏移
     * （实测东八区 2026-01-02 00:00:00 用 getTimestamp() 会少 8 小时）。
     * gmmktime() 把传入的墙钟组件按 UTC 组装成秒数，恰好消除时区影响。
     * 另：1900-03-01 之前因 Excel 虚构的 1900-02-29 需减 1 天。
     *
     * @param  DateTimeInterface  $date  参数 date
     * @return string 字符串结果
     */
    private function toExcelSerial(DateTimeInterface $date): string
    {
        return Cell::formatNumber($this->toExcelSerialNumber($date));
    }

    /**
     * 将 DateTimeInterface 转为 Excel 1900 系统日期序列号（数值形式，供公式引擎使用）
     *
     * @param  DateTimeInterface  $date  日期对象
     * @return float Excel 日期序列号
     */
    private function toExcelSerialNumber(DateTimeInterface $date): float
    {
        $wallSeconds = gmmktime(
            (int) $date->format('H'),
            (int) $date->format('i'),
            (int) $date->format('s'),
            (int) $date->format('m'),
            (int) $date->format('d'),
            (int) $date->format('Y')
        );
        $serial = $wallSeconds / 86400 + 25569;
        if ($date->format('Ymd') < '19000301') {
            // Excel 虚构 1900-02-29，导致 1900-03-01 之前的真实日期序列号需减 1
            $serial -= 1;
        }

        return (float) $serial;
    }
}
