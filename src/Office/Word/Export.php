<?php

/**
 * ============================================================================
 * Word 文档导出器（纯 PHP，WPS / Microsoft Office 双兼容）
 * ============================================================================
 *
 * 直接构建符合 ECMA-376 WordprocessingML 规范的 .docx 包，不依赖任何第三方
 * 库或框架。生成策略基于对真实 Office / WPS 样本的逐节点对比分析：
 * - 两家软件读写的是同一套标准 OOXML 部件（document/styles/settings/
 *   fontTable/numbering/media/rels），规范生成即可双端打开
 * - 元素顺序严格按 CT_PPr / CT_RPr / CT_TcPr / CT_TblPr / CT_Inline /
 *   CT_Anchor（含 EG_WrapType）/ CT_AbstractNum / CT_Settings 的 schema 序列，
 *   顺序或取值错误会导致 Word 报「文件已损坏」
 * - 图片使用标准 wp:inline（随文）/ wp:anchor（浮动）DrawingML 结构，
 *   与真实 Office 样本同构
 * - 页面网格用标准 w:docGrid linePitch=360（Office 默认），不使用 WPS 中文
 *   网格（type="lines" linePitch=312），避免跨厂商行距漂移
 *
 * 支持能力：
 * - 标题（1-6 级，内建样式 + 显式格式双保险）、段落、富文本 run（粗斜体、
 *   字号、颜色、高亮、下划线、删除线、上下标、字符缩放、字体）
 * - 段落排版：对齐、缩进（缇 / 2em 字符缩进）、段前段后、行距（倍数/固定/最小）、
 *   分页控制、段边框、底纹、制表位、分栏
 * - 图片：本地路径 / 二进制、行内随文 / 浮动锚点、自动读取像素尺寸、
 *   等比换算、SHA-256 去重、超宽自动适配版心
 * - 表格：表头跨页重复、横向/纵向合并（colspan/rowspan）、列宽、边框、底纹、
 *   斑马纹、单元格对齐与样式、行高
 * - 列表：有序 / 无序多级（numbering.xml）
 * - 超链接（外部 + 内部书签锚点）、书签、域（PAGE / NUMPAGES / TOC）
 * - 页眉页脚：默认 / 首页不同（titlePg）/ 奇偶页不同（evenAndOddHeaders），含页码域
 * - 页面设置（纸张 / 方向 / 边距 / 分栏 / 页码起始）与多分节（addSectionBreak，
 *   分节符冻结快照：横竖混排、局部双栏、每节独立页码）
 * - 批注（comments.xml 部件 + 区间锚点，审阅面板可见）、分栏符
 * - 文档属性（core.xml + app.xml）、字体表
 *
 * @package     zxf\Utils\Office\Word
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word;

use InvalidArgumentException;
use zxf\Utils\Office\FileGuard;
use zxf\Utils\Office\OfficeUtil;
use zxf\Utils\Office\Word\Exception\LimitExceededException;
use zxf\Utils\Office\Word\Exception\SecurityViolationException;
use zxf\Utils\Office\Word\Exception\WriteException;
use zxf\Utils\Office\ZipWriter;

/**
 * Word 文档导出器
 */
final class Export
{
    /** @var string 图片随文模式 */
    public const MODE_INLINE = 'inline';

    /** @var string 图片浮动模式 */
    public const MODE_ANCHOR = 'anchor';

    /** @var string docx MIME */
    public const MIME_DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** @var int 默认最大图片数 */
    public const DEFAULT_MAX_IMAGES = 200;

    /** @var int 默认最大块数 */
    public const DEFAULT_MAX_BLOCKS = 20000;

    /** @var int 默认输出字节上限 100MB */
    public const DEFAULT_MAX_BYTES = 104857600;

    /** @var int 默认单张图片上限 20MB */
    public const DEFAULT_MAX_IMAGE_SIZE = 20971520;

    /** @var array<int,array<string,mixed>> 文档块序列（段落/表格/图片…） */
    private array $blocks = [];

    /** @var array<string,mixed> 页面设置（start_page=页码起始，type=分节类型 nextpage/continuous 等） */
    private array $page = [
        'size' => 'A4',
        'orientation' => 'portrait',
        'margins' => ['top' => 720, 'right' => 1080, 'bottom' => 720, 'left' => 1080, 'header' => 425, 'footer' => 340, 'gutter' => 0],
        'columns' => 1,
        'column_space' => 720,
        'start_page' => null,
        'type' => 'nextPage',
    ];

    /** @var array<string,mixed>|null 文字水印定义（text/color/opacity/size/rotation，页眉 VML 实现，双厂商兼容） */
    private ?array $watermark = null;

    /** @var array<string,mixed>|null 封面页定义（title/subtitle/meta/date 等，构建期前置到文档开头） */
    private ?array $cover = null;

    /** @var array<string,mixed> 文档属性（title/creator/subject/keywords/description/company…） */
    private array $properties = [];

    /** @var array<string,mixed> 基础样式（base_font/base_font_east_asia/base_size） */
    private array $baseStyle = [];

    /** @var array<string,array|string> 页眉定义：type（default/first/even）=> 定义 */
    private array $headerDefinitions = [];

    /** @var array<string,array|string> 页脚定义：type（default/first/even）=> 定义 */
    private array $footerDefinitions = [];

    /** @var array<int,array{author:string,initials:string,date:string,text:string}> 批注清单（渲染期按出现顺序注册，ID=下标） */
    private array $comments = [];

    /** @var int 图片关系计数（去重后实际写入 media 的数量） */
    private int $imageCount = 0;

    /** @var int docPr 全局唯一 ID */
    private int $docPrId = 1;

    /** @var int 书签 ID 分配器 */
    private int $bookmarkId = 100;

    /** @var array<int,array{id:string,type:string,target:string,external:bool,scope:string}> 关系表（按宿主部件分组） */
    private array $relationships = [];

    /** @var string 当前关系归属部件：'' = word/document.xml，其余为页眉/页脚部件路径 */
    private string $relationshipScope = '';

    /** @var string|null 最近一次 save() 实际写入路径（含扩展名安全改写） */
    private ?string $savedFilePath = null;

    /** @var array<string,int> 各部件关系 ID 分配器（'' 从 10 起，1~9 留给固定部件） */
    private array $relationshipCounters = ['' => 9];

    /** @var array<string,string> 图片 SHA-256 => media 部件路径（去重复用） */
    private array $mediaByHash = [];

    /** @var array<string,string> media 部件路径 => 二进制内容 */
    private array $mediaParts = [];

    /** @var array<string,string> media 部件路径 => 扩展名（供 Content_Types） */
    private array $mediaExtensions = [];

    /** @var array<string,int> 附件 SHA-256 => 嵌入序号（同文件去重复用） */
    private array $attachmentHashes = [];

    /** @var array<int,array{part:string,name:string,prog_id:string,size:int}> 附件清单（渲染期分配关系 ID） */
    private array $attachments = [];

    /** @var array<int,string> 附件序号 => 二进制（多次构建幂等复用） */
    private array $attachmentBinaries = [];

    /** @var string|null 附件图标关系 ID（惰性注册一次） */
    private ?string $attachmentIconRid = null;

    /** @var array<string,int> 允许嵌入的附件扩展名 => 估算 ProgID 分类 */
    private const ATTACHMENT_EXTENSIONS = [
        'pdf', 'txt', 'md', 'csv', 'json', 'xml', 'log',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'png', 'jpg', 'jpeg', 'gif', 'bmp', 'webp',
    ];

    /** @var int 单个附件字节上限（默认 20MB） */
    private const DEFAULT_MAX_ATTACHMENT_SIZE = 20971520;

    /** @var array<string,string> 文档用到的字体名 */
    private array $fontNames = [];

    /** @var bool 是否使用编号（按需写入 numbering.xml） */
    private bool $usesNumbering = false;

    /** @var bool 是否包含 TOC 域（settings 写 updateFields 提示打开时刷新） */
    private bool $hasToc = false;

    /** @var int 文档默认缩放百分比（10..400） */
    private int $zoom = 100;

    /** @var bool 是否强制打开时更新域 */
    private bool $updateFields = false;

    /** @var int 图片数量上限 */
    private int $maxImages = self::DEFAULT_MAX_IMAGES;

    /** @var int 块数上限 */
    private int $maxBlocks = self::DEFAULT_MAX_BLOCKS;

    /** @var int 输出字节上限 */
    private int $maxBytes = self::DEFAULT_MAX_BYTES;

    /** @var int 单张图片字节上限 */
    private int $maxImageSize = self::DEFAULT_MAX_IMAGE_SIZE;

    /** @var array<string,array{kind:string,type:string,rid?:string,part:string,xml?:string}> 页眉页脚部件注册表（构建期填充 rid/xml） */
    private array $headerFooterParts = [];

    /** @var string|null 批注部件关系 ID（comments.xml 注册一次） */
    private ?string $commentsRid = null;

    /* ---------------------------------------------------------------- 配置 */

    /**
     * 页面设置
     *
     * @param  string|array{0:int,1:int}  $size  纸张名（A4/A3/A5/Letter…）或 [缇宽,缇高]
     * @param  string  $orientation  portrait / landscape
     * @param  array<string,mixed>  $margins  top/right/bottom/left/header/footer/gutter，数字按缇，支持 '2cm'/'12pt'
     * @param  int  $columns  分栏数（>=2 生效）
     * @param  string|int  $column_space  栏间距（缇或带单位）
     * @return static 当前实例（链式调用）
     */
    public function setPage(string|array $size = 'A4', string $orientation = 'portrait', array $margins = [], int $columns = 1, string|int $column_space = 720): static
    {
        $this->page['size'] = $size;
        $this->page['orientation'] = $orientation === 'landscape' ? 'landscape' : 'portrait';
        $defaultMargins = ['top' => 720, 'right' => 1080, 'bottom' => 720, 'left' => 1080, 'header' => 425, 'footer' => 340, 'gutter' => 0];
        $resolvedMargins = [];
        foreach ($defaultMargins as $key => $fallback) {
            $value = $margins[$key] ?? $fallback;
            $resolvedMargins[$key] = max(0, min(31680, Utils::lengthToTwips($value) ?? (int) $fallback));
        }
        $this->page['margins'] = $resolvedMargins;
        // 分栏数钳制在 1..8，栏间距钳制在 0..31680 twips
        $this->page['columns'] = max(1, min(8, $columns));
        $this->page['column_space'] = max(0, min(31680, Utils::lengthToTwips($column_space) ?? 720));

        return $this;
    }

    /**
     * 设置文档默认缩放百分比（对应 word/settings.xml 的 w:zoom）
     *
     * @param  int  $percent  百分比（10..400，默认 100）
     * @return static 当前实例（链式调用）
     */
    public function setZoom(int $percent): static
    {
        $this->zoom = max(10, min(400, $percent));

        return $this;
    }

    /**
     * 设置打开文档时是否提示刷新域（目录、页码等）
     *
     * @param  bool  $update  true 提示刷新，false 不提示
     * @return static 当前实例（链式调用）
     */
    public function setUpdateFields(bool $update): static
    {
        $this->updateFields = $update;

        return $this;
    }

    /**
     * 设置页面边框（w:pgBorders，支持 top/bottom/left/right，传 [] 取消）
     *
     * @param  array<string,mixed>  $borders  边框规格，格式同段落 borders
     * @return static 当前实例（链式调用）
     */
    public function setPageBorders(array $borders): static
    {
        $this->page['borders'] = $borders;

        return $this;
    }

    /**
     * 设置页面垂直对齐方式（w:vAlign：top / center / bottom）
     *
     * @param  string  $align  对齐方式
     * @return static 当前实例（链式调用）
     */
    public function setPageVerticalAlign(string $align): static
    {
        $align = strtolower(trim($align));
        if (in_array($align, ['top', 'center', 'bottom'], true)) {
            $this->page['vertical_align'] = $align;
        }

        return $this;
    }

    /**
     * 文档属性（core.xml / app.xml）
     *
     * @param  array<string,mixed>  $properties  title/subject/creator/keywords/description/last_modified_by/category/company/manager/language/created/modified
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `page`（array，默认 A4 纵向）：页面设置：size/orientation/margins/columns/column_space/start_page/number_format
     *   - `properties`（array，默认 自动生成）：核心属性：title/subject/author/keywords/description/category
     *   - `base_style`（array，默认 Calibri/宋体 10.5pt）：默认样式：font/font_east_asia/size/color/line_spacing/space_before/space_after
     *   - `header`（array|string，默认 无）：默认页眉：文本或含 text/page_number/date/style 的数组
     *   - `footer`（array|string，默认 无）：默认页脚：文本或含 text/page_number/date/style 的数组
     *   - `header_first`（array|string|null，默认 null）：首页不同页眉（需 page.different_first=true）
     *   - `footer_first`（array|string|null，默认 null）：首页不同页脚
     *   - `header_even`（array|string|null，默认 null）：偶数页页眉（需 page.even_odd_headers=true）
     *   - `footer_even`（array|string|null，默认 null）：偶数页页脚
     *   - `number_format`（string|null，默认 null）：页码格式：decimal/upperRoman/lowerRoman/upperLetter/lowerLetter/chineseCounting 等
     *   - `watermark`（array|string|null，默认 null）：VML 文字水印：text/color/opacity/size/rotation
     *   - `cover`（array|null，默认 null）：封面页：title/subtitle/meta/date/color/bottom_lines
     *   - `limits`（array，默认 默认上限）：导出限额：max_blocks/max_images/max_bytes
     *   - `update_fields`（bool，默认 true）：是否在 settings.xml 写入打开时更新域
     *   - `zoom`（int，默认 100）：文档默认缩放百分比
     *
     * @return static 当前实例（链式调用）
     */
    public function setProperties(array $properties): static
    {
        $this->properties = array_merge($this->properties, $properties);

        return $this;
    }

    /**
     * 基础样式：正文字体与字号（未显式指定样式的 run 应用之）
     *
     * @param  array{font?:string,font_east_asia?:string,size?:float,color?:string}  $style
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `page`（array，默认 A4 纵向）：页面设置：size/orientation/margins/columns/column_space/start_page/number_format
     *   - `properties`（array，默认 自动生成）：核心属性：title/subject/author/keywords/description/category
     *   - `base_style`（array，默认 Calibri/宋体 10.5pt）：默认样式：font/font_east_asia/size/color/line_spacing/space_before/space_after
     *   - `header`（array|string，默认 无）：默认页眉：文本或含 text/page_number/date/style 的数组
     *   - `footer`（array|string，默认 无）：默认页脚：文本或含 text/page_number/date/style 的数组
     *   - `header_first`（array|string|null，默认 null）：首页不同页眉（需 page.different_first=true）
     *   - `footer_first`（array|string|null，默认 null）：首页不同页脚
     *   - `header_even`（array|string|null，默认 null）：偶数页页眉（需 page.even_odd_headers=true）
     *   - `footer_even`（array|string|null，默认 null）：偶数页页脚
     *   - `number_format`（string|null，默认 null）：页码格式：decimal/upperRoman/lowerRoman/upperLetter/lowerLetter/chineseCounting 等
     *   - `watermark`（array|string|null，默认 null）：VML 文字水印：text/color/opacity/size/rotation
     *   - `cover`（array|null，默认 null）：封面页：title/subtitle/meta/date/color/bottom_lines
     *   - `limits`（array，默认 默认上限）：导出限额：max_blocks/max_images/max_bytes
     *   - `update_fields`（bool，默认 true）：是否在 settings.xml 写入打开时更新域
     *   - `zoom`（int，默认 100）：文档默认缩放百分比
     *
     * @return static 当前实例（链式调用）
     */
    public function setBaseStyle(array $style): static
    {
        $this->baseStyle = array_merge([
            'font' => Style::FONT_LATIN,
            'font_east_asia' => Style::FONT_SONG,
            'size' => 10.5,
        ], $this->baseStyle, $style);

        return $this;
    }

    /**
     * 设置页眉
     *
     * 支持字符串，或数组：['text'=>…, 'align'=>'center', 'runs'=>[…], 'font_size'=>…, 'color'=>…]
     * $type='first' 单独定义首页页眉（自动开启 titlePg）；$type='even' 偶数页页眉
     * （自动开启 settings 的 evenAndOddHeaders，即「奇偶页不同」）。
     *
     * @param  array<string,mixed>|string|null  $header  null 取消该类型页眉
     * @param  string  $type  default / first / even
     * @return static 当前实例（链式调用）
     */
    public function setHeader(array|string|null $header, string $type = 'default'): static
    {
        $type = in_array($type, ['default', 'first', 'even'], true) ? $type : 'default';
        if ($header === null) {
            unset($this->headerDefinitions[$type]);
        } else {
            $this->headerDefinitions[$type] = $header;
        }

        return $this;
    }

    /**
     * 设置页脚（text 与 page_number 可组合：true/'PAGE' 页码、'X/Y' 第 x 页 共 y 页）
     *
     * @param  array<string,mixed>|string|null  $footer  null 取消该类型页脚
     * @param  string  $type  default / first / even
     * @return static 当前实例（链式调用）
     */
    public function setFooter(array|string|null $footer, string $type = 'default'): static
    {
        $type = in_array($type, ['default', 'first', 'even'], true) ? $type : 'default';
        if ($footer === null) {
            unset($this->footerDefinitions[$type]);
        } else {
            $this->footerDefinitions[$type] = $footer;
        }

        return $this;
    }

    /**
     * 资源上限
     *
     * @param  int  $maxBlocks  最大块数（0=保持默认）
     * @param  int  $maxImages  最大图片数（0=保持默认）
     * @param  int  $maxBytes  输出字节上限（0=保持默认）
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `max_blocks`（int，默认 20000）：最多内容块数
     *   - `max_images`（int，默认 200）：最多图片数
     *   - `max_bytes`（int，默认 104857600）：输出文档最大字节数
     *
     * @return static 当前实例（链式调用）
     */
    public function setLimits(int $maxBlocks = 0, int $maxImages = 0, int $maxBytes = 0): static
    {
        if ($maxBlocks > 0) {
            $this->maxBlocks = $maxBlocks;
        }
        if ($maxImages > 0) {
            $this->maxImages = $maxImages;
        }
        if ($maxBytes > 0) {
            $this->maxBytes = $maxBytes;
        }

        return $this;
    }

    /* ------------------------------------------------------------ 块级入口 */

    /**
     * 添加标题（1-6 级，套用内建 Heading 样式并写显式格式双保险）
     *
     * @param  string  $text  标题文本
     * @param  int  $level  级别 1-6
     * @param  array<string,mixed>  $style  附加段落/字符样式（对齐、颜色、字号等）
     * @return static 当前实例（链式调用）
     */
    public function addHeading(string $text, int $level = 1, array $style = []): static
    {
        $level = max(1, min(6, $level));

        return $this->addBlock(array_merge(['type' => 'heading', 'text' => $text, 'level' => $level], $style));
    }

    /**
     * 添加段落
     *
     * 第一参数传字符串时为纯文本（\n 转软回车、\t 转制表符）；传数组时为 runs
     * 富文本序列，每项可为标量或样式数组：
     * - ['text'=>'加粗红字','bold'=>true,'color'=>'FF0000','font_size'=>14]
     * - ['type'=>'link','text'=>'官网','url'=>'https://…'] 或 ['anchor'=>'书签名']
     * - ['type'=>'image','path'=>'/…/a.png','width'=>'3cm']
     * - ['type'=>'br'] / ['type'=>'tab'] / ['type'=>'page_break']
     *
     * @param  string|array<int,mixed>  $content  文本或 runs 数组
     * @param  array<string,mixed>  $options  段落属性（见 Style::paragraphProperties）
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `type`（string，默认 必填）：块类型：heading/paragraph/table/list/image/rule/comment/page_break/section_break/toc/bookmark/attachment
     *   - `text`（string，默认 ''）：段落或标题文本（自动 XML 转义）
     *   - `level`（int，默认 1）：标题级别 1~9，或列表缩进层级
     *   - `style`（array，默认 []）：段落/文字样式：bold/italic/color/size/font/align/line_spacing/spacing_before/spacing_after/shading/borders/indent
     *   - `runs`（array|null，默认 null）：富文本片段数组，每项含 text 与样式键
     *   - `rows`（array，默认 []）：表格行二维数组（table 块专用）
     *   - `header`（bool，默认 true）：表格首行是否作为表头
     *   - `widths`（array|null，默认 null）：表格列宽配置
     *   - `path`（string|null，默认 null）：图片或附件本地路径
     *   - `data`（string|null，默认 null）：图片或附件二进制内容
     *   - `name`（string|null，默认 null）：附件显示名
     *   - `prog_id`（string，默认 Package）：OLE 附件 ProgID
     *   - `url`（string|null，默认 null）：超链接地址
     *   - `bookmark`（string|null，默认 null）：书签名称
     *
     * @return static 当前实例（链式调用）
     */
    public function addParagraph(string|array $content, array $options = []): static
    {
        if (is_array($content)) {
            $options = array_merge($options, ['type' => 'paragraph', 'runs' => $content]);
        } else {
            $options = array_merge($options, ['type' => 'paragraph', 'text' => $content]);
        }

        return $this->addBlock($options);
    }

    /**
     * 添加图片（独立段落）
     *
     * @param  string|array<string,mixed>  $image  图片路径，或 ['path'=>…|'data'=>…, 'width'=>…, 'height'=>…, 'mode'=>'inline'|'anchor', 'align'=>'center', 'alt'=>…, 'behind'=>bool]
     *        宽/高支持数字（px）或 '5cm'/'2in'/'144pt'；只给一维按原图比例换算
     * @param  array<string,mixed>  $options  附加段落样式或覆盖 $image 的键
     * @return static 当前实例（链式调用）
     */
    public function addImage(string|array $image, array $options = []): static
    {
        if (is_string($image)) {
            $image = array_merge($options, ['path' => $image]);
        } else {
            $image = array_merge($options, $image);
        }
        $image['type'] = 'image';

        return $this->addBlock($image);
    }

    /**
     * 嵌入安全附件（OOXML OLE Package，Word / WPS 均支持双击打开）
     *
     * 仅接受白名单扩展名（不含脚本/可执行/压缩包），单文件默认 ≤ 20MB；
     * 二进制按 SHA-256 去重后写入 word/embeddings/oleObjectN.bin，
     * 文档中渲染为 VML 图标 + o:OLEObject（Type="Embed" ProgID="Package"）。
     * 导入侧默认拒绝嵌入对象，须显式传 ['reject_embedded' => false, 'attachments' => true] 才解析。
     *
     * @param  string|array<string,mixed>  $attachment  文件路径，或 ['path'=>…, 'name'=>…, 'prog_id'=>…]
     * @param  array<string,mixed>  $options  附加选项（name/prog_id）
     * @return static 当前实例（链式调用）
     */
    public function addAttachment(string|array $attachment, array $options = []): static
    {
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
            throw new InvalidArgumentException("不允许嵌入的附件类型：.{$extension}（仅支持文档、文本与图片白名单）");
        }
        $binary = @file_get_contents($path);
        if ($binary === false || $binary === '') {
            throw new InvalidArgumentException("无法读取附件内容：{$path}");
        }
        if (strlen($binary) > self::DEFAULT_MAX_ATTACHMENT_SIZE) {
            throw new LimitExceededException('附件超过 '.self::DEFAULT_MAX_ATTACHMENT_SIZE.' 字节上限');
        }

        $hash = hash('sha256', $binary);
        if (! isset($this->attachmentHashes[$hash])) {
            $index = count($this->attachments) + 1;
            $part = 'word/embeddings/oleObject'.$index.'.bin';
            $this->attachmentHashes[$hash] = $index;
            $this->attachmentBinaries[$index] = $binary;
            $this->mediaParts[$part] = $binary;
            $this->mediaExtensions['bin'] = 'bin';
            $this->attachments[$index] = [
                'part' => $part,
                'name' => $name,
                'prog_id' => (string) ($spec['prog_id'] ?? 'Package'),
                'size' => strlen($binary),
            ];
        }
        $index = $this->attachmentHashes[$hash];

        return $this->addBlock([
            'type' => 'attachment',
            'index' => $index,
            'name' => $name,
        ]);
    }

    /**
     * 添加表格
     *
     * rows：二维数组，单元格为标量或
     * ['text'=>…, 'bold'=>, 'align'=>, 'bg'=>, 'color'=>, 'font_size'=>, 'colspan'=>, 'rowspan'=>, 'valign'=>, 'runs'=>…]
     * options：
     * - header：true（首行为表头）或数组（前置表头行）
     * - widths：列宽数组（数字=缇，支持 '3cm'），缺省按版心均分
     * - borders：表格边框（默认 single），false 无边框
     * - cell_borders：单元格边框覆盖
     * - align：表格整体对齐 left/center/right
     * - header_bg / header_color / header_bold：表头样式
     * - zebra：斑马纹底色（颜色值）或 [保留, 奇数行色]
     * - font_size：全表默认字号（磅）
     * - autofit：true 时 tblLayout=autofit
     * - row_heights：行高数组
     * - cant_split：行禁止跨页拆分
     * - valign：全表单元格垂直对齐
     *
     * @param  array<int,array<int,mixed>>  $rows
     * @param  array<string,mixed>  $options
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `type`（string，默认 必填）：块类型：heading/paragraph/table/list/image/rule/comment/page_break/section_break/toc/bookmark/attachment
     *   - `text`（string，默认 ''）：段落或标题文本（自动 XML 转义）
     *   - `level`（int，默认 1）：标题级别 1~9，或列表缩进层级
     *   - `style`（array，默认 []）：段落/文字样式：bold/italic/color/size/font/align/line_spacing/spacing_before/spacing_after/shading/borders/indent
     *   - `runs`（array|null，默认 null）：富文本片段数组，每项含 text 与样式键
     *   - `rows`（array，默认 []）：表格行二维数组（table 块专用）
     *   - `header`（bool，默认 true）：表格首行是否作为表头
     *   - `widths`（array|null，默认 null）：表格列宽配置
     *   - `path`（string|null，默认 null）：图片或附件本地路径
     *   - `data`（string|null，默认 null）：图片或附件二进制内容
     *   - `name`（string|null，默认 null）：附件显示名
     *   - `prog_id`（string，默认 Package）：OLE 附件 ProgID
     *   - `url`（string|null，默认 null）：超链接地址
     *   - `bookmark`（string|null，默认 null）：书签名称
     *
     * @return static 当前实例（链式调用）
     */
    public function addTable(array $rows, array $options = []): static
    {
        return $this->addBlock(array_merge(['type' => 'table', 'rows' => $rows], $options));
    }

    /**
     * 添加列表（有序/无序）
     *
     * @param  array<int,string|array<string,mixed>>  $items  字符串或 ['text'=>…, 'level'=>0-8, 样式键…]
     * @param  array<string,mixed>  $options  ['ordered'=>bool, 段落/字符样式…]
     * @return static 当前实例（链式调用）
     */
    public function addList(array $items, array $options = []): static
    {
        return $this->addBlock(array_merge(['type' => 'list', 'items' => $items], $options));
    }

    /**
     * 添加分页符
     *
     * @return static 当前实例（链式调用）
     */
    public function addPageBreak(): static
    {
        return $this->addBlock(['type' => 'page_break']);
    }

    /**
     * 添加分节符：冻结当前（或覆盖后的）页面设置，之前的内容归入该节
     *
     * 文档末尾的 body 级 sectPr 作为最后一节，因此分节符数量 = 节数 - 1。
     * 可用于「横竖混排、局部双栏、每节独立页码起始」等场景。
     *
     * @param  array<string,mixed>  $override  本节页面设置覆盖：size/orientation/margins/columns/column_space/start_page/type
     *         type：nextPage（默认）/ continuous（连续）/ evenPage / oddPage
     * @return static 当前实例（链式调用）
     */
    public function addSectionBreak(array $override = []): static
    {
        $snapshot = $this->page;
        if (isset($override['margins']) && is_array($override['margins'])) {
            $mergedMargins = $snapshot['margins'];
            foreach ($override['margins'] as $marginKey => $marginValue) {
                if (! array_key_exists($marginKey, $mergedMargins)) {
                    continue;
                }
                $mergedMargins[$marginKey] = max(0, min(31680, Utils::lengthToTwips($marginValue) ?? (int) $marginValue));
            }
            $snapshot['margins'] = $mergedMargins;
            unset($override['margins']);
        }
        if (isset($override['columns'])) {
            $override['columns'] = max(1, min(8, (int) $override['columns']));
        }
        if (array_key_exists('start_page', $override) && $override['start_page'] !== null) {
            $override['start_page'] = (int) $override['start_page'];
        }
        if (isset($override['number_format'])) {
            // 复用 setPageNumberFormat 的白名单校验（临时切换后还原，避免污染当前设置）
            $previousFormat = $this->page['number_format'] ?? null;
            $this->setPageNumberFormat(null);
            try {
                $this->setPageNumberFormat((string) $override['number_format']);
                $override['number_format'] = $this->page['number_format'];
            } finally {
                if ($previousFormat === null) {
                    unset($this->page['number_format']);
                } else {
                    $this->page['number_format'] = $previousFormat;
                }
            }
        }
        $snapshot = array_merge($snapshot, $override);

        return $this->addBlock(['type' => 'section_break', 'page' => $snapshot]);
    }

    /**
     * 页码起始值（本文档第一节从第几页开始计数；null 恢复默认 1）
     *
     * 对应 sectPr 的 w:pgNumType w:start，WPS / Office 均支持。
     *
     * @param  ?int  $start  起始值
     * @return static 当前实例（链式调用）
     */
    public function setPageStart(?int $start): static
    {
        $this->page['start_page'] = $start;

        return $this;
    }

    /**
     * 页码数字格式
     *
     * 对应 sectPr 的 w:pgNumType w:fmt，与 setPageStart 组合实现「封面不计数、
     * 正文从罗马 I 或阿拉伯 1 重新开始」等书刊排版。WPS / Office 均支持。
     *
     * @param  string|null  $format  decimal（默认）/ upperRoman / lowerRoman /
     *                               upperLetter / lowerLetter / cardinal / ordinal /
     *                               chineseCounting / chineseCountingThousand / chineseLegal；
     *                               null 恢复默认
     *
     * @return static 当前实例（链式调用）
     * @example $export->setPageNumberFormat('upperRoman')  → 页码 I、II、III…
     * @scenario 公文/论文前置部分用罗马页码，正文分节后重开阿拉伯数字
     */
    public function setPageNumberFormat(?string $format): static
    {
        $allowed = ['decimal', 'upperRoman', 'lowerRoman', 'upperLetter', 'lowerLetter',
            'chineseCounting', 'chineseCountingThousand', 'chineseLegal', 'cardinal', 'ordinal'];
        if ($format === null) {
            unset($this->page['number_format']);

            return $this;
        }
        if (! in_array($format, $allowed, true)) {
            throw new InvalidArgumentException("不支持的页码格式：{$format}（可选：".implode('/', $allowed).'）');
        }
        $this->page['number_format'] = $format;

        return $this;
    }

    /**
     * 文字水印：全文每页背景对角斜排文字，页眉 VML 通道实现
     *
     * 采用 Word/WPS 通用的 watermark 惯例：在 default 页眉部件注入 v:shape
     * （textbox + v:textpath + rotation + behindDoc 语义），Office 与 WPS 文字
     * 均按官方"水印"效果渲染。传 null 取消。
     *
     * @param  array<string,mixed>|string|null  $watermark  字符串即水印文字；数组支持
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `watermark`（array|string|null，默认 null）：VML 文字水印：text/color/opacity/size/rotation
     *
     *         text（必填）/ color（6 位 RGB，默认 D9D9D9）/ opacity（0-1，默认 0.6）/
     *         size（磅，默认 90）/ rotation（度，默认 315 即 -45° 斜排）
     *
     * @return static 当前实例（链式调用）
     * @example Word::write($path, $blocks, ['watermark' => '机密文件'])
     * @scenario 合同/标书/内部资料批量盖水印防翻印
     */
    public function setWatermark(array|string|null $watermark): static
    {
        if ($watermark === null) {
            $this->watermark = null;

            return $this;
        }
        $definition = is_array($watermark) ? $watermark : ['text' => (string) $watermark];
        $text = trim((string) ($definition['text'] ?? ''));
        if ($text === '' || str_contains($text, "\0")) {
            throw new InvalidArgumentException('水印文字不能为空');
        }
        $color = strtoupper(ltrim((string) ($definition['color'] ?? 'D9D9D9'), '#'));
        if (preg_match('/^[0-9A-F]{6}$/', $color) !== 1) {
            throw new InvalidArgumentException("水印颜色需为 6 位 RGB：{$color}");
        }
        $opacity = max(0.05, min(1.0, (float) ($definition['opacity'] ?? 0.6)));
        $size = max(12, min(400, (float) ($definition['size'] ?? 90)));
        $rotation = (float) ($definition['rotation'] ?? 315);

        $this->watermark = [
            'text' => $text,
            'color' => $color,
            'opacity' => $opacity,
            'size' => $size,
            'rotation' => $rotation,
        ];
        // 水印需要 default 页眉承载；未定义任何页眉时自动占位，避免部件缺失
        if (! isset($this->headerDefinitions['default'])) {
            $this->headerDefinitions['default'] = '';
        }

        return $this;
    }

    /**
     * 封面页：构建期在文档最前插入居中大标题 + 副标题 + 元信息 + 分页
     *
     * @param  array<string,mixed>  $cover  title（必填）/ subtitle / meta（多行数组或字符串）/
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `cover`（array|null，默认 null）：封面页：title/subtitle/meta/date/color/bottom_lines
     *
     *                                      date / color（标题色）/ bottom_lines（标题下装饰横线数，0-3）
     *
     * @return static 当前实例（链式调用）
     * @example Word::write($path, $blocks, ['cover' => ['title' => '季度经营分析报告', 'subtitle' => '2026 Q3']])
     * @scenario 报告类文档一行代码产出规范封面 + 正文自动换页
     */
    public function setCover(array $cover): static
    {
        if (($cover['title'] ?? '') === '' || ! is_string($cover['title'])) {
            throw new InvalidArgumentException('封面 title 必填且须为字符串');
        }
        if (isset($cover['color'])) {
            $color = strtoupper(ltrim((string) $cover['color'], '#'));
            if (preg_match('/^[0-9A-F]{6}$/', $color) !== 1) {
                throw new InvalidArgumentException("封面标题色需为 6 位 RGB：{$color}");
            }
            $cover['color'] = $color;
        }
        $this->cover = $cover;

        return $this;
    }

    /**
     * 添加批注锚点（独立空段落承载，Word / WPS 审阅面板可见）
     *
     * 输出 word/comments.xml 部件 + commentRangeStart/End + commentReference；
     * 读取侧对应 Import 选项 comments => true。批注 ID 在渲染期按出现顺序分配，
     * 同一实例重复构建结果一致。
     *
     * 段落也可内联携带批注：addParagraph('文本', ['comment'=>…])。
     *
     * @param  string  $text  批注内容
     * @param  array<string,mixed>  $options  author（默认 'zxf\\Utils'）/ initials / date（ISO8601，默认当前 UTC）
     * @return static 当前实例（链式调用）
     */
    public function addComment(string $text, array $options = []): static
    {
        return $this->addBlock(array_merge($options, ['type' => 'comment', 'text' => $text]));
    }

    /**
     * 添加水平分隔线（段落底边框实现，跨厂商兼容）
     *
     * @param  array<string,mixed>  $style  ['color'=>…, 'size'=>1-96（1/8 磅）, 'style'=>'single'|'double'|'thick'…, 'space'=>0-31, 'indent_left'=>…, 'align'=>…]
     * @return static 当前实例（链式调用）
     */
    public function addHorizontalRule(array $style = []): static
    {
        return $this->addBlock(array_merge(['type' => 'rule'], $style));
    }

    /**
     * 添加引用段落（左缩进 + 灰色左竖线 + 斜体灰字）
     *
     * @param  string  $text
     * @param  array<string,mixed>  $options  附加段落/字符样式
     * @return static 当前实例（链式调用）
     */
    public function addQuote(string $text, array $options = []): static
    {
        return $this->addBlock(array_merge([
            'type' => 'paragraph',
            'text' => $text,
            'italic' => true,
            'indent_left' => 480,
            'color' => '595959',
            'borders' => ['left' => ['val' => 'single', 'size' => 18, 'color' => 'BFBFBF']],
        ], $options));
    }

    /**
     * 添加目录域（TOC）
     *
     * settings.xml 会写入 updateFields，Word / WPS 打开时提示自动生成目录；
     * 若软件未自动更新，可全选后按 F9 刷新。
     *
     * @param  array<string,mixed>  $options  ['title'=>'目录', 'depth'=>1-9]
     * @return static 当前实例（链式调用）
     */
    public function addToc(array $options = []): static
    {
        $this->hasToc = true;

        return $this->addBlock(array_merge(['type' => 'toc', 'depth' => 3], $options));
    }

    /**
     * 添加内部书签锚点（空段落实现，不影响视觉），配合 run 的 anchor 链接跳转
     *
     * @param  string  $name  书签名（字母数字下划线，勿以数字开头）
     * @return static 当前实例（链式调用）
     */
    public function addBookmark(string $name): static
    {
        return $this->addBlock(['type' => 'paragraph', 'bookmark' => $name, 'text' => '']);
    }

    /**
     * 通用块入口
     *
     * @param  array<string,mixed>  $block  必须含 type 键
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `type`（string，默认 必填）：块类型：heading/paragraph/table/list/image/rule/comment/page_break/section_break/toc/bookmark/attachment
     *   - `text`（string，默认 ''）：段落或标题文本（自动 XML 转义）
     *   - `level`（int，默认 1）：标题级别 1~9，或列表缩进层级
     *   - `style`（array，默认 []）：段落/文字样式：bold/italic/color/size/font/align/line_spacing/spacing_before/spacing_after/shading/borders/indent
     *   - `runs`（array|null，默认 null）：富文本片段数组，每项含 text 与样式键
     *   - `rows`（array，默认 []）：表格行二维数组（table 块专用）
     *   - `header`（bool，默认 true）：表格首行是否作为表头
     *   - `widths`（array|null，默认 null）：表格列宽配置
     *   - `path`（string|null，默认 null）：图片或附件本地路径
     *   - `data`（string|null，默认 null）：图片或附件二进制内容
     *   - `name`（string|null，默认 null）：附件显示名
     *   - `prog_id`（string，默认 Package）：OLE 附件 ProgID
     *   - `url`（string|null，默认 null）：超链接地址
     *   - `bookmark`（string|null，默认 null）：书签名称
     *
     * @return static 当前实例（链式调用）
     */
    public function addBlock(array $block): static
    {
        if (count($this->blocks) >= $this->maxBlocks) {
            throw new LimitExceededException("文档块数量超过上限（{$this->maxBlocks}）");
        }
        if (($block['type'] ?? '') === '') {
            throw new InvalidArgumentException('文档块必须包含 type 键');
        }
        // 块式入口同样要开启目录域标记（settings.xml 写 updateFields）
        if ($block['type'] === 'toc') {
            $this->hasToc = true;
        }
        $this->blocks[] = $block;

        return $this;
    }

    /* -------------------------------------------------------------- 构建 */

    /**
     * 构建完整 docx 二进制
     *
     * @return string 字符串结果
     */
    public function binary(): string
    {
        $this->resetBuildState();
        // 先生成页眉页脚（注册关系），再生成主文档（可能追加图片/链接/批注关系）
        $this->buildHeaderFooterParts();
        $documentXml = $this->buildDocumentXml();
        $documentXml = str_replace('{{SECTPR}}', $this->buildSectionProperties($this->page), $documentXml);

        // 纯内存打包：全程不创建临时文件，不依赖 ext-zip，构建结果直接作为响应体
        $zip = new ZipWriter;
        try {
            $this->writePackageParts($zip, $documentXml);
            $binary = $zip->archive();
            if (strlen($binary) > $this->maxBytes) {
                throw new LimitExceededException('输出体积 '.strlen($binary)." 字节超过上限（{$this->maxBytes}）");
            }

            return $binary;
        } finally {
            // 释放构建期内存：媒体二进制仅在构建期间驻留
            $this->mediaParts = [];
        }
    }

    /**
     * 保存到文件（无扩展名自动补 .docx；仅接受 docx/docm，其余一律改写为 .docx 后缀）
     *
     * 安全考量：本类库产出的是 OOXML ZIP 包，若允许调用方把内容写成 .php/.html/.sh
     * 等可执行/主动内容扩展名（常见于"用户传文件名 → 服务端直接落盘"链路），
     * 等同于把任意文件写入原语暴露给不可信输入。因此非白名单扩展名不是拒绝，
     * 而是安全改写：原路径追加 .docx，绝不以原始危险扩展名落盘。
     *
     * @param  string  $filePath  目标路径
     * @return int 写入字节数
     */
    public function save(string $filePath): int
    {
        if (str_contains($filePath, "\0")) {
            throw new InvalidArgumentException('保存路径包含非法 NUL 字节');
        }
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($extension === '') {
            $filePath .= '.docx';
        } elseif ($extension !== 'docx' && $extension !== 'docm') {
            $filePath .= '.docx';
        }
        $directory = dirname($filePath);
        // 落盘安全（先于建目录，避免对系统目录发起 mkdir）：拒绝系统关键目录
        try {
            FileGuard::assertSafeTarget($filePath);
        } catch (\RuntimeException $guardException) {
            throw new WriteException($guardException->getMessage(), 0, $guardException);
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new WriteException("无法创建保存目录：{$directory}");
        }
        FileGuard::assertDiskBudget($directory);
        $binary = $this->binary();
        try {
            $written = FileGuard::writeReadOnly($filePath, $binary);
        } catch (\RuntimeException $exception) {
            throw new WriteException($exception->getMessage(), 0, $exception);
        }
        $this->savedFilePath = $filePath;

        return $written;
    }

    /**
     * 最近一次 save() 实际写入的文件路径（扩展名安全改写后的最终路径）
     *
     * @return ?string ?string 类型结果
     */
    public function savedPath(): ?string
    {
        return $this->savedFilePath;
    }

    /**
     * 链式入口：块数组一步写出文件
     *
     * @param  array<int,array<string,mixed>>  $blocks  块数组（同 addBlock 参数结构）
     * @param  array<string,mixed>  $options  page（含 start_page）/properties/base_style/header/footer 及 *_first/*_even 变体/limits
     * @param  string  $filePath  文件路径
     * @return int 写入字节数
     */
    public static function write(string $filePath, array $blocks, array $options = []): int
    {
        $export = new self();
        self::applyOptions($export, $options);
        foreach ($blocks as $block) {
            $export->addBlock($block);
        }

        return $export->save($filePath);
    }

    /**
     * 块数组构建二进制（不写盘）
     *
     * @param  array<int,array<string,mixed>>  $blocks
     * @param  array<string,mixed>  $options
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `page`（array，默认 A4 纵向）：页面设置：size/orientation/margins/columns/column_space/start_page/number_format
     *   - `properties`（array，默认 自动生成）：核心属性：title/subject/author/keywords/description/category
     *   - `base_style`（array，默认 Calibri/宋体 10.5pt）：默认样式：font/font_east_asia/size/color/line_spacing/space_before/space_after
     *   - `header`（bool，默认 true）：表格首行是否作为表头
     *   - `footer`（array|string，默认 无）：默认页脚：文本或含 text/page_number/date/style 的数组
     *   - `header_first`（array|string|null，默认 null）：首页不同页眉（需 page.different_first=true）
     *   - `footer_first`（array|string|null，默认 null）：首页不同页脚
     *   - `header_even`（array|string|null，默认 null）：偶数页页眉（需 page.even_odd_headers=true）
     *   - `footer_even`（array|string|null，默认 null）：偶数页页脚
     *   - `number_format`（string|null，默认 null）：页码格式：decimal/upperRoman/lowerRoman/upperLetter/lowerLetter/chineseCounting 等
     *   - `watermark`（array|string|null，默认 null）：VML 文字水印：text/color/opacity/size/rotation
     *   - `cover`（array|null，默认 null）：封面页：title/subtitle/meta/date/color/bottom_lines
     *   - `limits`（array，默认 默认上限）：导出限额：max_blocks/max_images/max_bytes
     *   - `update_fields`（bool，默认 true）：是否在 settings.xml 写入打开时更新域
     *   - `zoom`（int，默认 100）：文档默认缩放百分比
     *   - `type`（string，默认 必填）：块类型：heading/paragraph/table/list/image/rule/comment/page_break/section_break/toc/bookmark/attachment
     *   - `text`（string，默认 ''）：段落或标题文本（自动 XML 转义）
     *   - `level`（int，默认 1）：标题级别 1~9，或列表缩进层级
     *   - `style`（array，默认 []）：段落/文字样式：bold/italic/color/size/font/align/line_spacing/spacing_before/spacing_after/shading/borders/indent
     *   - `runs`（array|null，默认 null）：富文本片段数组，每项含 text 与样式键
     *   - `rows`（array，默认 []）：表格行二维数组（table 块专用）
     *   - `widths`（array|null，默认 null）：表格列宽配置
     *   - `path`（string|null，默认 null）：图片或附件本地路径
     *   - `data`（string|null，默认 null）：图片或附件二进制内容
     *   - `name`（string|null，默认 null）：附件显示名
     *   - `prog_id`（string，默认 Package）：OLE 附件 ProgID
     *   - `url`（string|null，默认 null）：超链接地址
     *   - `bookmark`（string|null，默认 null）：书签名称
     *
     * @return string 字符串结果
     */
    public static function binaryFromArray(array $blocks, array $options = []): string
    {
        $export = new self();
        self::applyOptions($export, $options);
        foreach ($blocks as $block) {
            $export->addBlock($block);
        }

        return $export->binary();
    }

    /**
     * 一行式无临时文件浏览器下载（纯内存生成 docx 后直接输出）
     *
     * Web 环境直接发送响应体，不产生任何服务器临时文件；CLI 环境转为
     * 0444 只读落盘到系统临时目录并输出提示，便于命令行验证。
     *
     * @param  string  $fileName  下载文件名（建议 .docx 后缀）
     * @param  array<int,array<string,mixed>>  $blocks  内容块数组
     * @param  array<string,mixed>  $options  导出选项
     */
    public static function downloadAs(string $fileName, array $blocks, array $options = []): void
    {
        self::responseFromArray($fileName, $blocks, $options)->send();
    }

    /**
     * 一行式构建无临时文件下载响应对象（交由框架或调用方发送）
     *
     * @param  string  $fileName  下载文件名
     * @param  array<int,array<string,mixed>>  $blocks  内容块数组
     * @param  array<string,mixed>  $options  导出选项
     * @param  bool  $inline  是否内联预览
     * @return object Laravel / ThinkPHP 响应对象或 Word\Response 值对象
     */
    public static function responseFromArray(string $fileName, array $blocks, array $options = [], bool $inline = false): object
    {
        return Response::make(self::binaryFromArray($blocks, $options), $fileName, self::MIME_DOCX, $inline ? 'inline' : 'attachment');
    }

    /**
     * 按选项数组配置导出器（供门面与静态入口复用）
     *
     * @param  array<string,mixed>  $options
     * @param  Export  $export  参数 export
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `page`（array，默认 A4 纵向）：页面设置：size/orientation/margins/columns/column_space/start_page/number_format
     *   - `properties`（array，默认 自动生成）：核心属性：title/subject/author/keywords/description/category
     *   - `base_style`（array，默认 Calibri/宋体 10.5pt）：默认样式：font/font_east_asia/size/color/line_spacing/space_before/space_after
     *   - `header`（array|string，默认 无）：默认页眉：文本或含 text/page_number/date/style 的数组
     *   - `footer`（array|string，默认 无）：默认页脚：文本或含 text/page_number/date/style 的数组
     *   - `header_first`（array|string|null，默认 null）：首页不同页眉（需 page.different_first=true）
     *   - `footer_first`（array|string|null，默认 null）：首页不同页脚
     *   - `header_even`（array|string|null，默认 null）：偶数页页眉（需 page.even_odd_headers=true）
     *   - `footer_even`（array|string|null，默认 null）：偶数页页脚
     *   - `number_format`（string|null，默认 null）：页码格式：decimal/upperRoman/lowerRoman/upperLetter/lowerLetter/chineseCounting 等
     *   - `watermark`（array|string|null，默认 null）：VML 文字水印：text/color/opacity/size/rotation
     *   - `cover`（array|null，默认 null）：封面页：title/subtitle/meta/date/color/bottom_lines
     *   - `limits`（array，默认 默认上限）：导出限额：max_blocks/max_images/max_bytes
     *   - `update_fields`（bool，默认 true）：是否在 settings.xml 写入打开时更新域
     *   - `zoom`（int，默认 100）：文档默认缩放百分比
     *
     */
    public static function applyOptions(Export $export, array $options): void
    {
        if (isset($options['page']) && is_array($options['page'])) {
            $pageOptions = $options['page'];
            $export->setPage(
                $pageOptions['size'] ?? 'A4',
                $pageOptions['orientation'] ?? 'portrait',
                $pageOptions['margins'] ?? [],
                (int) ($pageOptions['columns'] ?? 1),
                $pageOptions['column_space'] ?? 720
            );
            if (isset($pageOptions['start_page'])) {
                $export->setPageStart((int) $pageOptions['start_page']);
            }
            if (isset($pageOptions['number_format'])) {
                $export->setPageNumberFormat((string) $pageOptions['number_format']);
            }
            if (isset($pageOptions['borders']) && is_array($pageOptions['borders'])) {
                $export->setPageBorders($pageOptions['borders']);
            }
            if (isset($pageOptions['vertical_align'])) {
                $export->setPageVerticalAlign((string) $pageOptions['vertical_align']);
            }
        }
        if (isset($options['zoom'])) {
            $export->setZoom((int) $options['zoom']);
        }
        if (isset($options['update_fields'])) {
            $export->setUpdateFields((bool) $options['update_fields']);
        }
        // 文字水印与封面页（一行式选项）
        if (array_key_exists('watermark', $options)) {
            $export->setWatermark($options['watermark']);
        }
        if (isset($options['cover']) && is_array($options['cover'])) {
            $export->setCover($options['cover']);
        }
        if (isset($options['properties']) && is_array($options['properties'])) {
            $export->setProperties($options['properties']);
        }
        if (isset($options['base_style']) && is_array($options['base_style'])) {
            $export->setBaseStyle($options['base_style']);
        }
        if (array_key_exists('header', $options)) {
            $export->setHeader($options['header']);
        }
        if (array_key_exists('footer', $options)) {
            $export->setFooter($options['footer']);
        }
        // 首页/偶数页独立页眉页脚（奇偶页不同、首页不同）
        $variants = [
            'header_first' => ['header', 'first'], 'header_even' => ['header', 'even'],
            'footer_first' => ['footer', 'first'], 'footer_even' => ['footer', 'even'],
        ];
        foreach ($variants as $optionKey => [$target, $type]) {
            if (! array_key_exists($optionKey, $options)) {
                continue;
            }
            if ($target === 'header') {
                $export->setHeader($options[$optionKey], $type);
            } else {
                $export->setFooter($options[$optionKey], $type);
            }
        }
        if (isset($options['limits']) && is_array($options['limits'])) {
            $export->setLimits(
                (int) ($options['limits']['max_blocks'] ?? 0),
                (int) ($options['limits']['max_images'] ?? 0),
                (int) ($options['limits']['max_bytes'] ?? 0)
            );
        }
    }

    /**
     * 浏览器/框架下载响应对象
     *
     * @param  string  $fileName  下载文件名
     * @param  bool  $inline  true 预览（inline）、false 下载（attachment）
     * @return object 对象实例
     */
    public function response(string $fileName = '文档.docx', bool $inline = false): object
    {
        return Response::make($this->binary(), $fileName, self::MIME_DOCX, $inline ? 'inline' : 'attachment');
    }

    /**
     * 直接输出下载（纯内存生成，零服务器临时文件；CLI 自动 0444 落盘）
     *
     * @param  string  $fileName  文件名；默认 '文档.docx'
     */
    public function download(string $fileName = '文档.docx'): void
    {
        $this->response($fileName)->send();
    }

    /* -------------------------------------------------------- 内部：状态 */

    /**
     * 复位构建期状态，允许同一实例重复构建（binary/save 幂等）
     */
    private function resetBuildState(): void
    {
        $this->imageCount = 0;
        $this->docPrId = 1;
        $this->relationshipCounters = ['' => 9];
        $this->relationshipScope = '';
        $this->bookmarkId = 100;
        $this->relationships = [];
        $this->mediaByHash = [];
        $this->mediaParts = [];
        $this->mediaExtensions = [];
        // 附件二进制按索引回填（addAttachment 时已缓存，保证多次 binary() 幂等）
        $this->attachmentIconRid = null;
        foreach ($this->attachments as $index => $attachment) {
            $this->mediaParts[$attachment['part']] = $this->attachmentBinaries[$index];
            $this->mediaExtensions['bin'] = 'bin';
        }
        $this->fontNames = [];
        $this->usesNumbering = false;
        $this->headerFooterParts = [];
        $this->comments = [];
        $this->commentsRid = null;
        // 分节快照冻结在各 section 块内（数据驱动），多次构建天然幂等；
        // 页眉部件名按定义序固定生成，关系 ID 由 addRelationship 重新分配
        $this->rebuildHeaderPartsRegistry();
    }

    /**
     * 依据页眉页脚定义重建部件注册表（每次构建前调用，保证 rId 重新分配）
     */
    private function rebuildHeaderPartsRegistry(): void
    {
        $this->headerFooterParts = [];
        $index = 1;
        foreach (['header', 'footer'] as $kind) {
            $definitions = $kind === 'header' ? $this->headerDefinitions : $this->footerDefinitions;
            foreach (['default', 'first', 'even'] as $type) {
                if (! isset($definitions[$type])) {
                    continue;
                }
                $partName = 'word/'.$kind.$index.'.xml';
                $this->headerFooterParts[$partName] = ['kind' => $kind, 'type' => $type, 'part' => $partName];
                $index++;
            }
        }
    }

    /* ----------------------------------------------- 内部：document.xml */

    /**
     * 构建主文档 XML（sectPr 以占位符延迟替换）
     *
     * @return string 字符串结果
     */
    private function buildDocumentXml(): string
    {
        // 封面页前置：构建期插入，不污染 blocks 序列，多次构建幂等
        $body = $this->cover !== null ? $this->renderCoverXml() : '';
        foreach ($this->blocks as $block) {
            $body .= $this->renderBlock($block);
        }
        // 规范允许表格后直接 sectPr，但 Word 对「表格紧贴 body 末尾」偶发修复提示，
        // 统一补一个空段落承接
        if ($body === '' || str_ends_with($body, '</w:tbl>')) {
            $body .= '<w:p/>';
        }

        $rootAttributes = 'xmlns:wpc="http://schemas.microsoft.com/office/word/2010/wordprocessingCanvas"'
            .' xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"'
            .' xmlns:o="urn:schemas-microsoft-com:office:office"'
            .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            .' xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"'
            .' xmlns:v="urn:schemas-microsoft-com:vml"'
            .' xmlns:wp14="http://schemas.microsoft.com/office/word/2010/wordprocessingDrawing"'
            .' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            .' xmlns:w10="urn:schemas-microsoft-com:office:word"'
            .' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            .' xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml"'
            .' xmlns:w15="http://schemas.microsoft.com/office/word/2012/wordml"'
            .' xmlns:wpg="http://schemas.microsoft.com/office/word/2010/wordprocessingGroup"'
            .' xmlns:wpi="http://schemas.microsoft.com/office/word/2010/wordprocessingInk"'
            .' xmlns:wne="http://schemas.microsoft.com/office/word/2006/wordml"'
            .' xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"'
            .' mc:Ignorable="w14 w15 wp14"';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document '.$rootAttributes.'><w:body>'.$body.'{{SECTPR}}</w:body></w:document>';
    }

    /**
     * 渲染单个块
     *
     * @param  array<string,mixed>  $block
     * @return string 字符串结果
     */
    private function renderBlock(array $block): string
    {
        return match ($block['type']) {
            'heading' => $this->renderHeading($block),
            'paragraph' => $this->renderParagraph($block),
            'image' => $this->renderImageBlock($block),
            'attachment' => $this->renderAttachment($block),
            'table' => $this->renderTable($block),
            'list' => $this->renderList($block),
            'page_break' => '<w:p><w:r><w:br w:type="page"/></w:r></w:p>',
            'section_break' => $this->renderSectionBreak($block),
            'comment' => $this->renderCommentBlock($block),
            'rule' => $this->renderRule($block),
            'toc' => $this->renderToc($block),
            default => throw new InvalidArgumentException("未知文档块类型：{$block['type']}"),
        };
    }

    /**
     * 分节符段落：段落 pPr 内嵌 sectPr，其前内容归入本节
     *
     * @param  array<string,mixed>  $block
     * @return string 字符串结果
     */
    private function renderSectionBreak(array $block): string
    {
        $page = isset($block['page']) && is_array($block['page']) ? $block['page'] : $this->page;

        return '<w:p><w:pPr>'.$this->buildSectionProperties($page).'</w:pPr></w:p>';
    }

    /**
     * 批注锚点段落（commentRangeStart/End + commentReference run）
     *
     * @param  array<string,mixed>  $block
     * @return string 字符串结果
     */
    private function renderCommentBlock(array $block): string
    {
        $id = $this->registerComment($block);

        return $this->wrapCommentMarkers($id, '<w:p><w:r><w:t xml:space="preserve"> </w:t></w:r></w:p>');
    }

    /**
     * 渲染期登记批注并返回批注 ID（ID 即注册顺序，重复构建幂等）
     *
     * @param  array<string,mixed>  $block
     * @return int 整数结果（字节数/索引/数量）
     */
    private function registerComment(array $block): int
    {
        $this->comments[] = [
            'text' => (string) ($block['text'] ?? ''),
            'author' => (string) ($block['author'] ?? 'zxf\\Utils'),
            'initials' => (string) ($block['initials'] ?? 'Z'),
            'date' => (string) ($block['date'] ?? gmdate('Y-m-d\TH:i:s\Z')),
        ];
        // 批注部件关系只注册一次（Word/WPS 通过 document.xml.rels 定位 comments.xml）
        $this->commentsRid ??= $this->addRelationship(
            'http://schemas.openxmlformats.org/officeDocument/2006/relationships/comments',
            'comments.xml'
        );

        return count($this->comments) - 1;
    }

    /**
     * 用批注区间标记包裹段落 XML
     *
     * @param  int  $id  标识符
     * @param  string  $paragraphXml  参数 paragraphXml
     * @return string 字符串结果
     */
    private function wrapCommentMarkers(int $id, string $paragraphXml): string
    {
        $start = '<w:commentRangeStart w:id="'.$id.'"/>';
        $end = '<w:commentRangeEnd w:id="'.$id.'"/>'
            .'<w:r><w:commentReference w:id="'.$id.'"/></w:r>';
        // 标记必须位于 pPr 之后、段落内容两侧（CT_P 序列）
        if (str_starts_with($paragraphXml, '<w:p><w:pPr>') || str_contains($paragraphXml, '</w:pPr>')) {
            $splitPoint = strpos($paragraphXml, '</w:pPr>');
            if ($splitPoint !== false) {
                $splitPoint += strlen('</w:pPr>');

                return substr($paragraphXml, 0, $splitPoint).$start
                    .substr($paragraphXml, $splitPoint, -strlen('</w:p>')).$end.'</w:p>';
            }
        }
        if (str_starts_with($paragraphXml, '<w:p>')) {
            return '<w:p>'.$start.substr($paragraphXml, strlen('<w:p>'), -strlen('</w:p>')).$end.'</w:p>';
        }
        if (str_starts_with($paragraphXml, '<w:p ')) {
            $closing = strpos($paragraphXml, '>');

            return substr($paragraphXml, 0, $closing + 1).$start
                .substr($paragraphXml, $closing + 1, -strlen('</w:p>')).$end.'</w:p>';
        }

        return $start.$paragraphXml.$end;
    }

    /**
     * 标题：pStyle + 显式格式（预设与用户覆盖合并，双保险保证跨软件视觉一致）
     *
     * @param  array<string,mixed>  $block
     * @return string 字符串结果
     */
    private function renderHeading(array $block): string
    {
        $level = max(1, min(6, (int) ($block['level'] ?? 1)));
        $preset = Style::HEADINGS[$level];
        $blockOverrides = array_diff_key($block, array_flip(['type', 'text', 'level', 'runs', 'comment']));

        $runStyle = array_merge(
            ['font' => $this->baseStyle['font'] ?? Style::FONT_LATIN],
            array_intersect_key($preset, array_flip(['font_size', 'bold', 'italic', 'color'])),
            $blockOverrides
        );
        $paraStyle = array_merge(
            array_intersect_key($preset, array_flip(['spacing_before', 'spacing_after', 'line_multiple'])),
            $blockOverrides,
            ['style' => 'Heading'.$level, 'outline_level' => $level - 1, 'keep_with_next' => true]
        );
        // 内部键名归一：preset 的 spacing_* 已由 paragraphProperties 识别

        $inner = isset($block['runs']) && is_array($block['runs'])
            ? $this->renderRuns($block['runs'], $runStyle)
: $this->renderTextRun((string) ($block['text'] ?? ''), $runStyle);

        $paragraphXml = $this->composeParagraph($paraStyle, $inner);
        // 标题同样支持内联批注：'comment' => '文本' 或 ['text'=>…, 'author'=>…]
        if (isset($block['comment']) && $block['comment'] !== '') {
            $commentSpec = is_array($block['comment']) ? $block['comment'] : ['text' => (string) $block['comment']];
            $paragraphXml = $this->wrapCommentMarkers(
                $this->registerComment(array_merge($commentSpec, ['type' => 'comment'])),
                $paragraphXml
            );
        }

        return $paragraphXml;
    }

    /**
     * 普通段落
     *
     * @param  array<string,mixed>  $block
     * @return string 字符串结果
     */
    private function renderParagraph(array $block): string
    {
        $paraStyle = array_diff_key($block, array_flip(['type', 'text', 'runs', 'bookmark', 'comment']));
        $inner = '';
        if (! empty($block['bookmark'])) {
            $id = $this->bookmarkId++;
            $name = Utils::escapeXml((string) $block['bookmark']);
            $inner .= '<w:bookmarkStart w:id="'.$id.'" w:name="'.$name.'"/>';
        }
        if (isset($block['runs']) && is_array($block['runs'])) {
            $inner .= $this->renderRuns($block['runs'], []);
        } else {
            $inner .= $this->renderTextRun((string) ($block['text'] ?? ''), $paraStyle);
        }
        if (! empty($block['bookmark'])) {
            $inner .= '<w:bookmarkEnd w:id="'.($this->bookmarkId - 1).'"/>';
        }

        $paragraphXml = $this->composeParagraph($paraStyle, $inner);
        // 内联批注：'comment' => '文本' 或 ['text'=>…, 'author'=>…]
        if (isset($block['comment']) && $block['comment'] !== '') {
            $commentSpec = is_array($block['comment']) ? $block['comment'] : ['text' => (string) $block['comment']];
            $paragraphXml = $this->wrapCommentMarkers(
                $this->registerComment(array_merge($commentSpec, ['type' => 'comment'])),
                $paragraphXml
            );
        }

        return $paragraphXml;
    }

    /**
     * 组装段落 XML
     *
     * @param  array<string,mixed>  $paraStyle
     * @param  string  $innerXml  参数 innerXml
     * @return string 字符串结果
     */
    private function composeParagraph(array $paraStyle, string $innerXml): string
    {
        $pPr = Style::paragraphProperties($paraStyle);

        return $pPr !== '' ? '<w:p>'.$pPr.$innerXml.'</w:p>' : '<w:p>'.$innerXml.'</w:p>';
    }

    /**
     * 渲染 runs 序列（富文本 / 链接 / 行内图片 / 软回车 / 制表 / 分页）
     *
     * @param  array<int,mixed>  $runs
     * @param  array<string,mixed>  $defaultStyle  继承的默认字符样式
     * @return string 字符串结果
     */
    private function renderRuns(array $runs, array $defaultStyle): string
    {
        $xml = '';
        foreach ($runs as $run) {
            if (is_scalar($run)) {
                $xml .= $this->renderTextRun((string) $run, $defaultStyle);

                continue;
            }
            if (! is_array($run)) {
                continue;
            }
            $type = (string) ($run['type'] ?? 'text');
            $style = array_merge($defaultStyle, array_diff_key(
                $run,
                array_flip(['type', 'text', 'url', 'anchor', 'path', 'data', 'width', 'height', 'alt', 'name', 'mode', 'offset_x', 'offset_y', 'behind'])
            ));
            switch ($type) {
                case 'link':
                    $xml .= $this->renderHyperlink($run, $style);
                    break;
                case 'image':
                    $xml .= $this->renderImageRun($run, $style, ($run['mode'] ?? self::MODE_INLINE) === self::MODE_ANCHOR);
                    break;
                case 'br':
                    $xml .= $this->wrapRun($style, '<w:br/>');
                    break;
                case 'tab':
                    $xml .= $this->wrapRun($style, '<w:tab/>');
                    break;
                case 'page_break':
                    $xml .= $this->wrapRun($style, '<w:br w:type="page"/>');
                    break;
                case 'column_break':
                    // 分栏符：多栏排版时强制换栏（单栏文档 Word 按分页处理）
                    $xml .= $this->wrapRun($style, '<w:br w:type="column"/>');
                    break;
                case 'field':
                    // 只读域：白名单限制为页码/页数/文件名/日期，禁止任意域指令
                    $instruction = strtoupper(trim((string) ($run['instruction'] ?? '')));
                    if (preg_match('/^(PAGE|NUMPAGES|SECTIONPAGES|FILENAME)(\s.*)?$/', $instruction) === 1) {
                        $xml .= $this->renderField($instruction, $style, (string) ($run['text'] ?? '1'));
                    }
                    break;
                default:
                    // 简洁写法容错：text run 直接带 url/anchor 时自动按超链接渲染
                    if (($run['url'] ?? '') !== '' || ($run['anchor'] ?? '') !== '') {
                        $xml .= $this->renderHyperlink($run, $style);
                    } else {
                        $xml .= $this->renderTextRun((string) ($run['text'] ?? ''), $style);
                    }
            }
        }

        return $xml;
    }

    /**
     * 纯文本 run：转义 + \n 软回车 + \t 制表符（保留前后空格 xml:space）
     *
     * @param  array<string,mixed>  $style
     * @param  string  $text  文本内容
     * @return string 字符串结果
     */
    private function renderTextRun(string $text, array $style): string
    {
        if ($text === '') {
            return '';
        }
        $content = '';
        $segments = preg_split('/([\n\t])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($segments as $segment) {
            if ($segment === "\n") {
                $content .= '<w:br/>';
            } elseif ($segment === "\t") {
                $content .= '<w:tab/>';
            } elseif ($segment !== '') {
                $content .= '<w:t xml:space="preserve">'.Utils::escapeXml($segment).'</w:t>';
            }
        }

        return $this->wrapRun($style, $content);
    }

    /**
     * 合并基础样式生成 rPr，同时登记字体到 fontTable
     *
     * @param  array<string,mixed>  $style
     * @return string 字符串结果
     */
    private function resolveRunProperties(array $style): string
    {
        $merged = $style;
        if (isset($this->baseStyle['font'])) {
            $merged['font_ascii'] ??= $this->baseStyle['font'];
        }
        if (isset($this->baseStyle['font_east_asia'])) {
            $merged['font_east_asia'] ??= $this->baseStyle['font_east_asia'];
        }
        if (($merged['size'] ?? null) === null && ($merged['font_size'] ?? null) === null) {
            $merged['size'] = $this->baseStyle['size'] ?? null;
        }
        if (($merged['color'] ?? null) === null) {
            $merged['color'] = $this->baseStyle['color'] ?? null;
        }
        foreach ([$merged['font'] ?? null, $merged['font_ascii'] ?? null, $merged['font_east_asia'] ?? null, $merged['font_hAnsi'] ?? null] as $fontName) {
            if (is_string($fontName) && $fontName !== '') {
                $this->fontNames[$fontName] = $fontName;
            }
        }

        return Style::runProperties($merged);
    }

    /**
     * run 外壳
     *
     * @param  array<string,mixed>  $style
     * @param  string  $content  文本内容或富文本片段
     * @param  ?string  $rPr  参数 rPr；默认 null
     * @return string 字符串结果
     */
    private function wrapRun(array $style, string $content, ?string $rPr = null): string
    {
        $rPr ??= $this->resolveRunProperties($style);

        return $rPr !== '' ? '<w:r>'.$rPr.$content.'</w:r>' : '<w:r>'.$content.'</w:r>';
    }

    /**
     * 超链接（外部 r:id / 内部 w:anchor），自动套用超链接颜色与下划线
     *
     * @param  array<string,mixed>  $run
     * @param  array<string,mixed>  $style
     * @return string 字符串结果
     */
    private function renderHyperlink(array $run, array $style): string
    {
        $text = (string) ($run['text'] ?? '');
        $url = trim((string) ($run['url'] ?? ''));
        $anchor = trim((string) ($run['anchor'] ?? ''));
        // 安全：拒绝危险协议
        if ($url !== '' && preg_match('/^(?:javascript|vbscript|data|file|gopher|dict)\s*:/i', $url) === 1) {
            throw new SecurityViolationException('超链接包含危险协议：'.substr($url, 0, 40));
        }
        if ($anchor !== '') {
            $attrs = 'w:anchor="'.Utils::escapeXml($anchor).'"';
        } elseif ($url !== '') {
            $rid = $this->addRelationship(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink',
                $url,
                true
            );
            $attrs = 'r:id="'.$rid.'"';
        } else {
            return $this->renderTextRun($text, $style);
        }
        $linkStyle = array_merge(['color' => '0563C1', 'underline' => 'single'], $style);

        return '<w:hyperlink '.$attrs.'>'.$this->renderTextRun($text, $linkStyle).'</w:hyperlink>';
    }

    /**
     * 段内图片 run（随文 inline / 浮动 anchor）
     *
     * @param  array<string,mixed>  $spec  图片规格
     * @param  array<string,mixed>  $style  宿主 run 样式
     * @param  bool  $anchor  是否浮动
     * @return string 字符串结果
     */
    private function renderImageRun(array $spec, array $style, bool $anchor): string
    {
        $drawing = '<w:drawing>'.$this->buildDrawingBody($spec, $anchor).'</w:drawing>';

        return $this->wrapRun($style, $drawing, $this->resolveRunProperties([]));
    }

    /**
     * 独立图片段落
     *
     * @param  array<string,mixed>  $block
     * @return string 字符串结果
     */
    private function renderImageBlock(array $block): string
    {
        $isAnchor = ($block['mode'] ?? self::MODE_INLINE) === self::MODE_ANCHOR;
        $paraStyle = array_diff_key($block, array_flip([
            'type', 'path', 'data', 'width', 'height', 'alt', 'name', 'mode', 'offset_x', 'offset_y', 'behind',
        ]));
        if ($isAnchor) {
            // 浮动图片挂在段落 run 中，宿主段落保持零间距
            $paraStyle = array_merge(['space_before' => 0, 'space_after' => 0, 'line_multiple' => 1], $paraStyle);

            return $this->composeParagraph($paraStyle, $this->renderImageRun($block, [], true));
        }

        return $this->composeParagraph($paraStyle, $this->renderImageRun($block, [], false));
    }

    /**
     * 渲染嵌入附件段落（VML 图标 + o:OLEObject，Word / WPS 通用）
     *
     * @param  array<string,mixed>  $block
     * @return string 字符串结果
     */
    private function renderAttachment(array $block): string
    {
        $index = (int) ($block['index'] ?? 0);
        $attachment = $this->attachments[$index] ?? null;
        if ($attachment === null) {
            return '';
        }
        $name = (string) ($block['name'] ?? $attachment['name']);
        $oleRid = $this->addRelationship(
            'http://schemas.openxmlformats.org/officeDocument/2006/relationships/oleObject',
            'embeddings/'.basename($attachment['part'])
        );
        if ($this->attachmentIconRid === null) {
            $iconPart = 'word/media/attachment_icon.png';
            $this->mediaParts[$iconPart] = self::attachmentIconPng();
            $this->mediaExtensions['png'] = 'png';
            $this->attachmentIconRid = $this->addRelationship(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image',
                'media/attachment_icon.png'
            );
        }
        $shapeId = '_x0000_i'.(1024 + $index);
        $objectId = '_'.(1325353440 + $index);
        $title = Utils::escapeXml($name);
        $progId = Utils::escapeXml($attachment['prog_id'] !== '' ? $attachment['prog_id'] : 'Package');

        // 附件名文本 + OLE 图标对象：即便宿主不支持 OLE 预览，也可看到附件名
        return '<w:p><w:r><w:rPr><w:b/><w:color w:val="1F4E79"/></w:rPr>'
            .'<w:t xml:space="preserve">📎 '.$title.'</w:t></w:r>'
            .'<w:r><w:object w:dxaOrig="249" w:dyaOrig="160">'
            .'<v:shape id="'.$shapeId.'" type="#_x0000_t75" style="width:32px;height:32px" o:ole="">'
            .'<v:imagedata r:id="'.$this->attachmentIconRid.'" o:title="'.$title.'"/>'
            .'</v:shape>'
            .'<o:OLEObject Type="Embed" ProgID="'.$progId.'" ShapeID="'.$shapeId.'"'
            .' DrawAspect="Icon" ObjectID="'.$objectId.'" r:id="'.$oleRid.'"/>'
            .'</w:object></w:r></w:p>';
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
     * 水平分隔线（空段落 + 底边框，跨厂商兼容）
     *
     * @param  array<string,mixed>  $block
     * @return string 字符串结果
     */
    private function renderRule(array $block): string
    {
        $color = Style::resolveColor($block['color'] ?? 'BFBFBF') ?? 'BFBFBF';
        $size = max(1, min(96, (int) ($block['size'] ?? 6)));
        $space = max(0, min(31, (int) ($block['space'] ?? 1)));
        // 线型由 buildBorders 统一白名单校验，支持双线/粗线等红头分隔线
        $paraStyle = [
            'borders' => ['bottom' => [
                'val' => (string) ($block['style'] ?? 'single'),
                'size' => $size,
                'space' => $space,
                'color' => $color,
            ]],
            'space_before' => (int) ($block['space_before'] ?? 120),
            'space_after' => (int) ($block['space_after'] ?? 120),
            'line_multiple' => 1.0,
        ];
        foreach (['indent_left', 'indent_right', 'align'] as $key) {
            if (isset($block[$key])) {
                $paraStyle[$key] = $block[$key];
            }
        }

        return $this->composeParagraph($paraStyle, '');
    }

    /**
     * 目录域（TOC，instrText 双引号需转义为 &quot;）
     *
     * @param  array<string,mixed>  $block
     * @return string 字符串结果
     */
    private function renderToc(array $block): string
    {
        $depth = max(1, min(9, (int) ($block['depth'] ?? 3)));
        $title = (string) ($block['title'] ?? '目录');
        $xml = '';
        if ($title !== '') {
            $xml .= '<w:p><w:pPr><w:jc w:val="center"/></w:pPr>'
                .'<w:r><w:rPr><w:b/><w:sz w:val="32"/><w:szCs w:val="32"/></w:rPr>'
                .'<w:t xml:space="preserve">'.Utils::escapeXml($title).'</w:t></w:r></w:p>';
        }
        $instruction = ' TOC \\o "1-'.$depth.'" \\h \\z \\u ';
        // 域 run 必须包裹在段落内（OOXML 规定 body 直接子级不能是裸 run，否则 Word 报损坏）
        $fieldXml = '<w:p>'.$this->renderField($instruction, [], '（目录：打开文档自动生成，或全选后按 F9 更新）').'</w:p>';

        return $xml.$fieldXml;
    }

    /**
     * 列表：每项生成带 numPr 的段落
     *
     * @param  array<string,mixed>  $block
     * @return string 字符串结果
     */
    private function renderList(array $block): string
    {
        $this->usesNumbering = true;
        $ordered = (bool) ($block['ordered'] ?? false);
        $numId = $ordered ? 1 : 2;
        $basePara = array_diff_key($block, array_flip(['type', 'items', 'ordered', 'start']));
        $xml = '';
        foreach ((array) ($block['items'] ?? []) as $item) {
            $itemArray = is_array($item) ? $item : ['text' => (string) $item];
            $level = max(0, min(8, (int) ($itemArray['level'] ?? 0)));
            $paraStyle = array_merge(
                $basePara,
                array_diff_key($itemArray, array_flip(['text', 'level', 'runs'])),
                ['numbering' => ['num_id' => $numId, 'level' => $level], 'style' => 'ListParagraph']
            );
            $paraStyle['space_before'] ??= 0;
            $paraStyle['space_after'] ??= 60;
            if (isset($itemArray['runs']) && is_array($itemArray['runs'])) {
                $xml .= $this->composeParagraph($paraStyle, $this->renderRuns($itemArray['runs'], []));
            } else {
                $xml .= $this->composeParagraph($paraStyle, $this->renderTextRun((string) ($itemArray['text'] ?? ''), $paraStyle));
            }
        }

        return $xml;
    }

    /* ---------------------------------------------------- 内部：Drawing */

    /**
     * 构建 wp:inline / wp:anchor 内部结构（不含 <w:drawing> 外壳）
     *
     * @param  array<string,mixed>  $spec  图片规格：path|data、width、height、alt、name、offset_x/y、behind
     * @param  bool  $anchor  true 生成浮动锚点结构
     * @return string 字符串结果
     */
    private function buildDrawingBody(array $spec, bool $anchor): string
    {
        $emuWidth = Utils::lengthToEmu($spec['width'] ?? 0);
        $emuHeight = Utils::lengthToEmu($spec['height'] ?? 0);
        [$pixelWidth, $pixelHeight, $mediaPath] = $this->registerImage($spec);
        $pixelWidth = max(1, $pixelWidth);
        $pixelHeight = max(1, $pixelHeight);

        // 尺寸策略：双维显式→原样；单维显式→按原图纵横比换算另一维；均未给→原始像素
        if ($emuWidth !== null && $emuHeight !== null) {
            // 双方均显式
        } elseif ($emuWidth !== null) {
            $emuHeight = (int) round($emuWidth * $pixelHeight / $pixelWidth);
        } elseif ($emuHeight !== null) {
            $emuWidth = (int) round($emuHeight * $pixelWidth / $pixelHeight);
        } else {
            $emuWidth = Utils::pxToEmu($pixelWidth);
            $emuHeight = Utils::pxToEmu($pixelHeight);
        }
        // 超过版心宽度时等比缩小，保证任何页面设置下不溢出
        $contentWidthEmu = $this->contentWidthEmu();
        if ($emuWidth > $contentWidthEmu) {
            $emuHeight = (int) round($emuHeight * $contentWidthEmu / $emuWidth);
            $emuWidth = $contentWidthEmu;
        }
        $emuWidth = max(1, $emuWidth);
        $emuHeight = max(1, $emuHeight);

        $rid = $this->addRelationship(
            'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image',
            'media/'.basename($mediaPath)
        );
        $docPrId = $this->docPrId++;
        $name = Utils::escapeXml((string) ($spec['name'] ?? '图片 '.$docPrId));
        $alt = Utils::escapeXml((string) ($spec['alt'] ?? $name));

        // CT_Inline 顺序：extent→effectExtent→docPr→cNvGraphicFramePr→graphic
        $extent = '<wp:extent cx="'.$emuWidth.'" cy="'.$emuHeight.'"/>'
            .'<wp:effectExtent l="0" t="0" r="0" b="0"/>';
        $head = '<wp:docPr id="'.$docPrId.'" name="'.$name.'" descr="'.$alt.'"/>'
            .'<wp:cNvGraphicFramePr><a:graphicFrameLocks xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" noChangeAspect="1"/></wp:cNvGraphicFramePr>';
        $graphic = '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            .'<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .'<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .'<pic:nvPicPr><pic:cNvPr id="0" name="'.$name.'"/><pic:cNvPicPr/></pic:nvPicPr>'
            .'<pic:blipFill><a:blip r:embed="'.$rid.'"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            .'<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$emuWidth.'" cy="'.$emuHeight.'"/></a:xfrm>'
            .'<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            .'</pic:pic></a:graphicData></a:graphic>';

        if (! $anchor) {
            return '<wp:inline distT="0" distB="0" distL="0" distR="0">'.$extent.$head.$graphic.'</wp:inline>';
        }
        // CT_Anchor 顺序：simplePos→positionH→positionV→extent→effectExtent→EG_WrapType→docPr→cNvGraphicFramePr→graphic
        $offsetXEmu = isset($spec['offset_x']) ? (Utils::lengthToEmu($spec['offset_x']) ?? 0) : 0;
        $offsetYEmu = isset($spec['offset_y']) ? (Utils::lengthToEmu($spec['offset_y']) ?? 0) : 0;

        return '<wp:anchor distT="0" distB="0" distL="114300" distR="114300" simplePos="0"'
            .' relativeHeight="251659264" behindDoc="'.(! empty($spec['behind']) ? '1' : '0').'" locked="0"'
            .' layoutInCell="1" allowOverlap="1">'
            .'<wp:simplePos x="0" y="0"/>'
            .'<wp:positionH relativeFrom="column"><wp:posOffset>'.$offsetXEmu.'</wp:posOffset></wp:positionH>'
            .'<wp:positionV relativeFrom="paragraph"><wp:posOffset>'.$offsetYEmu.'</wp:posOffset></wp:positionV>'
            .$extent.'<wp:wrapNone/>'.$head.$graphic
            .'</wp:anchor>';
    }

    /**
     * 版心宽度（EMU）
     *
     * @return int 整数结果（字节数/索引/数量）
     */
    private function contentWidthEmu(): int
    {
        [$pageWidth] = Utils::resolvePageSize($this->page['size'], $this->page['orientation'] === 'landscape')
            ?? [Utils::A4_WIDTH, Utils::A4_HEIGHT];
        $contentTwips = $pageWidth - (int) $this->page['margins']['left'] - (int) $this->page['margins']['right'];
        $columnCount = max(1, (int) ($this->page['columns'] ?? 1));
        if ($columnCount > 1) {
            $contentTwips = intdiv($contentTwips - ((int) $this->page['column_space'] * ($columnCount - 1)), $columnCount);
        }

        return max(Utils::pxToEmu(10), (int) round($contentTwips / Utils::TWIPS_PER_POINT * Utils::EMU_PER_POINT));
    }

    /**
     * 注册图片：读取、magic 校验、SHA-256 去重、像素尺寸解析
     *
     * @param  array<string,mixed>  $spec
     * @return array{0:int,1:int,2:string} [像素宽, 像素高, media 部件路径]
     */
    private function registerImage(array $spec): array
    {
        if (isset($spec['data']) && is_string($spec['data']) && $spec['data'] !== '') {
            $binary = $spec['data'];
            $sourceName = (string) ($spec['name'] ?? 'image');
        } elseif (isset($spec['path']) && is_string($spec['path']) && $spec['path'] !== '') {
            if (str_contains($spec['path'], "\0")) {
                throw new SecurityViolationException('图片路径包含非法 NUL 字节');
            }
            if (! is_file($spec['path'])) {
                throw new WriteException("图片文件不存在：{$spec['path']}");
            }
            $fileSize = @filesize($spec['path']);
            if ($fileSize === false || $fileSize > $this->maxImageSize) {
                throw new LimitExceededException("图片超过大小上限（{$this->maxImageSize} 字节）：{$spec['path']}");
            }
            $binary = @file_get_contents($spec['path']);
            if ($binary === false) {
                throw new WriteException("无法读取图片：{$spec['path']}");
            }
            $sourceName = basename($spec['path']);
        } else {
            throw new InvalidArgumentException('图片块必须提供 path 或 data');
        }

        $hash = hash('sha256', $binary);
        if (isset($this->mediaByHash[$hash])) {
            // 命中去重：$binary 已持有真实内容（path/data 分支读取所得），
            // 切勿用 mediaParts 中的 '__file__:' 延迟标记覆盖它
            $mediaPath = $this->mediaByHash[$hash];
        } else {
            if ($this->imageCount >= $this->maxImages) {
                throw new LimitExceededException("图片数量超过上限（{$this->maxImages}）");
            }
            $security = new Security(['max_image_size' => $this->maxImageSize]);
            $info = $security->validateImage($binary, $sourceName);
            $this->imageCount++;
            $mediaPath = 'word/media/image'.$this->imageCount.'.'.$info['extension'];
            $this->mediaByHash[$hash] = $mediaPath;
            // 控制驻留内存：媒体内容写入时再读源，构建期仅保留路径映射
            if (! isset($spec['data'])) {
                $this->mediaParts[$mediaPath] = '__file__:'.$spec['path'];
            } else {
                $this->mediaParts[$mediaPath] = $binary;
            }
            $this->mediaExtensions[$mediaPath] = $info['extension'];
        }

        [$pixelWidth, $pixelHeight] = $this->probeImageSize($binary, $spec);

        return [$pixelWidth, $pixelHeight, $mediaPath];
    }

    /**
     * 解析图片像素尺寸（纯内存解析 PNG/JPEG/GIF/BMP/WEBP 头，不写临时文件）
     *
     * @param  string  $binary  二进制内容
     * @param  array<string,mixed>  $spec  图片块配置
     * @return array{0:int,1:int}
     */
    private function probeImageSize(string $binary, array $spec): array
    {
        $size = OfficeUtil::imageSize($binary);
        if ($size !== null) {
            return $size;
        }
        // 无法探测时回退显式尺寸
        $widthEmu = Utils::lengthToEmu($spec['width'] ?? 0);
        $heightEmu = Utils::lengthToEmu($spec['height'] ?? 0);
        if ($widthEmu !== null && $heightEmu !== null) {
            return [max(1, (int) round($widthEmu / Utils::EMU_PER_PX)), max(1, (int) round($heightEmu / Utils::EMU_PER_PX))];
        }

        throw new WriteException('无法识别图片像素尺寸，请显式提供 width 与 height');
    }

    /**
     * 分配文档关系
     *
     * @param  string  $type  关系类型 URI
     * @param  string  $target  目标（相对 word/ 或绝对 URI）
     * @param  bool  $external  外部关系 TargetMode
     * @return string 字符串结果
     */
    private function addRelationship(string $type, string $target, bool $external = false): string
    {
        $scope = $this->relationshipScope;
        $this->relationshipCounters[$scope] ??= 0;
        $id = 'rId'.(++$this->relationshipCounters[$scope]);
        $this->relationships[] = ['id' => $id, 'type' => $type, 'target' => $target, 'external' => $external, 'scope' => $scope];

        return $id;
    }

    /* ---------------------------------------------------- 内部：表格 */

    /**
     * 渲染表格（含合并单元格 gridSpan / vMerge，tcPr 顺序严格按 CT_TcPr）
     *
     * @param  array<string,mixed>  $block
     * @return string 字符串结果
     */
    private function renderTable(array $block): string
    {
        $rows = array_map(static fn (array $row): array => array_values($row), array_values((array) ($block['rows'] ?? [])));
        $headerMode = $block['header'] ?? false;
        $headerRows = [];
        if (is_array($headerMode)) {
            $headerRows = [array_values($headerMode)];
        } elseif ($headerMode === true && $rows !== []) {
            $headerRows = [array_shift($rows)];
        }
        $allRows = array_merge($headerRows, $rows);
        if ($allRows === []) {
            return '';
        }

        // 占位网格：grid[row][col] = ['cell'=>…, 'colspan'=>n, 'rowspan'=>n, 'anchor'=>bool]
        $grid = [];
        $columnCount = 0;
        foreach ($allRows as $rowIndex => $row) {
            $columnIndex = 0;
            foreach ($row as $rawCell) {
                while (isset($grid[$rowIndex][$columnIndex])) {
                    $columnIndex++;
                }
                $cell = is_array($rawCell) ? $rawCell : ['text' => (string) $rawCell];
                $colspan = max(1, (int) ($cell['colspan'] ?? 1));
                $rowspan = max(1, (int) ($cell['rowspan'] ?? 1));
                $grid[$rowIndex][$columnIndex] = ['cell' => $cell, 'colspan' => $colspan, 'rowspan' => $rowspan, 'anchor' => true];
                for ($spanRow = $rowIndex; $spanRow < $rowIndex + $rowspan; $spanRow++) {
                    for ($spanColumn = $columnIndex; $spanColumn < $columnIndex + $colspan; $spanColumn++) {
                        if ($spanRow === $rowIndex && $spanColumn === $columnIndex) {
                            continue;
                        }
                        $grid[$spanRow][$spanColumn] = ['cell' => $cell, 'colspan' => 1, 'rowspan' => 1, 'anchor' => false];
                    }
                }
                $columnIndex += $colspan;
            }
            $occupied = $columnIndex;
            if (isset($grid[$rowIndex])) {
                $occupied = max($occupied, max(array_keys($grid[$rowIndex])) + 1);
            }
            $columnCount = max($columnCount, $occupied);
        }
        if ($columnCount < 1) {
            return '';
        }

        $contentWidthEmu = $this->contentWidthEmu();
        $contentWidthTwips = (int) round($contentWidthEmu / Utils::EMU_PER_POINT * Utils::TWIPS_PER_POINT);
        $widths = $block['widths'] ?? null;
        $columnWidths = [];
        if (is_array($widths) && $widths !== []) {
            foreach ($widths as $widthValue) {
                $columnWidths[] = Utils::lengthToTwips($widthValue) ?? (int) $widthValue;
            }
            while (count($columnWidths) < $columnCount) {
                $columnWidths[] = (int) floor($contentWidthTwips / max(1, $columnCount));
            }
            $columnWidths = array_slice($columnWidths, 0, $columnCount);
        } else {
            $columnWidths = array_fill(0, $columnCount, intdiv($contentWidthTwips, max(1, $columnCount)));
        }

        $borderSpec = $block['borders'] ?? [
            'top' => 'single', 'left' => 'single', 'bottom' => 'single',
            'right' => 'single', 'insideH' => 'single', 'insideV' => 'single',
        ];
        $zebra = $block['zebra'] ?? null;
        $tableFontSize = $block['font_size'] ?? null;
        $rowHeights = $block['row_heights'] ?? [];
        $headerRowCount = count($headerRows);

        $xml = '<w:tbl><w:tblPr>';
        if (! empty($block['style'])) {
            $xml .= '<w:tblStyle w:val="'.Utils::escapeXml((string) $block['style']).'"/>';
        }
        $xml .= '<w:tblW w:type="dxa" w:w="'.array_sum($columnWidths).'"/>';
        $tableAlign = Style::resolveAlignment($block['align'] ?? null);
        if ($tableAlign !== null) {
            $xml .= '<w:jc w:val="'.$tableAlign.'"/>';
        }
        if ($borderSpec !== false && is_array($borderSpec) && $borderSpec !== []) {
            $xml .= '<w:tblBorders>'.Style::buildBorders($borderSpec).'</w:tblBorders>';
        }
        if (! empty($block['cell_margins']) && is_array($block['cell_margins'])) {
            $xml .= '<w:tblCellMar>';
            foreach (['top', 'left', 'bottom', 'right'] as $side) {
                if (isset($block['cell_margins'][$side])) {
                    $twips = Utils::lengthToTwips($block['cell_margins'][$side]) ?? 0;
                    $xml .= '<w:'.$side.' w:w="'.$twips.'" w:type="dxa"/>';
                }
            }
            $xml .= '</w:tblCellMar>';
        }
        $xml .= '<w:tblLayout w:type="'.(! empty($block['autofit']) ? 'autofit' : 'fixed').'"/>';
        $xml .= '<w:tblLook w:firstColumn="1" w:firstRow="1" w:lastColumn="0" w:lastRow="0" w:noHBand="0" w:noVBand="1" w:val="04A0"/>';
        $xml .= '</w:tblPr><w:tblGrid>';
        foreach ($columnWidths as $columnWidth) {
            $xml .= '<w:gridCol w:w="'.$columnWidth.'"/>';
        }
        $xml .= '</w:tblGrid>';

        $rowCount = count($allRows);
        for ($rowIndex = 0; $rowIndex < $rowCount; $rowIndex++) {
            // vMerge continue 也属于本行，需要输出 tc；gridSpan 横向占位跳过
            $rowAnchors = array_filter($grid[$rowIndex] ?? [], static fn (array $slot): bool => $slot['anchor']);
            $xml .= '<w:tr><w:trPr>';
            if ($headerRowCount > 0 && $rowIndex < $headerRowCount && $headerMode !== false) {
                $xml .= '<w:tblHeader/>';
            }
            $rowRaw = $allRows[$rowIndex];
            if (isset($rowHeights[$rowIndex])) {
                $heightTwips = Utils::lengthToTwips($rowHeights[$rowIndex]) ?? (int) $rowHeights[$rowIndex];
                $xml .= '<w:trHeight w:val="'.$heightTwips.'" w:hRule="'.(! empty($block['row_height_exact']) ? 'exact' : 'atLeast').'"/>';
            }
            if (! empty($block['cant_split']) || (is_array($rowRaw[0] ?? null) && ! empty($rowRaw[0]['cant_split']))) {
                $xml .= '<w:cantSplit/>';
            }
            $xml .= '</w:trPr>';

            $outputCells = [];
            for ($currentColumn = 0; $currentColumn < $columnCount; $currentColumn++) {
                $slot = $grid[$rowIndex][$currentColumn] ?? null;
                if ($slot === null) {
                    $outputCells[$currentColumn] = ['kind' => 'empty'];

                    continue;
                }
                if ($slot['anchor']) {
                    $outputCells[$currentColumn] = ['kind' => 'anchor', 'slot' => $slot];

                    continue;
                }
                // 纵向被合并占据：需要输出 vMerge continue 单元格
                $anchorCell = $slot['cell'];
                if ((int) ($anchorCell['rowspan'] ?? 1) > 1) {
                    $outputCells[$currentColumn] = ['kind' => 'continue', 'slot' => $slot];
                }
                // 横向 gridSpan 占位：不输出（由 anchor 单元格 colspan 表达）
            }
            unset($rowAnchors);

            foreach ($outputCells as $currentColumn => $entry) {
                $width = $columnWidths[$currentColumn] ?? 0;
                $isHeaderRow = $rowIndex < $headerRowCount;
                match ($entry['kind']) {
                    'empty' => $xml .= $this->renderTableCell(['text' => ''], $width, $block, $rowIndex, $isHeaderRow, $zebra, $tableFontSize),
                    'continue' => $xml .= $this->renderTableCell(
                        array_merge($entry['slot']['cell'], ['vmerge_continue' => true, 'colspan' => 1, 'rowspan' => 1, 'text' => '']),
                        $width,
                        $block,
                        $rowIndex,
                        $isHeaderRow,
                        $zebra,
                        $tableFontSize
                    ),
                    default => $xml .= $this->renderTableCell(
                        $entry['slot']['cell'],
                        array_sum(array_slice($columnWidths, $currentColumn, $entry['slot']['colspan'])),
                        $block,
                        $rowIndex,
                        $isHeaderRow,
                        $zebra,
                        $tableFontSize,
                        $entry['slot']['colspan'],
                        $entry['slot']['rowspan']
                    ),
                };
            }
            $xml .= '</w:tr>';
        }

        return $xml.'</w:tbl>';
    }

    /**
     * 渲染单元格（tcPr 顺序：tcW→gridSpan→vMerge→tcBorders→shd→vAlign）
     *
     * @param  array<string,mixed>  $cell
     * @param  array<string,mixed>  $block
     * @param  int  $widthTwips  参数 widthTwips
     * @param  int  $rowIndex  行索引（0 起始）
     * @param  bool  $isHeaderRow  参数 isHeaderRow
     * @param  mixed  $zebra  参数 zebra
     * @param  float|int|null  $tableFontSize  参数 tableFontSize
     * @param  int  $colspan  参数 colspan；默认 1
     * @param  int  $rowspan  参数 rowspan；默认 1
     * @return string 字符串结果
     */
    private function renderTableCell(array $cell, int $widthTwips, array $block, int $rowIndex, bool $isHeaderRow, mixed $zebra, float|int|null $tableFontSize, int $colspan = 1, int $rowspan = 1): string
    {
        $tcPr = '<w:tcW w:type="dxa" w:w="'.max(1, $widthTwips).'"/>';
        if ($colspan > 1) {
            $tcPr .= '<w:gridSpan w:val="'.$colspan.'"/>';
        }
        if (! empty($cell['vmerge_continue'])) {
            $tcPr .= '<w:vMerge/>';
        } elseif ($rowspan > 1) {
            $tcPr .= '<w:vMerge w:val="restart"/>';
        }
        $cellBorders = $cell['borders'] ?? $block['cell_borders'] ?? null;
        if (is_array($cellBorders) && $cellBorders !== []) {
            $tcPr .= '<w:tcBorders>'.Style::buildBorders($cellBorders).'</w:tcBorders>';
        }
        $background = null;
        if (! empty($cell['bg'])) {
            $background = Style::resolveColor($cell['bg']);
        } elseif ($isHeaderRow) {
            $background = Style::resolveColor($block['header_bg'] ?? 'D9E2F3') ?? 'D9E2F3';
        } elseif (is_array($zebra)) {
            $background = Style::resolveColor($zebra[1] ?? null);
        } elseif (is_string($zebra) && $zebra !== '' && $rowIndex % 2 === 1) {
            $background = Style::resolveColor($zebra);
        }
        if ($background !== null) {
            $tcPr .= '<w:shd w:val="clear" w:color="auto" w:fill="'.$background.'"/>';
        }
        $valign = $cell['valign'] ?? $block['valign'] ?? null;
        if (in_array($valign, ['top', 'center', 'bottom'], true)) {
            $tcPr .= '<w:vAlign w:val="'.$valign.'"/>';
        }

        if (! empty($cell['vmerge_continue'])) {
            return '<w:tc><w:tcPr>'.$tcPr.'</w:tcPr><w:p/></w:tc>';
        }

        // 单元格内容：多段落数组 / runs / 标量
        $text = $cell['text'] ?? '';
        $skipKeys = ['text', 'bg', 'borders', 'valign', 'colspan', 'rowspan', 'align', 'width', 'runs', 'cant_split', 'vmerge_continue'];
        if (is_array($text) && array_is_list($text)) {
            $contentXml = '';
            foreach ($text as $line) {
                $contentXml .= $this->renderParagraph(is_array($line) ? array_merge(['type' => 'paragraph'], $line) : ['type' => 'paragraph', 'text' => (string) $line]);
            }
        } else {
            $runStyle = array_diff_key($cell, array_flip($skipKeys));
            if ($tableFontSize !== null) {
                $runStyle['size'] ??= $tableFontSize;
            }
            if ($isHeaderRow && empty($block['header_plain'])) {
                $runStyle = array_merge(
                    ['bold' => true, 'color' => Style::resolveColor($block['header_color'] ?? null) ?? '1F4E79'],
                    $runStyle
                );
            }
            $paraStyle = array_merge(
                ['space_before' => 40, 'space_after' => 40, 'line_multiple' => 1.0],
                array_intersect_key($runStyle, array_flip(['align'])),
                array_diff_key($cell, array_flip($skipKeys))
            );
            if (isset($cell['runs']) && is_array($cell['runs'])) {
                $contentXml = $this->composeParagraph($paraStyle, $this->renderRuns($cell['runs'], $runStyle));
            } else {
                $contentXml = $this->composeParagraph($paraStyle, $this->renderTextRun((string) $text, $runStyle));
            }
        }

        return '<w:tc><w:tcPr>'.$tcPr.'</w:tcPr>'.$contentXml.'</w:tc>';
    }

    /* -------------------------------------------------- 内部：部件生成 */

    /**
     * 构建 sectPr（页面设置 + 页眉页脚引用 + 分栏 + 页码起始 + 分节类型）
     *
     * 页眉页脚引用按 w:type（default/first/even）匹配部件；first 引用存在时
     * 输出 w:titlePg（首页不同），even 引用存在时由 settings.xml 输出 evenAndOddHeaders。
     *
     * @param  array<string,mixed>  $page  页面设置快照（size/orientation/margins/columns/column_space/start_page/type）
     * @return string 字符串结果
     */
    private function buildSectionProperties(array $page): string
    {
        [$pageWidth, $pageHeight] = Utils::resolvePageSize($page['size'], ($page['orientation'] ?? 'portrait') === 'landscape')
            ?? [Utils::A4_WIDTH, Utils::A4_HEIGHT];
        $xml = '<w:sectPr>';
        // schema 顺序：headerReference/footerReference（EG_HdrFtrReferences 可重复）
        foreach ($this->headerFooterParts as $part) {
            if (! isset($part['rid'])) {
                continue;
            }
            $xml .= '<w:'.$part['kind'].'Reference w:type="'.$part['type'].'" r:id="'.$part['rid'].'"/>';
        }
        // 分节类型（schema 位置：页眉页脚引用后、pgSz 前；nextPage 为默认不输出）
        $sectionType = (string) ($page['type'] ?? 'nextPage');
        if (in_array($sectionType, ['continuous', 'evenPage', 'oddPage'], true)) {
            $xml .= '<w:type w:val="'.$sectionType.'"/>';
        }
        $xml .= '<w:pgSz w:w="'.$pageWidth.'" w:h="'.$pageHeight.'"';
        if (($page['orientation'] ?? 'portrait') === 'landscape') {
            $xml .= ' w:orient="landscape"';
        }
        $xml .= '/>';
        $pageMargins = $page['margins'];
        $xml .= '<w:pgMar w:top="'.$pageMargins['top'].'" w:right="'.$pageMargins['right'].'" w:bottom="'.$pageMargins['bottom'].'" w:left="'.$pageMargins['left']
            .'" w:header="'.$pageMargins['header'].'" w:footer="'.$pageMargins['footer'].'" w:gutter="'.$pageMargins['gutter'].'"/>';
        // pgBorders 位于 pgMar 之后、pgNumType 之前（CT_SectPr schema 序列）
        if (! empty($page['borders']) && is_array($page['borders'])) {
            $pageBorderXml = Style::buildBorders($page['borders']);
            if ($pageBorderXml !== '') {
                $xml .= '<w:pgBorders w:offsetFrom="page">'.$pageBorderXml.'</w:pgBorders>';
            }
        }
        // pgNumType 位于 pgMar 之后、cols 之前（CT_SectPr schema 序列）
        $pageNumberAttributes = '';
        if (isset($page['start_page'])) {
            $pageNumberAttributes .= ' w:start="'.max(0, (int) $page['start_page']).'"';
        }
        if (isset($page['number_format'])) {
            $pageNumberAttributes .= ' w:fmt="'.Utils::escapeXml((string) $page['number_format']).'"';
        }
        if ($pageNumberAttributes !== '') {
            $xml .= '<w:pgNumType'.$pageNumberAttributes.'/>';
        }
        $columnCount = max(1, (int) ($page['columns'] ?? 1));
        if ($columnCount > 1) {
            $xml .= '<w:cols w:num="'.$columnCount.'" w:space="'.(int) ($page['column_space'] ?? 720).'"/>';
        } else {
            $xml .= '<w:cols w:space="720"/>';
        }
        // vAlign 位于 cols 之后、titlePg 之前（CT_SectPr schema 序列）
        if (isset($page['vertical_align']) && in_array($page['vertical_align'], ['top', 'center', 'bottom'], true)) {
            $xml .= '<w:vAlign w:val="'.$page['vertical_align'].'"/>';
        }
        // 首页不同：仅当存在 first 类型页眉/页脚定义时输出
        if ($this->hasFirstVariant()) {
            $xml .= '<w:titlePg/>';
        }
        // 标准 Office 网格；不声明 WPS 中文网格（type="lines"），跨厂商行距最稳定
        $xml .= '<w:docGrid w:linePitch="360"/>';

        return $xml.'</w:sectPr>';
    }

    /**
     * 是否存在 first 类型页眉/页脚定义（决定 w:titlePg）
     *
     * @return bool 成功返回 true，失败返回 false
     */
    private function hasFirstVariant(): bool
    {
        foreach ($this->headerFooterParts as $part) {
            if (($part['type'] ?? '') === 'first') {
                return true;
            }
        }

        return false;
    }

    /**
     * 构建页眉页脚部件与关系（在生成主文档前调用以注册 r:id）
     *
     * 遍历 rebuildHeaderPartsRegistry() 生成的注册表：default/first/even 各成独立
     * headerN.xml / footerN.xml 部件；first 置 hasTitlePg、even 置 hasEvenOddHeaders，
     * 供 sectPr 与 settings.xml 引用。
     */
    private function buildHeaderFooterParts(): void
    {
        foreach ($this->headerFooterParts as $partName => $entry) {
            $kind = $entry['kind'];
            $definitions = $kind === 'header' ? $this->headerDefinitions : $this->footerDefinitions;
            $definition = $definitions[$entry['type']] ?? null;
            $definitionArray = is_array($definition) ? $definition : ['text' => (string) $definition];
            // 部件内图片/链接关系必须归属页眉/页脚自身的 _rels（OPC 规范），
            // 渲染期切换 scope，渲染完成后切回主文档
            $this->relationshipScope = $partName;
            $contentXml = $this->renderHeaderFooterContent($definitionArray, $kind);
            // 文字水印注入所有页眉部件（default/first/even），保证每页背景都有
            if ($kind === 'header' && $this->watermark !== null) {
                $contentXml = $this->renderWatermarkParagraph().$contentXml;
            }
            $this->relationshipScope = '';
            $rootTag = $kind === 'header' ? 'w:hdr' : 'w:ftr';
            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<'.$rootTag.' xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"'
                .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
                .' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
                .' xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml"'
                .' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
                .' xmlns:wp14="http://schemas.microsoft.com/office/word/2010/wordprocessingDrawing"'
                .' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
                .' xmlns:v="urn:schemas-microsoft-com:vml"'
                .' xmlns:o="urn:schemas-microsoft-com:office:office"'
                .' mc:Ignorable="w14 wp14">'.$contentXml.'</'.$rootTag.'>';
            $fileName = basename($partName);
            $rid = $this->addRelationship(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.$kind,
                $fileName
            );
            $this->headerFooterParts[$partName]['rid'] = $rid;
            $this->headerFooterParts[$partName]['xml'] = $xml;
        }
    }

    /**
     * 页眉页脚内容：text / runs / page_number 组合成单段落
     *
     * @param  array<string,mixed>  $definition
     * @param  string  $kind  header / footer
     * @return string 字符串结果
     */
    private function renderHeaderFooterContent(array $definition, string $kind): string
    {
        // 多段落页眉页脚：paragraphs 每项为独立段落定义，继承顶层默认字体/对齐等配置；
        // 仅最后一个段落保留页眉默认下边框，避免多段渲染出多条横线
        if (isset($definition['paragraphs']) && is_array($definition['paragraphs']) && $definition['paragraphs'] !== []) {
            $base = array_diff_key($definition, ['paragraphs' => true]);
            $items = array_values($definition['paragraphs']);
            $last = count($items) - 1;
            $xml = '';
            foreach ($items as $index => $item) {
                $merged = is_array($item) ? array_merge($base, $item) : ['text' => (string) $item];
                if ($index !== $last && ! array_key_exists('border', $merged)) {
                    $merged['border'] = false;
                }
                $xml .= $this->renderHeaderFooterParagraph($merged, $kind);
            }

            return $xml;
        }

        return $this->renderHeaderFooterParagraph($definition, $kind);
    }

    /**
     * 渲染单个页眉/页脚段落：文本、富文本、页码、日期、文件名等只读域
     *
     * @param  array<string,mixed>  $definition
     * @param  string  $kind  header / footer
     * @return string 字符串结果
     */
    private function renderHeaderFooterParagraph(array $definition, string $kind): string
    {
        $paraStyle = array_merge(
            ['space_before' => 0, 'space_after' => 0, 'line_multiple' => 1.0],
            array_diff_key($definition, array_flip([
                'text', 'runs', 'page_number', 'page_number_prefix', 'page_number_suffix',
                'date', 'file_name', 'font_size', 'size',
                'color', 'font', 'border', 'paragraphs',
            ]))
        );
        $paraStyle['align'] ??= 'center';
        // 页眉默认下边框（Word 惯例），可传 border=false 关闭、border=[…] 自定义
        $border = $definition['border'] ?? null;
        if ($kind === 'header' && $border !== false) {
            $paraStyle['borders'] ??= is_array($border) ? $border : ['bottom' => ['val' => 'single', 'size' => 4, 'space' => 1, 'color' => 'auto']];
        }
        $defaultRun = array_intersect_key($definition, array_flip(['font', 'color', 'font_east_asia']));
        $defaultRun['size'] = $definition['font_size'] ?? $definition['size'] ?? 9;

        $inner = '';
        $text = (string) ($definition['text'] ?? '');
        if ($text !== '') {
            $inner .= $this->renderTextRun($text, $defaultRun);
        }
        if (isset($definition['runs']) && is_array($definition['runs'])) {
            $inner .= $this->renderRuns($definition['runs'], $defaultRun);
        }
        $pageNumber = $definition['page_number'] ?? false;
        if ($pageNumber !== false && $pageNumber !== 'none' && $pageNumber !== '') {
            $mode = strtoupper(trim((string) $pageNumber));
            if ($pageNumber === true || $mode === 'PAGE') {
                if ($text !== '') {
                    $inner .= $this->renderTextRun('  ', $defaultRun);
                }
                // 公文页码常用「— 1 —」形式，由前后缀包裹只读 PAGE 域
                $prefix = (string) ($definition['page_number_prefix'] ?? '');
                $suffix = (string) ($definition['page_number_suffix'] ?? '');
                if ($prefix !== '') {
                    $inner .= $this->renderTextRun($prefix, $defaultRun);
                }
                $inner .= $this->renderField(' PAGE ', $defaultRun);
                if ($suffix !== '') {
                    $inner .= $this->renderTextRun($suffix, $defaultRun);
                }
            } elseif ($mode === 'X/Y' || $mode === 'PAGES') {
                $inner .= $this->renderTextRun('第 ', $defaultRun);
                $inner .= $this->renderField(' PAGE ', $defaultRun);
                $inner .= $this->renderTextRun(' 页 / 共 ', $defaultRun);
                $inner .= $this->renderField(' NUMPAGES ', $defaultRun);
                $inner .= $this->renderTextRun(' 页', $defaultRun);
            } elseif ($mode === 'SECTIONPAGES') {
                $inner .= $this->renderTextRun('本节第 ', $defaultRun);
                $inner .= $this->renderField(' PAGE ', $defaultRun);
                $inner .= $this->renderTextRun(' 页 / 共 ', $defaultRun);
                $inner .= $this->renderField(' SECTIONPAGES ', $defaultRun);
                $inner .= $this->renderTextRun(' 页', $defaultRun);
            }
        }
        // 日期域：true 使用 Y-m-d，字符串按 PHP 日期格式给出；仅写入只读 DATE 域
        $date = $definition['date'] ?? false;
        if ($date !== false && $date !== '' && $date !== 'none') {
            $phpFormat = is_string($date) ? $date : 'Y-m-d';
            $wordFormat = self::wordDateFormat($phpFormat);
            if ($inner !== '') {
                $inner .= $this->renderTextRun('  ', $defaultRun);
            }
            $inner .= $this->renderField(' DATE \\@ "'.$wordFormat.'" ', $defaultRun, date($phpFormat));
        }
        if (! empty($definition['file_name'])) {
            if ($inner !== '') {
                $inner .= $this->renderTextRun('  ', $defaultRun);
            }
            $cached = is_string($definition['file_name']) ? $definition['file_name'] : '';
            $inner .= $this->renderField(' FILENAME ', $defaultRun, $cached);
        }
        if ($inner === '') {
            $inner = '<w:r><w:t xml:space="preserve"> </w:t></w:r>';
        }

        return $this->composeParagraph($paraStyle, $inner);
    }

    /**
     * PHP 日期格式转换为 Word DATE 域的 \@ 图片开关格式
     *
     * @param  string  $phpFormat  PHP date() 格式串
     * @return string Word 日期域格式串
     */
    private static function wordDateFormat(string $phpFormat): string
    {
        $map = [
            'Y' => 'yyyy', 'y' => 'yy', 'm' => 'MM', 'n' => 'M',
            'd' => 'dd', 'j' => 'd', 'H' => 'HH', 'h' => 'hh',
            'i' => 'mm', 's' => 'ss', 'A' => 'AM/PM', 'a' => 'am/pm',
        ];
        // PHP date() 用双引号包裹字面量，Word DATE \@ 开关内则用单引号；
        // 若直接保留双引号会提前关闭 \@ "..." 开关，导致日期域失效。
        $parts = explode('"', $phpFormat);
        $out = '';
        foreach ($parts as $index => $part) {
            $out .= ($index % 2 === 1)
                ? "'".str_replace("'", '', $part)."'"
                : strtr($part, $map);
        }

        return $out;
    }

    /**
     * 文字水印段落：页眉内 VML t136 文本路径形状，behindDoc 语义由负 z-index 保证
     *
     * shapetype 定义块为 Word 官方固定样板（Office / WPS 文字实测渲染一致），
     * 形状绝对定位、水平垂直居中于页边距范围、默认 -45° 斜排。
     *
     * @return string 字符串结果
     */
    private function renderWatermarkParagraph(): string
    {
        $text = htmlspecialchars($this->watermark['text'], ENT_QUOTES | ENT_XML1, 'UTF-8');
        $color = $this->watermark['color'];
        $opacity = (string) (int) round($this->watermark['opacity'] * 100);
        $sizePt = $this->watermark['size'];
        $rotation = (int) round($this->watermark['rotation']);
        // 画布尺寸按文字长度粗略自适应，textpath fitshape 自动缩放填满
        $widthPt = max(180.0, min(620.0, mb_strlen((string) $this->watermark['text']) * $sizePt * 0.85));
        $heightPt = $sizePt * 1.6;

        $shapetype = '<v:shapetype id="_x0000_t136" coordsize="21600,21600" o:spt="136" adj="10800"'
            .' path="m@7,l@8,m@5,21600 l@6,21600 l@5,21600 l@5,0 l@6,0 l@7,0 @7,@9 m@7,@9 l@6,@8 m@7,@8 l@6,@9 @7,@11 m@7,@12 l@6,@12 m@7,@12 l@6,@11 @7,@10 e">'
            .'<v:formulas>'
            .'<v:f eqn="sum #0 0 10800"/><v:f eqn="prod #0 2 1"/><v:f eqn="sum 21600 0 @1"/>'
            .'<v:f eqn="sum 0 0 @2"/><v:f eqn="sum 21600 0 @3"/><v:f eqn="if @0 @3 0"/>'
            .'<v:f eqn="if @0 21600 @1"/><v:f eqn="if @0 0 @2"/><v:f eqn="if @0 @4 21600"/>'
            .'<v:f eqn="mid @5 @6"/><v:f eqn="mid @8 @5"/><v:f eqn="mid @7 @8"/>'
            .'<v:f eqn="mid @6 @7"/><v:f eqn="sum @6 0 @5"/>'
            .'</v:formulas>'
            .'<v:path textpathok="t" o:connecttype="custom"'
            .' o:connectlocs="@9,0;@8,10800;@11,21600;@10,10800" o:connectangles="270,180,90,0"/>'
            .'<v:textpath on="t" fitshape="t"/>'
            .'<v:handles><v:h position="#0,bottomRight" xrange="6629,14971"/></v:handles>'
            .'<o:lock v:ext="edit" text="t" shapetype="t"/>'
            .'</v:shapetype>';

        $shape = '<v:shape id="PowerPlusWaterMarkObject" o:spid="_x0000_s2049" type="#_x0000_t136"'
            .' style="position:absolute;margin-left:0;margin-top:0;width:'.$widthPt.'pt;height:'.$heightPt.'pt'
            .';rotation:'.$rotation.';z-index:-251656192'
            .';mso-position-horizontal:center;mso-position-horizontal-relative:margin'
            .';mso-position-vertical:center;mso-position-vertical-relative:margin"'
            .' o:allowincell="f" fillcolor="#'.$color.'" stroked="f">'
            .'<v:fill opacity="'.$opacity.'%"/>'
            .'<v:textpath style="font-family:&quot;Microsoft YaHei&quot;;font-size:1pt" string="'.$text.'"/>'
            .'</v:shape>';

        return '<w:p><w:pPr><w:spacing w:before="0" w:after="0" w:line="240" w:lineRule="auto"/></w:pPr>'
            .'<w:r><w:rPr><w:noProof/></w:rPr><w:pict>'.$shapetype.$shape.'</w:pict></w:r>'
            .'</w:p>';
    }

    /**
     * 封面页 XML：垂直居中的大标题 + 副标题 + 元信息 + 日期 + 分页符
     *
     * 直接产出 body 级段落序列，构建期前置到正文最前；封面计入总页数
     * （如需"封面不计数"，配合 footer.first 空页脚 + 正文节 setPageStart 重开）。
     *
     * @return string 字符串结果
     */
    private function renderCoverXml(): string
    {
        $cover = $this->cover;
        $titleColor = $cover['color'] ?? '1F3864';
        $metaLines = $cover['meta'] ?? [];
        if (is_string($metaLines)) {
            $metaLines = $metaLines === '' ? [] : [$metaLines];
        }
        $title = (string) $cover['title'];

        $xml = '';
        // 顶部留白把标题块压到页面视觉中部（A4 正文高约 700pt，留 220pt）
        $xml .= '<w:p><w:pPr><w:spacing w:before="4400" w:after="0" w:line="240" w:lineRule="auto"/></w:pPr></w:p>';
        $xml .= '<w:p><w:pPr><w:spacing w:after="240"/><w:jc w:val="center"/>'
            .'<w:rPr><w:b/><w:color w:val="'.$titleColor.'"/><w:sz w:val="72"/><w:szCs w:val="72"/></w:rPr></w:pPr>'
            .'<w:r><w:rPr><w:b/><w:color w:val="'.$titleColor.'"/><w:sz w:val="72"/><w:szCs w:val="72"/></w:rPr>'
            .'<w:t xml:space="preserve">'.Utils::escapeXml($title).'</w:t></w:r></w:p>';
        if (($cover['subtitle'] ?? '') !== '') {
            $xml .= '<w:p><w:pPr><w:spacing w:after="360"/><w:jc w:val="center"/>'
                .'<w:rPr><w:color w:val="595959"/><w:sz w:val="36"/><w:szCs w:val="36"/></w:rPr></w:pPr>'
                .'<w:r><w:rPr><w:color w:val="595959"/><w:sz w:val="36"/><w:szCs w:val="36"/></w:rPr>'
                .'<w:t xml:space="preserve">'.Utils::escapeXml((string) $cover['subtitle']).'</w:t></w:r></w:p>';
        }
        // 标题下装饰横线（1-3 条，Word 惯例的段落底边框实现）
        $decorationLines = max(0, min(3, (int) ($cover['bottom_lines'] ?? 1)));
        for ($lineIndex = 0; $lineIndex < $decorationLines; $lineIndex++) {
            $xml .= '<w:p><w:pPr>'
                .'<w:pBdr><w:bottom w:val="single" w:sz="'.($lineIndex === 0 ? '18' : '6').'" w:space="1" w:color="'.$titleColor.'"/></w:pBdr>'
                .'<w:spacing w:after="0" w:line="240" w:lineRule="auto"/><w:jc w:val="center"/></w:pPr></w:p>';
        }
        foreach ($metaLines as $metaLine) {
            $xml .= '<w:p><w:pPr><w:spacing w:before="120"/><w:jc w:val="center"/>'
                .'<w:rPr><w:color w:val="404040"/><w:sz w:val="24"/><w:szCs w:val="24"/></w:rPr></w:pPr>'
                .'<w:r><w:rPr><w:color w:val="404040"/><w:sz w:val="24"/><w:szCs w:val="24"/></w:rPr>'
                .'<w:t xml:space="preserve">'.Utils::escapeXml((string) $metaLine).'</w:t></w:r></w:p>';
        }
        if (($cover['date'] ?? '') !== '') {
            $xml .= '<w:p><w:pPr><w:spacing w:before="1200"/><w:jc w:val="center"/>'
                .'<w:rPr><w:color w:val="7F7F7F"/><w:sz w:val="24"/><w:szCs w:val="24"/></w:rPr></w:pPr>'
                .'<w:r><w:rPr><w:color w:val="7F7F7F"/><w:sz w:val="24"/><w:szCs w:val="24"/></w:rPr>'
                .'<w:t xml:space="preserve">'.Utils::escapeXml((string) $cover['date']).'</w:t></w:r></w:p>';
        }
        $xml .= '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';

        return $xml;
    }

    /**
     * OOXML 复杂域（fldChar begin → instrText → separate → 缓存值 → end）
     *
     * @param  string  $instruction  域指令（如 ' PAGE '、' TOC \\o "1-3" '）
     * @param  array<string,mixed>  $style  run 样式
     * @param  string  $cached  缓存显示值
     * @return string 字符串结果
     */
    private function renderField(string $instruction, array $style, string $cached = '1'): string
    {
        // 写出侧纵深防御：本类库合法域仅限分页/目录类只读域，域指令入口显式白名单，
        // 杜绝未来新增块类型误传 DDE/INCLUDETEXT 等危险指令（读取侧拦截见 Security）
        if (preg_match('/\b(DDEAUTO|DDE|INCLUDETEXT|IMPORT|FILTERXML)\b/i', $instruction) === 1) {
            throw new WriteException('文档构建拒绝写入危险域指令（'.substr(preg_replace('/\s+/', ' ', $instruction) ?? $instruction, 0, 60).'）');
        }
        $rPr = $this->resolveRunProperties($style);
        $openRun = static fn (string $content): string => $rPr !== '' ? '<w:r>'.$rPr.$content.'</w:r>' : '<w:r>'.$content.'</w:r>';

        return $openRun('<w:fldChar w:fldCharType="begin"/>')
            .$openRun('<w:instrText xml:space="preserve">'.htmlspecialchars($instruction, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</w:instrText>')
            .$openRun('<w:fldChar w:fldCharType="separate"/>')
            .($cached !== '' ? $openRun('<w:t xml:space="preserve">'.Utils::escapeXml($cached).'</w:t>') : '')
            .$openRun('<w:fldChar w:fldCharType="end"/>');
    }

    /**
     * 写入 ZIP 全部部件（顺序：Content_Types → 关系 → 主部件 → 媒体 → 属性）
     *
     * @param  ZipWriter  $zip  纯内存 ZIP 打包器
     * @param  string  $documentXml  参数 documentXml
     */
    private function writePackageParts(ZipWriter $zip, string $documentXml): void
    {
        $zip->add('[Content_Types].xml', $this->buildContentTypes());

        $coreRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            .'</Relationships>';
        $zip->add('_rels/.rels', $coreRels);

        // word/_rels/document.xml.rels：固定部件 rId1-rId4 + 主文档动态关系
        $documentRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/fontTable" Target="fontTable.xml"/>';
        if ($this->usesNumbering) {
            $documentRels .= '<Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/>';
        }
        // 按宿主部件拆分关系：'' 归主文档，页眉/页脚各自成 _rels/<part>.rels（OPC 规范）
        $scopedRels = [];
        foreach ($this->relationships as $relationship) {
            $scope = $relationship['scope'];
            if ($scope === '' || ! isset($this->headerFooterParts[$scope])) {
                $targetMode = $relationship['external'] ? ' TargetMode="External"' : '';
                $documentRels .= '<Relationship Id="'.$relationship['id'].'"'
                    .' Type="'.htmlspecialchars($relationship['type'], ENT_XML1 | ENT_QUOTES, 'UTF-8').'"'
                    .' Target="'.Utils::escapeXml($relationship['target']).'"'.$targetMode.'/>';

                continue;
            }
            $targetMode = $relationship['external'] ? ' TargetMode="External"' : '';
            $scopedRels[$scope][] = '<Relationship Id="'.$relationship['id'].'"'
                .' Type="'.htmlspecialchars($relationship['type'], ENT_XML1 | ENT_QUOTES, 'UTF-8').'"'
                .' Target="'.Utils::escapeXml($relationship['target']).'"'.$targetMode.'/>';
        }
        $documentRels .= '</Relationships>';
        $zip->add('word/_rels/document.xml.rels', $documentRels);
        foreach ($scopedRels as $scope => $entries) {
            $directory = dirname($scope);
            $base = basename($scope);
            $zip->add(($directory === '.' ? '' : $directory.'/').'_rels/'.$base.'.rels',
                '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .implode('', $entries)
                .'</Relationships>');
        }

        $zip->add('word/document.xml', $documentXml);
        // 键名映射：setBaseStyle 存 font/font_east_asia/size，defaultStylesXml 读 base_* 前缀
        $zip->add('word/styles.xml', Style::defaultStylesXml([
            'base_font' => $this->baseStyle['font'] ?? null,
            'base_font_east_asia' => $this->baseStyle['font_east_asia'] ?? null,
            'base_size' => $this->baseStyle['size'] ?? null,
        ]));
        $hasEvenOdd = false;
        foreach ($this->headerFooterParts as $part) {
            if (($part['type'] ?? '') === 'even') {
                $hasEvenOdd = true;
                break;
            }
        }
        $zip->add('word/settings.xml', Style::defaultSettingsXml([
            'zoom' => $this->zoom,
            'update_fields' => $this->hasToc || $this->updateFields,
            'even_odd_headers' => $hasEvenOdd,
        ]));
        $fontList = array_keys($this->fontNames);
        if ($fontList === []) {
            $fontList = [Style::FONT_LATIN, Style::FONT_SONG];
        }
        $zip->add('word/fontTable.xml', Style::fontTableXml($fontList));
        if ($this->usesNumbering) {
            $zip->add('word/numbering.xml', Style::numberingXml());
        }
        foreach ($this->headerFooterParts as $part) {
            $zip->add($part['part'], $part['xml']);
        }
        if ($this->comments !== []) {
            $zip->add('word/comments.xml', $this->buildCommentsXml());
        }
        foreach ($this->mediaParts as $partName => $stored) {
            if (str_starts_with($stored, '__file__:')) {
                $binary = @file_get_contents(substr($stored, 9));
                if ($binary === false) {
                    throw new WriteException("无法读取媒体文件：{$partName}");
                }
                $zip->add($partName, $binary);
                unset($binary);
            } else {
                $zip->add($partName, $stored);
            }
        }

        $zip->add('docProps/core.xml', $this->buildCoreXml());
        $zip->add('docProps/app.xml', $this->buildAppXml());
    }

    /**
     * 构建 word/comments.xml（批注部件，author/date/text 来自渲染期登记）
     *
     * @return string 字符串结果
     */
    private function buildCommentsXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:comments xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"'
            .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            .' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            .' xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml"'
            .' mc:Ignorable="w14">';
        foreach ($this->comments as $id => $comment) {
            $author = Utils::escapeXml($comment['author']);
            $initials = Utils::escapeXml($comment['initials'] !== '' ? $comment['initials'] : mb_substr($comment['author'], 0, 1));
            $date = Utils::escapeXml($comment['date']);
            // 批注内容段落：\n 分段，与正文同款 run 渲染（继承基础字号）
            $paragraphs = '';
            $lines = explode("\n", $comment['text']);
            foreach ($lines as $lineIndex => $line) {
                // 首段带 annotationRef（真实 Word 输出即如此），其余仅文本段落
                $referenceRun = $lineIndex === 0 ? '<w:r><w:annotationRef/></w:r>' : '';
                $paragraphs .= '<w:p>'.$referenceRun
                    .'<w:r><w:t xml:space="preserve">'.Utils::escapeXml($line).'</w:t></w:r></w:p>';
            }
            if ($paragraphs === '') {
                $paragraphs = '<w:p><w:r><w:t xml:space="preserve"> </w:t></w:r></w:p>';
            }
            $xml .= '<w:comment w:id="'.$id.'" w:author="'.$author.'" w:initials="'.$initials.'" w:date="'.$date.'">'
                .$paragraphs.'</w:comment>';
        }

        return $xml.'</w:comments>';
    }

    /**
     * core.xml
     *
     * @return string 字符串结果
     */
    private function buildCoreXml(): string
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $fields = [
            'dc:title' => $this->properties['title'] ?? '',
            'dc:subject' => $this->properties['subject'] ?? '',
            'dc:creator' => $this->properties['creator'] ?? '',
            'cp:keywords' => $this->properties['keywords'] ?? '',
            'dc:description' => $this->properties['description'] ?? '',
            'cp:lastModifiedBy' => $this->properties['last_modified_by'] ?? ($this->properties['creator'] ?? ''),
            'cp:category' => $this->properties['category'] ?? '',
            'dc:language' => $this->properties['language'] ?? 'zh-CN',
        ];
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
            .' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/"'
            .' xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">';
        foreach ($fields as $tag => $value) {
            if ((string) $value !== '') {
                $xml .= '<'.$tag.'>'.Utils::escapeXml((string) $value).'</'.$tag.'>';
            }
        }
        $xml .= '<cp:revision>1</cp:revision>'
            .'<dcterms:created xsi:type="dcterms:W3CDTF">'.Utils::escapeXml((string) ($this->properties['created'] ?? $now)).'</dcterms:created>'
            .'<dcterms:modified xsi:type="dcterms:W3CDTF">'.Utils::escapeXml((string) ($this->properties['modified'] ?? $now)).'</dcterms:modified>'
            .'</cp:coreProperties>';

        return $xml;
    }

    /**
     * app.xml（extended-properties）
     *
     * @return string 字符串结果
     */
    private function buildAppXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"'
            .' xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            .'<Application>zxf\\Utils Word (PHP)</Application>'
            .'<DocSecurity>0</DocSecurity><ScaleCrop>false</ScaleCrop>'
            .'<LinksUpToDate>false</LinksUpToDate><SharedDoc>false</SharedDoc>'
            .'<HyperlinksChanged>false</HyperlinksChanged><AppVersion>16.0000</AppVersion>';
        if (! empty($this->properties['company'])) {
            $xml .= '<Company>'.Utils::escapeXml((string) $this->properties['company']).'</Company>';
        }
        if (! empty($this->properties['manager'])) {
            $xml .= '<Manager>'.Utils::escapeXml((string) $this->properties['manager']).'</Manager>';
        }
        $template = (string) ($this->properties['template'] ?? 'Normal.dotm');
        $xml .= '<Template>'.Utils::escapeXml($template).'</Template></Properties>';

        return $xml;
    }

    /**
     * [Content_Types].xml（按实际部件与媒体动态声明）
     *
     * @return string 字符串结果
     */
    private function buildContentTypes(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>';
        $mimeMap = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'gif' => 'image/gif',
            'bmp' => 'image/bmp',
            'webp' => 'image/webp',
        ];
        foreach (array_unique(array_values($this->mediaExtensions)) as $extension) {
            if (isset($mimeMap[$extension])) {
                $xml .= '<Default Extension="'.$extension.'" ContentType="'.$mimeMap[$extension].'"/>';
            }
        }
        if ($this->attachments !== []) {
            $xml .= '<Default Extension="bin" ContentType="application/vnd.openxmlformats-officedocument.oleObject"/>';
        }
        $overrides = [
            '/word/document.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
            '/word/styles.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml',
            '/word/settings.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml',
            '/word/fontTable.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.fontTable+xml',
            '/docProps/core.xml' => 'application/vnd.openxmlformats-package.core-properties+xml',
            '/docProps/app.xml' => 'application/vnd.openxmlformats-officedocument.extended-properties+xml',
        ];
        if ($this->usesNumbering) {
            $overrides['/word/numbering.xml'] = 'application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml';
        }
        if ($this->comments !== []) {
            $overrides['/word/comments.xml'] = 'application/vnd.openxmlformats-officedocument.wordprocessingml.comments+xml';
        }
        foreach ($this->headerFooterParts as $part) {
            $overrides['/'.$part['part']] = 'application/vnd.openxmlformats-officedocument.wordprocessingml.'.$part['kind'].'.xml+xml';
        }
        foreach ($overrides as $partName => $contentType) {
            $xml .= '<Override PartName="'.$partName.'" ContentType="'.$contentType.'"/>';
        }

        return $xml.'</Types>';
    }
}
