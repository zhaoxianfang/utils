<?php

/**
 * ============================================================================
 * Word 文档导入器（纯 PHP，WPS / Microsoft Office 双兼容）
 * ============================================================================
 *
 * 直接解析 .docx / .docm（OOXML zip 包），不依赖任何第三方库。基于对真实
 * Office / WPS 样本的逐节点分析实现：
 * - 段落、run 级文本与样式回读（字体/字号/颜色/粗斜体/下划线/删除线/上下标/高亮）
 * - 表格（含 gridSpan 横向合并、vMerge 纵向合并还原为 colspan/rowspan）
 * - 图片：DrawingML（wp:inline/wp:anchor → a:blip r:embed）与旧式 VML
 *   （w:pict/v:shape/imagedata r:id）双通道提取，可按序落盘
 * - 超链接（外部 URL + 内部锚点）、书签、列表编号信息、标题级别
 * - 页眉页脚（含 default/first/even 类型）、多分节页面设置（page_sections，
 *   含页码起始/分节类型/页眉引用映射）、分栏、批注（comments=true 时）
 * - 文本框（wps:txbx/txbxContent）文字并入段落、顶层 sdt 内容控件展开
 * - 文档属性、app.xml 生成器标记（识别 Office/WPS）
 * - 只读元数据 meta()：低内存统计段落/表格/图片数量、页面信息等
 *
 * 读取结果数据结构（read()）：
 * ```
 * [
 *   'title' => string,             // 文档标题（core.xml）
 *   'generator' => string,         // 生成器标记（app.xml Application，如 WPS Office_12.1 / Microsoft Office Word）
 *   'vendor' => 'wps'|'office'|'unknown',
 *   'sections' => [                // 按 body 出现顺序的结构化块
 *     ['type'=>'paragraph','text'=>…,'style'=>[…],'runs'=>[…]],
 *     ['type'=>'table','rows'=>[[cell,…],…],'header'=>bool],
 *     …
 *   ],
 *   'text' => string,              // 全文纯文本（段落 \n 分隔）
 *   'paragraphs' => [ … ],         // 仅段落块
 *   'tables' => [ ['rows'=>[[cell,…],…],'header'=>bool], … ],  // 结构化表格
 *   'images' => [                  // 图片清单（binary 仅在 options.binary=true 时携带）
 *     ['part'=>'word/media/image1.png','host_part'=>'word/document.xml',
 *      'anchor'=>['type'=>'paragraph','index'=>3,'run'=>1],
 *      'relation'=>'rId9','name'=>…,'alt'=>…,'width_emu'=>…,'height_emu'=>…,
 *      'width_px'=>…,'height_px'=>…,'mode'=>'inline'|'anchor','format'=>'png',
 *      'binary'=>…（仅 options.binary）,'saved_path'=>…（仅 options.save_images）],
 *   ],
 *   'hyperlinks' => [ ['text'=>…,'url'=>…|null,'anchor'=>…|null], … ],
 *   'bookmarks' => [ ['name'=>…,'id'=>…], … ],
 *   'headings' => [ ['level'=>1,'text'=>…], … ],
 *   'page' => ['size'=>'A4','orientation'=>'portrait','margins'=>[…],
 *              // 扩展键（存在才输出）：start_page / number_format / title_page /
 *              // section_type / column_space / doc_grid / width_twips / height_twips
 *              ],
 *   'page_sections' => [ …每个 sectPr（按文档顺序，含 body 末节）一条 page 结构，
 *                        另带 header_refs / footer_refs：{type => 'word/headerN.xml'} ],
 *   'headers' => [ ['part'=>'word/header1.xml','type'=>'default|first|even','text'=>…,
 *                   'runs'=>[…],'images'=>[…同 images 结构…],'links'=>[…同 hyperlinks 结构…]], … ],
 *   'footers' => [ … ],
 *   'comments' => [ id => ['author'=>…,'initials'=>…,'date'=>…,'text'=>…] ],  // 仅 options.comments=true
 *   'properties' => [ …core.xml 属性… ],
 *   'stats' => ['paragraphs'=>…,'tables'=>…,'images'=>…,'chars'=>…],
 * ]
 * ```
 *
 * 段落文本约定：软回车 \n、分页符 \f、分栏符 \v；文本框（txbxContent）内文字并入段落。
 *
 * @package     zxf\Utils\Office\Word
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;
use Throwable;
use ZipArchive;
use zxf\Utils\Office\Detector;
use zxf\Utils\Office\FileGuard;
use zxf\Utils\Office\Word\Exception\InvalidFormatException;
use zxf\Utils\Office\Word\Exception\LimitExceededException;
use zxf\Utils\Office\Word\Exception\SecurityViolationException;
use zxf\Utils\Office\Word\Exception\WriteException;

/**
 * Word 文档导入器
 *
 * 读取 .docx / .docm（Office 与 WPS 双厂商样本实证兼容）。
 *
 * 宏文档边界：出于安全默认，含 vbaProject.bin 的 .docm 会被
 * SecurityViolationException 拒绝（本类库从不执行宏，仅解析内容）。
 * 确需读取可信来源的宏文档时，可在读取选项中传
 * ['reject_macros' => false] 显式放行。
 */
final class Import
{
    /** @var string WordprocessingML 主命名空间 */
    public const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** @var string 关系命名空间 */
    public const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @var string DrawingML wordprocessingDrawing 命名空间 */
    public const NS_WP = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';

    /** @var string DrawingML main 命名空间 */
    public const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    /** @var string VML 命名空间 */
    public const NS_V = 'urn:schemas-microsoft-com:vml';

    /** @var string office 文档关系命名空间（drawing rels 用 type 尾段区分） */
    public const NS_RELTYPE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @var ZipArchive|null 已打开的包 */
    private ?ZipArchive $zip = null;

    /** @var string 源文件路径 */
    private string $filePath;

    /** @var Security 安全校验器 */
    private Security $security;

    /** @var array<string,array<string,array{target:string,external:bool}>> 关系缓存：部件路径 => [rId => 关系] */
    private array $relsCache = [];

    /** @var DOMDocument|null 主文档 DOM */
    private ?DOMDocument $document = null;

    /** @var DOMXPath|null 主文档 XPath */
    private ?DOMXPath $xpath = null;

    /** @var array<int,array{author:string,initials:string,date:string,text:string}> 批注映射：id => 内容（parse 时按需加载） */
    private array $commentsMap = [];

    /** @var array<string,string> 样式表 w:name 映射：styleId => name（如 Heading1 => heading 1） */
    private array $styleNames = [];

    /** @var string 当前解析元素所属部件（正文或页眉/页脚），关系按部件解析 */
    private string $currentPart = 'word/document.xml';

    /** @var array<string,array<int,array{text:string,style:array<string,mixed>}>|null> 批注缓存（可选） */
    private ?array $commentsCache = null;

    /** @var array<string,string> 媒体字节缓存：包内路径 => 二进制（同图多处引用去重解压） */
    private array $mediaCache = [];

    /**
     * @param  string  $filePath  .docx / .docm 文件路径
     * @param  Security|null  $security  自定义安全配置
     */
    public function __construct(string $filePath, ?Security $security = null)
    {
        $this->filePath = $filePath;
        $this->security = $security ?? new Security();
        $this->load();
    }

    /**
     * 从读取选项中提取安全配置，构建 Security（无任何安全键时返回 null 走默认）
     *
     * 支持的选项键与 Security 构造一致：reject_macros / reject_embedded /
     * max_source_size / max_uncompressed_size / max_compression_ratio /
     * max_entries / max_xml_size / max_image_size / max_images。
     *
     * 注意：.docm 宏文档默认因 vbaProject.bin 被拒而不可读；确需读取可信来源的
     * 宏文档时传 ['reject_macros' => false]，类库仅解析文档内容，绝不执行宏。
     *
     * @param  array<string,mixed>  $options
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
     * @return ?Security ?Security 类型结果
     */
    private static function securityFrom(array $options): ?Security
    {
        $keys = [
            'reject_macros', 'reject_embedded', 'reject_dde_fields', 'max_source_size', 'max_uncompressed_size',
            'max_compression_ratio', 'max_entries', 'max_xml_size', 'max_image_size', 'max_images',
        ];
        $securityOptions = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $options)) {
                $securityOptions[$key] = $options[$key];
            }
        }
        // attachments=true 是「安全解析嵌入附件」的显式开关：
        // 自动放开 reject_embedded（否则 Security 会在开包阶段拒掉 word/embeddings/*），
        // 附件本身仍受扩展名白名单、大小限制与只读元数据约束，绝不执行。
        if (! empty($options['attachments']) && ! array_key_exists('reject_embedded', $options)) {
            $securityOptions['reject_embedded'] = false;
        }

        return $securityOptions === [] ? null : new Security($securityOptions);
    }

    /**
     * 静态快捷读取
     *
     * @param  string  $filePath  文件路径
     * @param  array<string,mixed>  $options  见 parse()，并支持 Security 安全键（如 reject_macros）
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `images`（bool，默认 false）：是否提取图片清单
     *   - `binary`（bool，默认 false）：是否在图片清单中携带二进制 data 字段
     *   - `save_images`（string|null，默认 null）：图片落盘目录；设置后按 0444 只读保存
     *   - `save_image_name`（callable|null，默认 null）：自定义落盘文件名回调 function($mediaPath,$index,$info):string
     *   - `include_hidden`（bool，默认 false）：是否解析隐藏文本（w:vanish）
     *   - `comments`（bool，默认 false）：是否提取批注（段落 comments 键 + 顶层 comments）
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析嵌入附件（默认安全策略拒绝 embeddings）
     *   - `attachment_binary`（bool，默认 false）：是否在附件清单中返回 binary 字段
     *   - `save_attachments`（string|null，默认 null）：附件落盘目录；设置后按 0444 只读保存
     *   - `max_chars`（int，默认 0）：全文字符上限，0 表示不限；超限抛 LimitExceededException
     *   - `security`（Security|array|null，默认 null）：自定义安全校验器实例或 Security 构造选项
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
     * @return array<string,mixed>
     */
    public static function read(string $filePath, array $options = []): array
    {
        $import = new self($filePath, self::securityFrom($options));
        try {
            return $import->parse($options);
        } finally {
            $import->close();
        }
    }

    /**
     * 静态快捷提取全文纯文本
     *
     * @param  string  $filePath  文件路径
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `images`（bool，默认 false）：是否提取图片清单
     *   - `binary`（bool，默认 false）：是否在图片清单中携带二进制 data 字段
     *   - `save_images`（string|null，默认 null）：图片落盘目录；设置后按 0444 只读保存
     *   - `save_image_name`（callable|null，默认 null）：自定义落盘文件名回调 function($mediaPath,$index,$info):string
     *   - `include_hidden`（bool，默认 false）：是否解析隐藏文本（w:vanish）
     *   - `comments`（bool，默认 false）：是否提取批注（段落 comments 键 + 顶层 comments）
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析嵌入附件（默认安全策略拒绝 embeddings）
     *   - `attachment_binary`（bool，默认 false）：是否在附件清单中返回 binary 字段
     *   - `save_attachments`（string|null，默认 null）：附件落盘目录；设置后按 0444 只读保存
     *   - `max_chars`（int，默认 0）：全文字符上限，0 表示不限；超限抛 LimitExceededException
     *   - `security`（Security|array|null，默认 null）：自定义安全校验器实例或 Security 构造选项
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
     * @return string 字符串结果
     */
    public static function text(string $filePath, array $options = []): string
    {
        return self::read($filePath, $options)['text'];
    }

    /**
     * 静态快捷提取表格数据（首表行数组或全部表格结构）
     *
     * @param  string  $filePath  文件路径
     * @param  bool  $all  参数 all；默认 false
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `images`（bool，默认 false）：是否提取图片清单
     *   - `binary`（bool，默认 false）：是否在图片清单中携带二进制 data 字段
     *   - `save_images`（string|null，默认 null）：图片落盘目录；设置后按 0444 只读保存
     *   - `save_image_name`（callable|null，默认 null）：自定义落盘文件名回调 function($mediaPath,$index,$info):string
     *   - `include_hidden`（bool，默认 false）：是否解析隐藏文本（w:vanish）
     *   - `comments`（bool，默认 false）：是否提取批注（段落 comments 键 + 顶层 comments）
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析嵌入附件（默认安全策略拒绝 embeddings）
     *   - `attachment_binary`（bool，默认 false）：是否在附件清单中返回 binary 字段
     *   - `save_attachments`（string|null，默认 null）：附件落盘目录；设置后按 0444 只读保存
     *   - `max_chars`（int，默认 0）：全文字符上限，0 表示不限；超限抛 LimitExceededException
     *   - `security`（Security|array|null，默认 null）：自定义安全校验器实例或 Security 构造选项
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
     * @return array<int,mixed>  $all=false 返回首表的行数组；true 返回全部表（含 rows/header）
     */
    public static function tables(string $filePath, bool $all = false, array $options = []): array
    {
        $data = self::read($filePath, array_merge($options, ['images' => false, 'binary' => false]));

        return $all ? $data['tables'] : ($data['tables'][0]['rows'] ?? []);
    }

    /**
     * 静态快捷读取元数据（低内存，不全量解析 DOM）
     *
     * @param  string  $filePath  文件路径
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `images`（bool，默认 false）：是否提取图片清单
     *   - `binary`（bool，默认 false）：是否在图片清单中携带二进制 data 字段
     *   - `save_images`（string|null，默认 null）：图片落盘目录；设置后按 0444 只读保存
     *   - `save_image_name`（callable|null，默认 null）：自定义落盘文件名回调 function($mediaPath,$index,$info):string
     *   - `include_hidden`（bool，默认 false）：是否解析隐藏文本（w:vanish）
     *   - `comments`（bool，默认 false）：是否提取批注（段落 comments 键 + 顶层 comments）
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析嵌入附件（默认安全策略拒绝 embeddings）
     *   - `attachment_binary`（bool，默认 false）：是否在附件清单中返回 binary 字段
     *   - `save_attachments`（string|null，默认 null）：附件落盘目录；设置后按 0444 只读保存
     *   - `max_chars`（int，默认 0）：全文字符上限，0 表示不限；超限抛 LimitExceededException
     *   - `security`（Security|array|null，默认 null）：自定义安全校验器实例或 Security 构造选项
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
     * @return array<string,mixed>
     */
    public static function meta(string $filePath, array $options = []): array
    {
        $import = new self($filePath, self::securityFrom($options));
        try {
            return $import->metaInfo($options);
        } finally {
            $import->close();
        }
    }

    /**
     * 析构时兜底释放 ZipArchive 句柄，避免异常或未显式 close 导致描述符泄漏
     */
    public function __destruct()
    {
        $this->close();
    }

    /**
     * 释放资源
     */
    public function close(): void
    {
        $this->document = null;
        $this->xpath = null;
        if ($this->zip !== null) {
            $this->zip->close();
            $this->zip = null;
        }
        $this->relsCache = [];
        $this->styleNames = [];
        $this->mediaCache = [];
        $this->commentsMap = [];
    }

    /* ------------------------------------------------------------- 读取 */

    /**
     * 读取完整文档
     *
     * @param  array<string,mixed>  $options
     * - images：bool 是否解析图片清单（默认 true）
     * - binary：bool 图片是否附带二进制内容（默认 false，仅元数据）
     * - save_images：string 图片落盘目录（非空时按序保存）
     * - save_image_name：callable(string $part, int $index, array $info):string 落盘命名回调
     * - include_hidden：bool 是否输出隐藏文字（默认 false）
     * - comments：bool 是否提取批注（默认 false；true 时段落带 comments 键、顶层带 comments 汇总）
     * - attachments：bool 是否解析嵌入附件（默认 false；true 时 Security 自动允许 word/embeddings/*，
     *   附加 attachment_binary / save_attachments 可获取二进制或落盘，落盘强制 0444）
     * - max_chars：int 全文字符上限（防失控，默认 0=不限）
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `images`（bool，默认 false）：是否提取图片清单
     *   - `binary`（bool，默认 false）：是否在图片清单中携带二进制 data 字段
     *   - `save_images`（string|null，默认 null）：图片落盘目录；设置后按 0444 只读保存
     *   - `save_image_name`（callable|null，默认 null）：自定义落盘文件名回调 function($mediaPath,$index,$info):string
     *   - `include_hidden`（bool，默认 false）：是否解析隐藏文本（w:vanish）
     *   - `comments`（bool，默认 false）：是否提取批注（段落 comments 键 + 顶层 comments）
     *   - `attachments`（bool，默认 false）：是否 opt-in 解析嵌入附件（默认安全策略拒绝 embeddings）
     *   - `attachment_binary`（bool，默认 false）：是否在附件清单中返回 binary 字段
     *   - `save_attachments`（string|null，默认 null）：附件落盘目录；设置后按 0444 只读保存
     *   - `max_chars`（int，默认 0）：全文字符上限，0 表示不限；超限抛 LimitExceededException
     *   - `security`（Security|array|null，默认 null）：自定义安全校验器实例或 Security 构造选项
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
     * @return array<string,mixed>
     */
    public function parse(array $options = []): array
    {
        // load() 阶段 parseXml 已扫描主文档危险域，先捕获再重置（reset 清空媒体计数与域记录）
        $dangerousFields = $this->security->dangerousFields();
        // 同一实例多次 parse 时重置媒体计数，避免跨次累计误触发 max_images
        $this->security->reset();
        $this->loadStyles();
        $wantImages = (bool) ($options['images'] ?? true);
        $wantBinary = (bool) ($options['binary'] ?? false);
        $saveDir = isset($options['save_images']) && is_string($options['save_images']) && $options['save_images'] !== ''
            ? $options['save_images'] : null;
        $includeHidden = (bool) ($options['include_hidden'] ?? false);
        $wantComments = (bool) ($options['comments'] ?? false);
        $wantAttachments = (bool) ($options['attachments'] ?? false);
        $wantAttachmentBinary = (bool) ($options['attachment_binary'] ?? false);
        $attachmentSaveDir = isset($options['save_attachments']) && is_string($options['save_attachments']) && $options['save_attachments'] !== ''
            ? $options['save_attachments'] : null;
        $this->commentsMap = $wantComments ? $this->parseCommentsPart() : [];
        $maxChars = (int) ($options['max_chars'] ?? 0);

        $body = $this->xpath()->query('/w:document/w:body')->item(0);
        if (! $body instanceof DOMElement) {
            throw new InvalidFormatException('document.xml 缺少 w:body 节点');
        }

        $sections = [];
        $paragraphs = [];
        $tables = [];
        $images = [];
        $hyperlinks = [];
        $bookmarks = [];
        $headings = [];
        $fullText = '';
        $paragraphIndex = 0;

        $imageCounter = 0;
        // 顶层 sdt（结构化文档标签：内容控件/目录容器）展开为内部实际元素后统一处理，
        // 避免 Office 自动生成的 TOC（包在 sdt 内）整块丢失
        $bodyElements = [];
        foreach ($this->childElements($body) as $element) {
            if ($element->localName === 'sdt') {
                $sdtContent = null;
                foreach ($this->childElements($element) as $sdtChild) {
                    if ($sdtChild->localName === 'sdtContent') {
                        $sdtContent = $sdtChild;
                        break;
                    }
                }
                if ($sdtContent !== null) {
                    foreach ($this->childElements($sdtContent) as $inner) {
                        $bodyElements[] = $inner;
                    }
                    continue;
                }
            }
            $bodyElements[] = $element;
        }
        foreach ($bodyElements as $element) {
            $local = $element->localName;
            if ($local === 'p') {
                $paragraph = $this->parseParagraph($element, $paragraphIndex, $includeHidden, $wantImages, $imageCounter);
                if ($paragraph === null) {
                    continue;
                }
                $paragraphImages = $paragraph['__images'] ?? [];
                if ($paragraphImages !== []) {
                    $imageCounter += count($paragraphImages);
                    if ($wantImages) {
                        foreach ($paragraphImages as $image) {
                            $image['anchor'] = ['type' => 'paragraph', 'index' => $paragraphIndex];
                            $images[] = $image;
                        }
                    }
                    unset($paragraph['__images']);
                }
                $sections[] = ['type' => 'paragraph'] + $paragraph;
                $paragraphs[] = $paragraph;
                $text = (string) $paragraph['text'];
                $fullText .= ($fullText === '' ? '' : "\n").$text;
                if ($maxChars > 0 && mb_strlen($fullText) > $maxChars) {
                    throw new LimitExceededException("全文字符数超过上限（{$maxChars}）");
                }
                if (($paragraph['style']['heading_level'] ?? 0) > 0) {
                    $headings[] = ['level' => $paragraph['style']['heading_level'], 'text' => $text];
                }
                foreach ($paragraph['links'] ?? [] as $link) {
                    $hyperlinks[] = $link;
                }
                foreach ($paragraph['bookmark_names'] ?? [] as $name => $id) {
                    $bookmarks[] = ['name' => $name, 'id' => $id];
                }
                unset($paragraph['links'], $paragraph['bookmark_names'], $paragraph['bookmark_ids']);
                $paragraphIndex++;
            } elseif ($local === 'tbl') {
                $table = $this->parseTable($element);
                $sections[] = ['type' => 'table', 'rows' => $table['rows'], 'header' => $table['header']];
                $tables[] = ['rows' => $table['rows'], 'header' => $table['header']];
                if ($wantImages && ($table['images'] ?? []) !== []) {
                    foreach ($table['images'] as $image) {
                        $images[] = $image;
                    }
                    $imageCounter += count($table['images']);
                }
                $text = $this->tablePlainText($table['rows']);
                $fullText .= ($fullText === '' ? '' : "\n").$text;
                if ($maxChars > 0 && mb_strlen($fullText) > $maxChars) {
                    throw new LimitExceededException("全文字符数超过上限（{$maxChars}）");
                }
            } elseif ($local === 'sectPr') {
                continue;
            } else {
                $sections[] = ['type' => $local];
            }
        }

        // 页眉页脚（先解析收集部件内图片/链接，再统一做媒体读取）
        $headers = [];
        $footers = [];
        $partImageRanges = []; // [全局 images 下标区间] => 归属的 headers/footers 条目引用位置
        foreach ($this->headerFooterParts() as $partInfo) {
            $parsed = $this->parseHeaderFooter($partInfo['part'], $wantImages);
            if ($parsed === null) {
                continue;
            }
            $imageOffset = count($images);
            $entry = [
                'part' => $partInfo['part'],
                'type' => $partInfo['type'],
                'text' => $parsed['text'],
                'runs' => $parsed['runs'],
                'images' => $parsed['images'],
                'links' => $parsed['links'],
            ];
            $targetIndex = null;
            if ($partInfo['kind'] === 'header') {
                $headers[] = $entry;
                $targetIndex = count($headers) - 1;
            } else {
                $footers[] = $entry;
                $targetIndex = count($footers) - 1;
            }
            foreach ($parsed['images'] as $image) {
                $images[] = $image;
            }
            if (count($parsed['images']) > 0) {
                $partImageRanges[] = [
                    'list' => $partInfo['kind'] === 'header' ? 'headers' : 'footers',
                    'index' => $targetIndex,
                    'offset' => $imageOffset,
                    'count' => count($parsed['images']),
                ];
            }
            foreach ($parsed['links'] as $link) {
                $hyperlinks[] = $link;
            }
        }

        if ($wantImages) {
            foreach ($images as $imageIndex => &$image) {
                $mediaPath = $image['part'] ?? null;
                if ($mediaPath === null && ($image['relation'] ?? null) !== null) {
                    // 关系按宿主部件解析：rId 在不同部件间可重复（rId1 在页眉是图片、
                    // 在主文档可能是 styles.xml），必须优先查宿主再回退主文档
                    $hostPart = (string) ($image['host_part'] ?? 'word/document.xml');
                    $hostRels = $this->relationships($hostPart);
                    $relation = $hostRels[$image['relation']] ?? null;
                    if ($relation === null && $hostPart === 'word/document.xml') {
                        // 宿主即主文档时等价；其他部件的 rId 不与主文档混用（会撞 styles.xml 等）
                        $relation = $this->relationships('word/document.xml')[$image['relation']] ?? null;
                    }
                    if ($relation !== null && ! $relation['external']) {
                        $image['part'] = $this->resolvePartPath($hostPart, $relation['target']);
                        $mediaPath = $image['part'];
                    }
                }
                if ($mediaPath === null) {
                    continue;
                }
                // 始终标注真实格式：仅读取头部 16 字节按 magic 识别（低开销）
                $image['format'] = $this->probeMediaFormat($mediaPath);
                if ($wantBinary) {
                    $image['binary'] = $this->readMediaSafe($mediaPath);
                }
                if ($saveDir !== null) {
                    $binary = $image['binary'] ?? $this->readMediaSafe($mediaPath);
                    $fileName = null;
                    if (isset($options['save_image_name']) && is_callable($options['save_image_name'])) {
                        // 使用显式下标：相同图片去重后内容可能完全一致，array_search 会命中错误序号且为 O(n²)
                        $fileName = (string) $options['save_image_name']($mediaPath, $imageIndex + 1, $image);
                    }
                    $image['saved_path'] = $this->saveImage($binary, $saveDir, $fileName ?? '', basename($mediaPath));
                    if (! $wantBinary) {
                        unset($binary);
                    }
                }
            }
            unset($image);
            // 回填页眉/页脚条目内的图片（与全局 images 是值拷贝，需同步 enrich 结果）
            foreach ($partImageRanges as $range) {
                for ($offset = 0; $offset < $range['count']; $offset++) {
                    if ($range['list'] === 'headers') {
                        $headers[$range['index']]['images'][$offset] = $images[$range['offset'] + $offset];
                    } else {
                        $footers[$range['index']]['images'][$offset] = $images[$range['offset'] + $offset];
                    }
                }
            }
        }

        $attachments = $wantAttachments ? $this->parseAttachments($wantAttachmentBinary, $attachmentSaveDir) : [];

        $result = [
            'title' => (string) ($this->coreProperties()['title'] ?? ''),
            'generator' => $this->generatorName(),
            'vendor' => $this->detectVendor(),
            'sections' => $sections,
            'text' => $fullText,
            'paragraphs' => $paragraphs,
            'tables' => $tables,
            'images' => $wantImages ? $images : [],
            'attachments' => $attachments,
            'hyperlinks' => $hyperlinks,
            'bookmarks' => $bookmarks,
            'headings' => $headings,
            'page' => $this->parseSectionProperties(),
            'page_sections' => $this->parseAllSections(),
            'headers' => $headers,
            'footers' => $footers,
            'properties' => $this->coreProperties(),
            'stats' => [
                'paragraphs' => count($paragraphs),
                'tables' => count($tables),
                'images' => count($images),
                'attachments' => count($attachments),
                'chars' => mb_strlen($fullText),
                'size' => (int) @filesize($this->filePath),
            ],
        ];
        if ($wantComments && $this->commentsMap !== []) {
            $result['comments'] = $this->commentsMap;
        }
        // 安全报告：reject_dde_fields=false 显式放行时，把命中的危险域指令透出供上层告警
        // （合并 load 阶段与 parse 期间页眉/批注等部件的扫描结果）
        foreach ($this->security->dangerousFields() as $directive => $count) {
            $dangerousFields[$directive] = ($dangerousFields[$directive] ?? 0) + $count;
        }
        if ($dangerousFields !== []) {
            $result['dangerous_fields'] = $dangerousFields;
        }

        return $result;
    }

    /**
     * 只读元数据（低内存：不全量持有段落文本，适合大文档快速预览）
     *
     * @param  array<string,mixed>  $options  ['sections'=>bool 是否返回每节文本摘要]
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
     * @return array<string,mixed>
     */
    public function metaInfo(array $options = []): array
    {
        $this->loadStyles();
        $meta = [
            'generator' => $this->generatorName(),
            'vendor' => $this->detectVendor(),
            'title' => (string) ($this->coreProperties()['title'] ?? ''),
            'properties' => $this->coreProperties(),
            'page' => $this->parseSectionProperties(),
            'counts' => [],
            'parts' => [],
        ];
        $zip = $this->zip;
        if ($zip === null) {
            return $meta;
        }
        $parts = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            $name = (string) ($stat['name'] ?? '');
            if (str_starts_with($name, 'word/media/')) {
                $parts['media'][] = ['part' => $name, 'size' => (int) ($stat['size'] ?? 0)];
            } elseif (preg_match('#^word/(header|footer)\d+\.xml$#', $name) === 1) {
                $parts['hf'][] = $name;
            }
        }
        $parts['media'] = $parts['media'] ?? [];
        $parts['hf'] = $parts['hf'] ?? [];
        $meta['parts'] = $parts;
        // 快速统计：段落/表格/图片/域
        $xml = $this->security->readOrNull($zip, 'word/document.xml') ?? '';
        $meta['counts'] = [
            'paragraphs' => substr_count($xml, '<w:p>') + substr_count($xml, '<w:p '),
            'tables' => substr_count($xml, '<w:tbl>'),
            'drawings' => substr_count($xml, '<w:drawing>'),
            'picts' => substr_count($xml, '<w:pict>'),
            'media' => count($parts['media']),
            'xml_size' => strlen($xml),
        ];
        unset($xml);

        return $meta;
    }

    /* ------------------------------------------------------ 解析：段落 */

    /**
     * 解析段落
     *
     * @param  DOMElement  $paragraph  参数 paragraph
     * @param  int  $index  索引
     * @param  bool  $includeHidden  参数 includeHidden
     * @param  bool  $wantImages  参数 wantImages
     * @param  int  $imageOffset  参数 imageOffset
     * @return array<string,mixed>|null
     */
    private function parseParagraph(DOMElement $paragraph, int $index, bool $includeHidden, bool $wantImages, int $imageOffset): ?array
    {
        $style = $this->parseParagraphStyle($paragraph);
        $runs = [];
        $text = '';
        $links = [];
        $images = [];
        $bookmarkNames = [];
        $fields = [];
        $commentIds = [];

        $hidden = false;

        foreach ($this->childElements($paragraph) as $child) {
            // 批注区间标记（commentRangeStart/End 是段落直挂子节点）
            if ($child->localName === 'commentRangeStart') {
                $commentIds[] = (int) $child->getAttributeNS(self::NS_W, 'id');
                continue;
            }
            $isLink = $child->localName === 'hyperlink';
            if (! $isLink && $child->localName !== 'r') {
                continue;
            }
            $linkRid = $isLink ? $child->getAttributeNS(self::NS_R, 'id') : '';
            $linkAnchor = $isLink ? $child->getAttributeNS(self::NS_W, 'anchor') : '';
            // 段落直挂的 w:r 本身就是 run；w:hyperlink 内才是若干 w:r
            $runNodes = $isLink
                ? array_values(array_filter(iterator_to_array($this->childElements($child)),
                    fn (DOMElement $node) => $node->localName === 'r'))
: [$child];
            foreach ($runNodes as $run) {
                $runStyle = $this->parseRunProperties($run);
                $runHidden = ! empty($runStyle['hidden']);
                $content = '';
                $hasDrawing = false;
                foreach ($this->childElements($run) as $node) {
                    switch ($node->localName) {
                        case 't':
                            $content .= $node->textContent;
                            break;
                        case 'tab':
                            $content .= "\t";
                            break;
                        case 'br':
                            // 分页符（type=page）用 \f、分栏符（type=column）用 \v 与软回车 \n 区分，
                            // 供上层还原换页/换栏语义
                            $breakType = $node->getAttributeNS(self::NS_W, 'type');
                            $content .= match ($breakType) {
                                'page' => "\f",
                                'column' => "\v",
                                default => "\n",
                            };
                            break;
                        case 'noBreakHyphen':
                            $content .= '-';
                            break;
                        case 'instrText':
                            $fields[] = trim($node->textContent);
                            break;
                        case 'drawing':
                            // 文本框（wps:txbx → w:txbxContent）内文字并入段落
                            $textBoxText = $this->extractTextBoxText($node);
                            if ($textBoxText !== '') {
                                $content .= $textBoxText;
                            }
                            $hasDrawing = true;
                            if ($wantImages) {
                                foreach ($this->parseDrawing($node, $index, count($images) + $imageOffset) as $image) {
                                    $images[] = $image;
                                    $content .= "\x00IMG\x00";
                                }
                            } elseif ($textBoxText === '') {
                                $content .= "\x00IMG\x00";
                            }
                            break;
                        case 'commentReference':
                            // run 内批注引用
                            $commentIds[] = (int) $node->getAttributeNS(self::NS_W, 'id');
                            break;
                        case 'pict':
                            $hasDrawing = true;
                            if ($wantImages) {
                                $vmlImage = $this->parseVmlImage($node, $index, count($images) + $imageOffset);
                                if ($vmlImage !== null) {
                                    $images[] = $vmlImage;
                                }
                            }
                            $content .= "\x00IMG\x00";
                            break;
                    }
                }
                if ($content === '' && ! $hasDrawing) {
                    continue;
                }
                if ($runHidden && ! $includeHidden) {
                    $hidden = true;
                }
                $entry = ['text' => $content] + $runStyle;
                if ($isLink) {
                    $entry['link'] = ['rId' => $linkRid, 'anchor' => $linkAnchor];
                }
                $runs[] = $entry;
                if (! $runHidden || $includeHidden) {
                    $text .= $content;
                }
            }
            if ($isLink && ($linkRid !== '' || $linkAnchor !== '')) {
                $linkText = '';
                foreach ($runs as $runEntry) {
                    if (($runEntry['link']['rId'] ?? null) === $linkRid && ($runEntry['link']['anchor'] ?? '') === $linkAnchor) {
                        $linkText .= $runEntry['text'];
                    }
                }
                $url = null;
                if ($linkRid !== '') {
                    // 按当前宿主部件解析（正文 / 页眉 / 页脚各有 _rels）
                    $relation = $this->relationships($this->currentPart)[$linkRid] ?? null;
                    $url = $relation !== null ? $relation['target'] : null;
                }
                $links[] = ['text' => $linkText, 'url' => $url, 'anchor' => $linkAnchor !== '' ? $linkAnchor : null];
            }
        }

        // 书签
        foreach ($paragraph->getElementsByTagNameNS(self::NS_W, 'bookmarkStart') as $bookmarkStart) {
            $name = $bookmarkStart->getAttributeNS(self::NS_W, 'name');
            if ($name !== '') {
                $bookmarkNames[$name] = (int) $bookmarkStart->getAttributeNS(self::NS_W, 'id');
            }
        }
        // 域文本还原：把 fldSimple 内容并入文本
        foreach ($paragraph->getElementsByTagNameNS(self::NS_W, 'fldSimple') as $fld) {
            $fields[] = trim($fld->getAttributeNS(self::NS_W, 'instr') ?? '');
        }

        $result = [
            'text' => str_replace("\x00IMG\x00", '', $text),
            'style' => $style,
            'runs' => $runs,
        ];
        if ($commentIds !== []) {
            // 关联批注内容（commentsMap 在 parse(comments=true) 时填充）
            $paragraphComments = [];
            foreach (array_unique($commentIds) as $commentId) {
                if (isset($this->commentsMap[$commentId])) {
                    $paragraphComments[] = $this->commentsMap[$commentId] + ['id' => $commentId];
                }
            }
            if ($paragraphComments !== []) {
                $result['comments'] = $paragraphComments;
            }
        }
        if ($includeHidden) {
            $result['hidden'] = $hidden;
        }
        if ($links !== []) {
            $result['links'] = $links;
        }
        if ($bookmarkNames !== []) {
            $result['bookmark_names'] = $bookmarkNames;
        }
        if ($fields !== []) {
            $result['fields'] = array_values(array_unique($fields));
        }
        if ($images !== []) {
            $result['__images'] = $images;
        }

        return $result;
    }

    /**
     * 提取 Drawing 中文本框（wps:txbx → w:txbxContent）的文字内容
     *
     * 只取纯文本（段落以 \n 分隔）；形状内图片不重复计入 images 清单
     * （避免锚点语义混乱，主画布图片才是提取目标）。
     *
     * @param  DOMElement  $drawing  参数 drawing
     * @return string 字符串结果
     */
    private function extractTextBoxText(DOMElement $drawing): string
    {
        $texts = [];
        foreach ($this->allDescendants($drawing) as $node) {
            if (! $node instanceof DOMElement || $node->localName !== 'txbxContent') {
                continue;
            }
            $paragraphTexts = [];
            foreach ($this->allDescendants($node) as $inner) {
                if ($inner instanceof DOMElement && $inner->localName === 't') {
                    $paragraphTexts[] = $inner->textContent;
                }
            }
            if ($paragraphTexts !== []) {
                $texts[] = implode('', $paragraphTexts);
            }
        }

        return implode("\n", $texts);
    }

    /**
     * 解析 word/comments.xml → [批注ID => {author,initials,date,text}]
     *
     * 部件缺失或解析失败时返回空数组（批注是可选部件，不影响正文读取）。
     *
     * @return array<int,array{author:string,initials:string,date:string,text:string}>
     */
    private function parseCommentsPart(): array
    {
        if ($this->zip === null) {
            return [];
        }
        $xml = $this->security->readOrNull($this->zip, 'word/comments.xml');
        if ($xml === null) {
            return [];
        }
        $dom = $this->security->parseXml($xml);
        if ($dom === null) {
            return [];
        }
        $result = [];
        foreach ($dom->getElementsByTagNameNS(self::NS_W, 'comment') as $comment) {
            if (! $comment instanceof DOMElement) {
                continue;
            }
            $id = (int) $comment->getAttributeNS(self::NS_W, 'id');
            $paragraphTexts = [];
            foreach ($comment->getElementsByTagNameNS(self::NS_W, 'p') as $paragraph) {
                $line = '';
                foreach ($paragraph->getElementsByTagNameNS(self::NS_W, 't') as $textNode) {
                    $line .= $textNode->textContent;
                }
                $paragraphTexts[] = $line;
            }
            $result[$id] = [
                'author' => $comment->getAttributeNS(self::NS_W, 'author'),
                'initials' => $comment->getAttributeNS(self::NS_W, 'initials'),
                'date' => $comment->getAttributeNS(self::NS_W, 'date'),
                'text' => implode("\n", $paragraphTexts),
            ];
        }
        unset($dom);

        return $result;
    }

    /**
     * 解析段落属性 pPr → 键值样式（与 Export 选项键对齐）
     *
     * @param  DOMElement  $paragraph  参数 paragraph
     * @return array<string,mixed>
     */
    private function parseParagraphStyle(DOMElement $paragraph): array
    {
        $style = [];
        $pPr = null;
        foreach ($this->childElements($paragraph) as $child) {
            if ($child->localName === 'pPr') {
                $pPr = $child;
                break;
            }
        }
        if ($pPr === null) {
            return $style;
        }
        foreach ($this->childElements($pPr) as $node) {
            switch ($node->localName) {
                case 'pStyle':
                    $styleId = $node->getAttributeNS(self::NS_W, 'val');
                    $style['style_id'] = $styleId;
                    $style['style_name'] = $this->styleNames[$styleId] ?? $styleId;
                    if (preg_match('/heading\s*([1-6])/i', $style['style_name'], $matches) === 1) {
                        $style['heading_level'] = (int) $matches[1];
                    }
                    break;
                case 'jc':
                    $style['align'] = $node->getAttributeNS(self::NS_W, 'val');
                    break;
                case 'spacing':
                    $line = $node->getAttributeNS(self::NS_W, 'line');
                    $rule = $node->getAttributeNS(self::NS_W, 'lineRule') ?: 'auto';
                    if ($line !== '') {
                        if ($rule === 'auto') {
                            $style['line_multiple'] = round(((int) $line) / Utils::LINE_AUTO_BASE, 2);
                        } else {
                            $style['line_'.$rule] = Utils::twipsToPoints((float) $line);
                        }
                    }
                    foreach (['before' => 'space_before', 'after' => 'space_after'] as $attr => $key) {
                        $value = $node->getAttributeNS(self::NS_W, $attr);
                        if ($value !== '') {
                            $style[$key] = Utils::twipsToPoints((float) $value);
                        }
                    }
                    break;
                case 'ind':
                    foreach (['left' => 'indent_left', 'start' => 'indent_start', 'right' => 'indent_right', 'firstLine' => 'indent_first', 'hanging' => 'indent_hanging'] as $attr => $key) {
                        $value = $node->getAttributeNS(self::NS_W, $attr);
                        if ($value !== '') {
                            $style[$key] = (int) $value;
                        }
                        $chars = $node->getAttributeNS(self::NS_W, $attr.'Chars');
                        if ($chars !== '') {
                            $style[$key.'_chars'] = (int) $chars / 100;
                        }
                    }
                    break;
                case 'numPr':
                    $numId = 0;
                    $level = 0;
                    foreach ($this->childElements($node) as $numNode) {
                        if ($numNode->localName === 'numId') {
                            $numId = (int) $numNode->getAttributeNS(self::NS_W, 'val');
                        } elseif ($numNode->localName === 'ilvl') {
                            $level = (int) $numNode->getAttributeNS(self::NS_W, 'val');
                        }
                    }
                    if ($numId > 0) {
                        $style['numbering'] = ['num_id' => $numId, 'level' => $level];
                    }
                    break;
                case 'outlineLvl':
                    $style['outline_level'] = (int) $node->getAttributeNS(self::NS_W, 'val');
                    break;
                case 'keepNext':
                    $style['keep_with_next'] = $this->flagValue($node);
                    break;
                case 'keepLines':
                    $style['keep_lines'] = $this->flagValue($node);
                    break;
                case 'pageBreakBefore':
                    $style['page_break_before'] = $this->flagValue($node);
                    break;
                case 'pBdr':
                    $borders = [];
                    foreach ($this->childElements($node) as $border) {
                        $borders[$border->localName] = [
                            'val' => $border->getAttributeNS(self::NS_W, 'val'),
                            'size' => (int) $border->getAttributeNS(self::NS_W, 'sz'),
                            'space' => (int) $border->getAttributeNS(self::NS_W, 'space'),
                            'color' => $border->getAttributeNS(self::NS_W, 'color'),
                        ];
                    }
                    if ($borders !== []) {
                        $style['borders'] = $borders;
                    }
                    break;
                case 'shd':
                    $fill = $node->getAttributeNS(self::NS_W, 'fill');
                    if ($fill !== '' && $fill !== 'auto') {
                        $style['shading'] = ['fill' => strtoupper($fill)];
                    }
                    break;
                case 'tabs':
                    $tabs = [];
                    foreach ($this->childElements($node) as $tab) {
                        if ($tab->localName === 'tab') {
                            $tabs[] = [
                                'position' => (int) $tab->getAttributeNS(self::NS_W, 'pos'),
                                'alignment' => $tab->getAttributeNS(self::NS_W, 'val'),
                                'leader' => $tab->getAttributeNS(self::NS_W, 'leader'),
                            ];
                        }
                    }
                    if ($tabs !== []) {
                        $style['tabs'] = $tabs;
                    }
                    break;
                case 'suppressLineNumbers':
                    $style['suppress_line_numbers'] = $this->flagValue($node);
                    break;
                case 'kinsoku':
                    $style['kinsoku'] = $this->flagValue($node);
                    break;
                case 'wordWrap':
                    $style['word_wrap'] = $this->flagValue($node);
                    break;
                case 'overflowPunct':
                    $style['overflow_punct'] = $this->flagValue($node);
                    break;
                case 'topLinePunct':
                    $style['top_line_punct'] = $this->flagValue($node);
                    break;
                case 'autoSpaceDE':
                    $style['auto_space_de'] = $this->flagValue($node);
                    break;
                case 'autoSpaceDN':
                    $style['auto_space_dn'] = $this->flagValue($node);
                    break;
                case 'bidi':
                    $style['bidi'] = $this->flagValue($node);
                    break;
                case 'adjustRightInd':
                    $style['adjust_right_ind'] = $this->flagValue($node);
                    break;
                case 'snapToGrid':
                    $style['snap_to_grid'] = $this->flagValue($node);
                    break;
                case 'textDirection':
                    $style['text_direction'] = $node->getAttributeNS(self::NS_W, 'val');
                    break;
            }
        }

        return $style;
    }

    /**
     * 解析 run 属性 rPr
     *
     * @param  DOMElement  $run  参数 run
     * @return array<string,mixed>
     */
    private function parseRunProperties(DOMElement $run): array
    {
        $style = [];
        $rPr = null;
        foreach ($this->childElements($run) as $child) {
            if ($child->localName === 'rPr') {
                $rPr = $child;
                break;
            }
        }
        if ($rPr === null) {
            return $style;
        }
        foreach ($this->childElements($rPr) as $node) {
            switch ($node->localName) {
                case 'rFonts':
                    $ascii = $node->getAttributeNS(self::NS_W, 'ascii');
                    $eastAsia = $node->getAttributeNS(self::NS_W, 'eastAsia');
                    if ($ascii !== '') {
                        $style['font_ascii'] = $ascii;
                    }
                    if ($eastAsia !== '') {
                        $style['font_east_asia'] = $eastAsia;
                    }
                    break;
                case 'b':
                case 'bCs':
                    $style['bold'] = $node->localName === 'b' ? $this->flagValue($node) : ($style['bold'] ?? false);
                    break;
                case 'i':
                case 'iCs':
                    $style['italic'] = $node->localName === 'i' ? $this->flagValue($node) : ($style['italic'] ?? false);
                    break;
                case 'strike':
                    $style['strike'] = $this->flagValue($node);
                    break;
                case 'dstrike':
                    $style['double_strike'] = $this->flagValue($node);
                    break;
                case 'caps':
                    $style['caps'] = $this->flagValue($node);
                    break;
                case 'smallCaps':
                    $style['small_caps'] = $this->flagValue($node);
                    break;
                case 'vanish':
                    $style['hidden'] = $this->flagValue($node);
                    break;
                case 'color':
                    $value = $node->getAttributeNS(self::NS_W, 'val');
                    if ($value !== '' && $value !== 'auto') {
                        $style['color'] = strtoupper($value);
                    }
                    break;
                case 'highlight':
                    $value = $node->getAttributeNS(self::NS_W, 'val');
                    if ($value !== '' && $value !== 'none') {
                        $style['highlight'] = $value;
                    }
                    break;
                case 'sz':
                    $style['font_size'] = (int) $node->getAttributeNS(self::NS_W, 'val') / 2;
                    break;
                case 'u':
                    $value = $node->getAttributeNS(self::NS_W, 'val');
                    if ($value !== '' && $value !== 'none') {
                        $style['underline'] = $value;
                    }
                    break;
                case 'vertAlign':
                    $style['vert_align'] = $node->getAttributeNS(self::NS_W, 'val');
                    break;
                case 'rStyle':
                    $style['char_style'] = $node->getAttributeNS(self::NS_W, 'val');
                    break;
                case 'spacing':
                    $style['letter_spacing'] = Utils::twipsToPoints((float) $node->getAttributeNS(self::NS_W, 'val'));
                    break;
                case 'outline':
                    $style['outline'] = $this->flagValue($node);
                    break;
                case 'imprint':
                    $style['imprint'] = $this->flagValue($node);
                    break;
                case 'noProof':
                    $style['no_proof'] = $this->flagValue($node);
                    break;
                case 'snapToGrid':
                    $style['snap_to_grid'] = $this->flagValue($node);
                    break;
                case 'webHidden':
                    $style['web_hidden'] = $this->flagValue($node);
                    break;
                case 'effect':
                    $style['effect'] = $node->getAttributeNS(self::NS_W, 'val');
                    break;
                case 'bdr':
                    $borders = [];
                    foreach ($this->childElements($node) as $border) {
                        $borders[$border->localName] = [
                            'val' => $border->getAttributeNS(self::NS_W, 'val'),
                            'size' => (int) $border->getAttributeNS(self::NS_W, 'sz'),
                            'color' => $border->getAttributeNS(self::NS_W, 'color'),
                        ];
                    }
                    $style['character_borders'] = $borders;
                    break;
                case 'shd':
                    $fill = $node->getAttributeNS(self::NS_W, 'fill');
                    if ($fill !== '' && $fill !== 'auto') {
                        $style['character_shading'] = ['val' => $node->getAttributeNS(self::NS_W, 'val'), 'fill' => strtoupper($fill)];
                    }
                    break;
                case 'fitText':
                    $style['fit_text'] = (int) $node->getAttributeNS(self::NS_W, 'val');
                    break;
                case 'cs':
                    $style['cs'] = $this->flagValue($node);
                    break;
                case 'em':
                    $style['emphasis'] = $node->getAttributeNS(self::NS_W, 'val');
                    break;
                case 'lang':
                    $style['lang'] = [
                        'val' => $node->getAttributeNS(self::NS_W, 'val'),
                        'east_asia' => $node->getAttributeNS(self::NS_W, 'eastAsia'),
                        'bidi' => $node->getAttributeNS(self::NS_W, 'bidi'),
                    ];
                    break;
                case 'eastAsianLayout':
                    $style['east_asian_layout'] = [
                        'combine' => $node->getAttributeNS(self::NS_W, 'combine'),
                        'fit_text' => $node->getAttributeNS(self::NS_W, 'fitText'),
                        'vert' => $node->getAttributeNS(self::NS_W, 'vert'),
                        'vert_combine' => $node->getAttributeNS(self::NS_W, 'vertCombine'),
                    ];
                    break;
            }
        }

        return $style;
    }

    /* ------------------------------------------------------ 解析：表格 */

    /**
     * 解析表格（还原 colspan / rowspan 合并结构）
     *
     * vMerge 采用标准做法：restart 单元格登记为所在列的活动锚点；后续行同列
     * 出现 continue 时不输出单元格、只为锚点 rowspan 加一；普通单元格立即
     * 清除/覆写该列锚点（保证上一段合并序列结束后不会误挂）。
     *
     * @param  DOMElement  $table  参数 table
     * @return array{rows:array<int,array<int,array<string,mixed>>>,header:bool,images:array<int,array<string,mixed>>}
     */
    private function parseTable(DOMElement $table): array
    {
        $header = false;
        $rows = [];
        /** @var array<int,array{0:int,1:int}|null> $anchorsByColumn 网格列 => [行索引, 单元格索引] */
        $anchorsByColumn = [];
        $images = [];

        foreach ($this->childElements($table) as $child) {
            if ($child->localName !== 'tr') {
                continue;
            }
            foreach ($this->childElements($child) as $trPr) {
                if ($trPr->localName !== 'trPr') {
                    continue;
                }
                foreach ($this->childElements($trPr) as $trNode) {
                    if ($trNode->localName === 'tblHeader') {
                        $header = true;
                    }
                }
            }
            $rowIndex = count($rows);
            $rowCells = [];
            $column = 0;
            foreach ($this->childElements($child) as $cellElement) {
                if ($cellElement->localName !== 'tc') {
                    continue;
                }
                $cell = $this->parseTableCell($cellElement, $images, $rowIndex, $column);
                $cell['column'] = $column;
                $colspan = max(1, (int) ($cell['colspan'] ?? 1));
                unset($cell['colspan']);
                $vmerge = $cell['vmerge'] ?? null;
                unset($cell['vmerge']);

                if ($vmerge === 'continue') {
                    $anchor = $anchorsByColumn[$column] ?? null;
                    if ($anchor !== null && $anchor[0] < $rowIndex) {
                        $rows[$anchor[0]][$anchor[1]]['rowspan'] = (int) ($rows[$anchor[0]][$anchor[1]]['rowspan'] ?? 1) + 1;
                    } else {
                        // 异常结构（无有效锚点）：按普通单元格兜底输出保证行数据完整
                        $rowCells[] = $cell;
                        for ($spanColumn = $column; $spanColumn < $column + $colspan; $spanColumn++) {
                            $anchorsByColumn[$spanColumn] = null;
                        }
                    }
                } else {
                    if ($vmerge === 'restart') {
                        $cell['rowspan'] = 1;
                    }
                    if ($colspan > 1) {
                        $cell['colspan'] = $colspan;
                    }
                    $cellIndex = count($rowCells);
                    $rowCells[] = $cell;
                    for ($spanColumn = $column; $spanColumn < $column + $colspan; $spanColumn++) {
                        $anchorsByColumn[$spanColumn] = $vmerge === 'restart' ? [$rowIndex, $cellIndex] : null;
                    }
                }
                $column += $colspan;
            }
            $rows[] = $rowCells;
        }

        return ['rows' => $rows, 'header' => $header, 'images' => $images];
    }

    /**
     * 解析单元格（收集图片到 $images 引用数组）
     *
     * @param  array<string,mixed>  $images  引用收集
     * @param  int  $rowIndex  行索引
     * @param  int  $colIndex  列索引
     * @param  DOMElement  $cell  单元格坐标（如 B2）
     * @return array<string,mixed>
     */
    private function parseTableCell(DOMElement $cell, array &$images = [], int $rowIndex = 0, int $colIndex = 0): array
    {
        $result = [];
        $texts = [];
        foreach ($this->childElements($cell) as $child) {
            if ($child->localName === 'tcPr') {
                $result += $this->parseCellProperties($child);
            } elseif ($child->localName === 'p') {
                $paragraph = $this->parseParagraph($child, 0, false, true, 0);
                if ($paragraph !== null) {
                    $texts[] = (string) $paragraph['text'];
                    foreach ($paragraph['__images'] ?? [] as $image) {
                        $image['anchor'] = ['type' => 'table_cell', 'row' => $rowIndex, 'col' => $colIndex];
                        $images[] = $image;
                    }
                }
            } elseif ($child->localName === 'tbl') {
                $nested = $this->parseTable($child);
                $result['nested_table'] = $nested['rows'];
            }
        }
        $result['text'] = implode("\n", array_map(strval(...), $texts));

        return $result;
    }

    /**
     * 解析单元格属性 tcPr
     *
     * @param  DOMElement  $tcPr  参数 tcPr
     * @return array<string,mixed>
     */
    private function parseCellProperties(DOMElement $tcPr): array
    {
        $result = [];
        foreach ($this->childElements($tcPr) as $node) {
            switch ($node->localName) {
                case 'tcW':
                    $result['width'] = (int) $node->getAttributeNS(self::NS_W, 'w');
                    break;
                case 'gridSpan':
                    $result['colspan'] = (int) $node->getAttributeNS(self::NS_W, 'val');
                    break;
                case 'vMerge':
                    $val = $node->getAttributeNS(self::NS_W, 'val');
                    $result['vmerge'] = $val === 'restart' ? 'restart' : 'continue';
                    $result['rowspan'] = $result['rowspan'] ?? 1;
                    break;
                case 'shd':
                    $fill = $node->getAttributeNS(self::NS_W, 'fill');
                    if ($fill !== '' && $fill !== 'auto') {
                        $result['bg'] = strtoupper($fill);
                    }
                    break;
                case 'vAlign':
                    $result['valign'] = $node->getAttributeNS(self::NS_W, 'val');
                    break;
                case 'tcBorders':
                    $borders = [];
                    foreach ($this->childElements($node) as $border) {
                        $borders[$border->localName] = [
                            'val' => $border->getAttributeNS(self::NS_W, 'val'),
                            'size' => (int) $border->getAttributeNS(self::NS_W, 'sz'),
                            'color' => $border->getAttributeNS(self::NS_W, 'color'),
                        ];
                    }
                    if ($borders !== []) {
                        $result['borders'] = $borders;
                    }
                    break;
            }
        }
        // vMerge restart 的行跨度由后续行统计补齐（尽力还原 rowspan 语义）
        if (($result['vmerge'] ?? '') === 'restart') {
            $result['rowspan'] = 1;
        }

        return $result;
    }

    /* ------------------------------------------------------ 解析：图片 */

    /**
     * 解析 DrawingML 图片（wp:inline / wp:anchor）
     *
     * @param  DOMElement  $drawing  参数 drawing
     * @param  int  $paragraphIndex  参数 paragraphIndex
     * @param  int  $imageIndex  参数 imageIndex
     * @return array<int,array<string,mixed>>
     */
    private function parseDrawing(DOMElement $drawing, int $paragraphIndex, int $imageIndex): array
    {
        $images = [];
        foreach ($this->childElements($drawing) as $anchorElement) {
            $mode = $anchorElement->localName;
            if (! in_array($mode, ['inline', 'anchor'], true)) {
                continue;
            }
            $extent = $anchorElement->getElementsByTagNameNS(self::NS_WP, 'extent')->item(0);
            $docPr = $anchorElement->getElementsByTagNameNS(self::NS_WP, 'docPr')->item(0);
            $blip = null;
            foreach ($this->allDescendants($anchorElement) as $node) {
                if ($node->localName === 'blip') {
                    $blip = $node;
                    break;
                }
            }
            if ($blip === null || ! $blip instanceof DOMElement) {
                continue;
            }
            $embed = $blip->getAttributeNS(self::NS_R, 'embed');
            if ($embed === '') {
                // link 属性为外部链接图片，不落盘只记录
                $link = $blip->getAttributeNS(self::NS_R, 'link');
                $images[] = [
                    'index' => $imageIndex,
                    'part' => null,
                    'relation' => $embed,
                    'external' => $link,
                    'host_part' => $this->currentPart,
                    'name' => $docPr?->getAttribute('name') ?? '',
                    'alt' => $docPr?->getAttribute('descr') ?? '',
                    'width_emu' => $extent instanceof DOMElement ? (int) $extent->getAttribute('cx') : 0,
                    'height_emu' => $extent instanceof DOMElement ? (int) $extent->getAttribute('cy') : 0,
                    'mode' => $mode,
                ];

                continue;
            }
            $images[] = [
                'index' => $imageIndex,
                'part' => null,
                'relation' => $embed,
                'host_part' => $this->currentPart,
                'name' => $docPr instanceof DOMElement ? $docPr->getAttribute('name') : '',
                'alt' => $docPr instanceof DOMElement ? $docPr->getAttribute('descr') : '',
                'width_emu' => $extent instanceof DOMElement ? (int) $extent->getAttribute('cx') : 0,
                'height_emu' => $extent instanceof DOMElement ? (int) $extent->getAttribute('cy') : 0,
                'width_px' => $extent instanceof DOMElement ? (int) round(Utils::emuToPx((int) $extent->getAttribute('cx'))) : 0,
                'height_px' => $extent instanceof DOMElement ? (int) round(Utils::emuToPx((int) $extent->getAttribute('cy'))) : 0,
                'mode' => $mode,
            ];
        }
        unset($paragraphIndex);

        return $images;
    }

    /**
     * 解析旧式 VML 图片（w:pict → v:shape/v:rect → v:imagedata r:id）
     *
     * @param  DOMElement  $pict  参数 pict
     * @param  int  $paragraphIndex  参数 paragraphIndex
     * @param  int  $imageIndex  参数 imageIndex
     * @return array<string,mixed>|null
     */
    private function parseVmlImage(DOMElement $pict, int $paragraphIndex, int $imageIndex): ?array
    {
        $imageData = null;
        foreach ($this->allDescendants($pict) as $node) {
            if ($node->localName === 'imagedata') {
                $imageData = $node;
                break;
            }
        }
        if ($imageData === null) {
            return null;
        }
        $relation = $imageData->getAttributeNS(self::NS_R, 'id');
        if ($relation === '') {
            return null;
        }
        $style = $imageData->getAttribute('style') ?: '';
        [$widthPx, $heightPx] = $this->parseVmlStyleSize($style);
        unset($paragraphIndex);

        return [
            'index' => $imageIndex,
            'part' => null,
            'relation' => $relation,
            'host_part' => $this->currentPart,
            'name' => $imageData->getAttribute('o:title') ?: '',
            'alt' => $imageData->getAttribute('alt') ?? '',
            'width_emu' => Utils::pxToEmu($widthPx),
            'height_emu' => Utils::pxToEmu($heightPx),
            'width_px' => $widthPx,
            'height_px' => $heightPx,
            'mode' => 'vml',
        ];
    }

    /**
     * 解析 VML style 宽高（支持 "width:100pt;height:50pt" / "width:2cm" / px 默认）
     *
     * @param  string  $style  样式配置数组
     * @return array{0:int,1:int}
     */
    private function parseVmlStyleSize(string $style): array
    {
        $width = 0;
        $height = 0;
        if (preg_match('/width:\s*([0-9.]+)(cm|mm|pt|px|in)?/i', $style, $matches) === 1) {
            $width = $this->vmlLengthToPx((float) $matches[1], strtolower($matches[2] ?? 'px'));
        }
        if (preg_match('/height:\s*([0-9.]+)(cm|mm|pt|px|in)?/i', $style, $matches) === 1) {
            $height = $this->vmlLengthToPx((float) $matches[1], strtolower($matches[2] ?? 'px'));
        }
        if ($width <= 0) {
            $width = 100;
        }
        if ($height <= 0) {
            $height = 100;
        }

        return [$width, $height];
    }

    /**
     * VML 长度转像素
     *
     * @param  float  $value  值
     * @param  string  $unit  参数 unit
     * @return int 整数结果（字节数/索引/数量）
     */
    private function vmlLengthToPx(float $value, string $unit): int
    {
        return match ($unit) {
            'pt' => (int) round($value * Utils::DEFAULT_DPI / Utils::POINTS_PER_INCH),
            'cm' => (int) round($value / 2.54 * Utils::DEFAULT_DPI),
            'mm' => (int) round($value / 25.4 * Utils::DEFAULT_DPI),
            'in' => (int) round($value * Utils::DEFAULT_DPI),
            default => (int) round($value),
        };
    }

    /* ------------------------------------------------------ 解析：结构 */

    /**
     * 页眉页脚部件文本（图片/链接按部件关系解析）
     *
     * @param  string  $part  参数 part
     * @param  bool  $wantImages  参数 wantImages；默认 true
     * @return array{text:string,runs:array<int,array<string,mixed>>,images:array<int,array<string,mixed>>,links:array<int,array<string,mixed>>}|null
     */
    private function parseHeaderFooter(string $part, bool $wantImages = true): ?array
    {
        $xml = $this->security->readOrNull($this->zip ?? new ZipArchive, $part);
        if ($xml === null) {
            return null;
        }
        $dom = $this->security->parseXml($xml);
        if ($dom === null) {
            return null;
        }
        $xpath = new DOMXPath($dom);
        $this->registerNamespace($xpath);
        $text = '';
        $runs = [];
        $images = [];
        $links = [];
        $previousPart = $this->currentPart;
        $this->currentPart = $part;
        $paragraphs = $xpath->query('//w:p');
        if ($paragraphs !== false) {
            foreach ($paragraphs as $paragraph) {
                if (! $paragraph instanceof DOMElement) {
                    continue;
                }
                $parsed = $this->parseParagraph($paragraph, 0, false, $wantImages, count($images));
                if ($parsed === null) {
                    continue;
                }
                $text .= $parsed['text'];
                $runs[] = ['text' => $parsed['text'], 'style' => $parsed['style']];
                foreach ($parsed['__images'] ?? [] as $image) {
                    $image['anchor'] = ['type' => str_starts_with($part, 'word/header') ? 'header' : 'footer', 'part' => $part];
                    $images[] = $image;
                }
                foreach ($parsed['links'] ?? [] as $link) {
                    $link['anchor_part'] = $part;
                    $links[] = $link;
                }
            }
        }
        $this->currentPart = $previousPart;
        unset($dom);

        return ['text' => $text, 'runs' => $runs, 'images' => $images, 'links' => $links];
    }

    /**
     * 页眉页脚部件列表（按关系分组；w:type 从各 sectPr 的引用属性反查）
     *
     * @return array<int,array{part:string,kind:string,type:string}>
     */
    private function headerFooterParts(): array
    {
        // rId => 引用类型（default/first/even），来自 sectPr 的 headerReference/footerReference
        $refTypes = [];
        if ($this->xpath !== null) {
            $references = $this->xpath->query('//w:headerReference | //w:footerReference');
            if ($references !== false) {
                foreach ($references as $reference) {
                    if (! $reference instanceof DOMElement) {
                        continue;
                    }
                    $rid = $reference->getAttributeNS(self::NS_R, 'id');
                    if ($rid !== '') {
                        $refTypes[$rid] = $reference->getAttributeNS(self::NS_W, 'type') ?: 'default';
                    }
                }
            }
        }
        $parts = [];
        $rels = $this->relationships('word/document.xml');
        foreach ($rels as $rid => $relation) {
            if (! $relation['external']) {
                $type = substr($relation['type'], (int) strrpos($relation['type'], '/') + 1);
                if (in_array($type, ['header', 'footer'], true)) {
                    $parts[] = [
                        'part' => 'word/'.$relation['target'],
                        'kind' => $type,
                        'type' => $refTypes[$rid] ?? 'default',
                    ];
                }
            }
        }

        return $parts;
    }

    /**
     * 解析 sectPr 页面设置（缺省取 body 末节）
     *
     * @return array<string,mixed>
     */
    private function parseSectionProperties(): array
    {
        if ($this->xpath === null) {
            return $this->parseSectionElement(null);
        }
        $sectPr = $this->xpath->query('//w:sectPr')->item(0);

        return $this->parseSectionElement($sectPr instanceof DOMElement ? $sectPr : null);
    }

    /**
     * 解析全部节（body 末节 + 各段落 pPr/sectPr，按文档顺序）
     *
     * 每节除页面设置外，携带 header_refs / footer_refs（[type => rId]，type 为
     * default/first/even）供上层与 headers/footers 部件对照；节内文字量超出
     * 轻量解析成本时不复制内容（仅结构）。
     *
     * @return array<int,array<string,mixed>>
     */
    private function parseAllSections(): array
    {
        if ($this->xpath === null) {
            return [];
        }
        $nodes = $this->xpath->query('//w:sectPr');
        if ($nodes === false || $nodes->length === 0) {
            return [];
        }
        $sections = [];
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            $parsed = $this->parseSectionElement($node);
            $parsed['header_refs'] = [];
            $parsed['footer_refs'] = [];
            $documentRels = $this->relationships('word/document.xml');
            foreach ($this->childElements($node) as $child) {
                if ($child->localName === 'headerReference' || $child->localName === 'footerReference') {
                    $key = $child->localName === 'headerReference' ? 'header_refs' : 'footer_refs';
                    $rid = $child->getAttributeNS(self::NS_R, 'id');
                    // 引用解析为部件路径，便于与 headers/footers 条目对照
                    $parsed[$key][$child->getAttributeNS(self::NS_W, 'type') ?: 'default']
                        = isset($documentRels[$rid]) ? 'word/'.$documentRels[$rid]['target'] : $rid;
                }
            }
            $sections[] = $parsed;
        }

        return $sections;
    }

    /**
     * 单个 sectPr 元素 → 页面设置数组
     *
     * @param  DOMElement|null  $sectPr
     * @return array<string,mixed>
     */
    private function parseSectionElement(?DOMElement $sectPr): array
    {
        $result = ['size' => 'unknown', 'orientation' => 'portrait', 'margins' => [], 'columns' => 1];
        if ($sectPr === null) {
            return $result;
        }
        foreach ($this->childElements($sectPr) as $node) {
            if ($node->localName === 'pgSz') {
                $width = (int) $node->getAttributeNS(self::NS_W, 'w');
                $height = (int) $node->getAttributeNS(self::NS_W, 'h');
                $result['orientation'] = $node->getAttributeNS(self::NS_W, 'orient') === 'landscape' ? 'landscape' : 'portrait';
                $result['width_twips'] = $width;
                $result['height_twips'] = $height;
                // 按标准纸型表双向反查（横版时宽高互换），未命中视为自定义
                $result['size'] = 'custom';
                foreach (Utils::PAGE_SIZES as $sizeName => [$sizeWidth, $sizeHeight]) {
                    if (($width === $sizeWidth && $height === $sizeHeight)
                        || ($width === $sizeHeight && $height === $sizeWidth)) {
                        $result['size'] = (string) $sizeName;
                        break;
                    }
                }
            } elseif ($node->localName === 'pgMar') {
                foreach (['top', 'right', 'bottom', 'left', 'header', 'footer', 'gutter'] as $attr) {
                    $result['margins'][$attr] = (int) $node->getAttributeNS(self::NS_W, $attr);
                }
            } elseif ($node->localName === 'pgNumType') {
                // 页码起始/格式（w:start 缺省即自动续页码）
                $start = $node->getAttributeNS(self::NS_W, 'start');
                if ($start !== '') {
                    $result['start_page'] = (int) $start;
                }
                $fmt = $node->getAttributeNS(self::NS_W, 'fmt');
                if ($fmt !== '') {
                    $result['number_format'] = $fmt;
                }
            } elseif ($node->localName === 'titlePg') {
                $result['title_page'] = $this->flagValue($node);
            } elseif ($node->localName === 'type') {
                // 分节类型：nextPage（默认）/continuous/evenPage/oddPage
                $result['section_type'] = $node->getAttributeNS(self::NS_W, 'val') ?: 'nextPage';
            } elseif ($node->localName === 'cols') {
                $result['columns'] = max(1, (int) ($node->getAttributeNS(self::NS_W, 'num') ?: 1));
                $space = $node->getAttributeNS(self::NS_W, 'space');
                if ($space !== '') {
                    $result['column_space'] = (int) $space;
                }
            } elseif ($node->localName === 'docGrid') {
                $result['doc_grid'] = [
                    'type' => $node->getAttributeNS(self::NS_W, 'type') ?: 'default',
                    'line_pitch' => (int) $node->getAttributeNS(self::NS_W, 'linePitch'),
                ];
            }
        }

        return $result;
    }

    /**
     * 按 OPC 规范把部件关系 Target 解析为包内路径
     *
     * Target 以 / 开头为包根绝对路径；否则相对宿主部件所在目录，
     * 支持 ../ 回退（页眉部件的媒体多为同目录相对路径）。
     *
     * @param  string  $hostPart  参数 hostPart
     * @param  string  $target  目标文件路径
     * @return string 字符串结果
     */
    private function resolvePartPath(string $hostPart, string $target): string
    {
        if ($target === '') {
            return $hostPart;
        }
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }
        $segments = explode('/', dirname($hostPart).'/'.$target);
        $resolved = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($resolved);
                continue;
            }
            $resolved[] = $segment;
        }

        return implode('/', $resolved);
    }

    /**
     * 表格纯文本（行以 \n，列以 \t）
     *
     * @param  array<int,array<int,array<string,mixed>>>  $rows
     * @return string 字符串结果
     */
    private function tablePlainText(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($row as $cell) {
                $cells[] = str_replace(["\n", "\t"], ' ', (string) ($cell['text'] ?? ''));
            }
            $lines[] = implode("\t", $cells);
        }

        return implode("\n", $lines);
    }

    /* ------------------------------------------------------ 基础设施 */

    /**
     * 加载包
     */
    private function load(): void
    {
        try {
            $this->zip = $this->security->open($this->filePath);
            $xml = $this->security->read($this->zip, 'word/document.xml');
            $dom = $this->security->parseXml($xml);
            unset($xml);
            if ($dom === null) {
                throw new InvalidFormatException('document.xml 解析失败');
            }
            $this->document = $dom;
            $xpath = new DOMXPath($dom);
            $this->registerNamespace($xpath);
            $this->xpath = $xpath;
        } catch (Throwable $exception) {
            $this->close();
            throw $exception;
        }
    }

    /**
     * 获取主文档 XPath（惰性加载，close 后调用会自动重载）
     *
     * @return DOMXPath DOMXPath 类型结果
     */
    private function xpath(): DOMXPath
    {
        if ($this->xpath === null) {
            $this->load();
        }

        return $this->xpath;
    }

    /**
     * 注册常用命名空间前缀
     *
     * @param  DOMXPath  $xpath  参数 xpath
     */
    private function registerNamespace(DOMXPath $xpath): void
    {
        $xpath->registerNamespace('w', self::NS_W);
        $xpath->registerNamespace('r', self::NS_R);
        $xpath->registerNamespace('wp', self::NS_WP);
        $xpath->registerNamespace('a', self::NS_A);
        $xpath->registerNamespace('v', self::NS_V);
    }

    /**
     * 解析并缓存某部件的关系表
     *
     * @param  string  $partPath  参数 partPath
     * @return array<string,array{target:string,external:bool}>
     */
    private function relationships(string $partPath): array
    {
        if (isset($this->relsCache[$partPath])) {
            return $this->relsCache[$partPath];
        }
        if ($this->zip === null) {
            return $this->relsCache[$partPath] = [];
        }
        $directory = dirname($partPath);
        $base = basename($partPath);
        $relPath = ($directory === '.' ? '' : $directory.'/').'_rels/'.$base.'.rels';
        $xml = $this->security->readOrNull($this->zip, $relPath);
        $rels = [];
        if ($xml !== null) {
            $dom = $this->security->parseXml($xml);
            if ($dom !== null) {
                $xpath = new DOMXPath($dom);
                // rels 部件使用 package 默认命名空间，必须注册前缀后才能 XPath 命中
                $xpath->registerNamespace('relp', 'http://schemas.openxmlformats.org/package/2006/relationships');
                $nodes = $xpath->query('/relp:Relationships/relp:Relationship');
                if ($nodes !== false) {
                    foreach ($nodes as $node) {
                        if ($node instanceof DOMElement) {
                            $rels[$node->getAttribute('Id')] = [
                                'target' => $node->getAttribute('Target'),
                                'external' => $node->getAttribute('TargetMode') === 'External',
                                'type' => $node->getAttribute('Type'),
                            ];
                        }
                    }
                }
                unset($dom);
            }
        }
        unset($xml);

        return $this->relsCache[$partPath] = $rels;
    }

    /**
     * 加载样式表 styleId => 名称（用于 heading 级别识别）
     */
    private function loadStyles(): void
    {
        if ($this->styleNames !== [] || $this->zip === null) {
            return;
        }
        $xml = $this->security->readOrNull($this->zip, 'word/styles.xml');
        if ($xml === null) {
            return;
        }
        $dom = $this->security->parseXml($xml);
        unset($xml);
        if ($dom === null) {
            return;
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', self::NS_W);
        $nodes = $xpath->query('//w:style');
        if ($nodes !== false) {
            foreach ($nodes as $node) {
                if ($node instanceof DOMElement) {
                    $styleId = $node->getAttributeNS(self::NS_W, 'styleId');
                    $nameNode = $node->getElementsByTagNameNS(self::NS_W, 'name')->item(0);
                    if ($styleId !== '' && $nameNode !== null) {
                        $this->styleNames[$styleId] = $nameNode->getAttributeNS(self::NS_W, 'val');
                    }
                }
            }
        }
        unset($dom);
    }

    /**
     * 读取 core.xml 属性
     *
     * @return array<string,string>
     */
    private function coreProperties(): array
    {
        if ($this->zip === null) {
            return [];
        }
        $cached = $this->relsCache['__core__'] ?? null;
        if (is_array($cached)) {
            return array_map(strval(...), $cached);
        }
        $xml = $this->security->readOrNull($this->zip, 'docProps/core.xml');
        if ($xml === null) {
            return $this->relsCache['__core__'] = [];
        }
        $dom = $this->security->parseXml($xml);
        unset($xml);
        if ($dom === null) {
            return $this->relsCache['__core__'] = [];
        }
        $properties = [];
        $map = [
            'title' => 'http://purl.org/dc/elements/1.1/',
            'subject' => 'http://purl.org/dc/elements/1.1/',
            'creator' => 'http://purl.org/dc/elements/1.1/',
            'keywords' => 'http://schemas.openxmlformats.org/package/2006/metadata/core-properties',
            'description' => 'http://purl.org/dc/elements/1.1/',
            'lastModifiedBy' => 'http://schemas.openxmlformats.org/package/2006/metadata/core-properties',
            'category' => 'http://schemas.openxmlformats.org/package/2006/metadata/core-properties',
            'created' => 'http://purl.org/dc/terms/',
            'modified' => 'http://purl.org/dc/terms/',
        ];
        foreach ($map as $name => $namespace) {
            $nodes = $dom->getElementsByTagNameNS($namespace, $name);
            if ($nodes->length > 0) {
                $properties[$name] = trim($nodes->item(0)->textContent);
            }
        }
        unset($dom);

        return $this->relsCache['__core__'] = $properties;
    }

    /**
     * app.xml 的 Application 标记
     *
     * @return string 字符串结果
     */
    private function generatorName(): string
    {
        if ($this->zip === null) {
            return '';
        }
        $cached = $this->relsCache['__app__'] ?? null;
        if (is_string($cached)) {
            return $cached;
        }
        $xml = $this->security->readOrNull($this->zip, 'docProps/app.xml');
        if ($xml === null) {
            return $this->relsCache['__app__'] = '';
        }
        $dom = $this->security->parseXml($xml);
        unset($xml);
        if ($dom === null) {
            return $this->relsCache['__app__'] = '';
        }
        $application = $dom->getElementsByTagName('Application')->item(0)?->textContent ?? '';
        unset($dom);

        return $this->relsCache['__app__'] = trim($application);
    }

    /**
     * 识别文档生成厂商：wps / office / unknown
     *
     * @return string 字符串结果
     */
    private function detectVendor(): string
    {
        $generator = strtolower($this->generatorName());
        if ($generator === '') {
            return 'unknown';
        }
        if (str_contains($generator, 'wps')) {
            return 'wps';
        }
        if (str_contains($generator, 'microsoft') || str_contains($generator, 'office') || str_contains($generator, 'word')) {
            return 'office';
        }

        return 'unknown';
    }

    /**
     * 安全读取媒体二进制（magic 校验 + 大小上限 + 按路径缓存去重）
     *
     * 同一媒体被多处引用（正文 + 页眉复用同图）时复用缓存，避免重复解压放大内存峰值。
     *
     * @param  string  $mediaPath  包内媒体路径
     * @return string 字符串结果
     */
    private function readMediaSafe(string $mediaPath): string
    {
        if (isset($this->mediaCache[$mediaPath])) {
            return $this->mediaCache[$mediaPath];
        }
        $stat = $this->zip?->statName($mediaPath);
        if (! is_array($stat)) {
            return '';
        }
        if ((int) ($stat['size'] ?? 0) > $this->security->imageSizeLimit()) {
            throw new LimitExceededException("媒体超过图片上限：{$mediaPath}");
        }
        $binary = $this->zip?->getFromName($mediaPath);
        if ($binary === false) {
            return '';
        }
        // 复用 Security 的 magic 白名单校验（非法格式抛异常）
        try {
            $this->security->validateImage($binary, $mediaPath);
        } catch (SecurityViolationException $exception) {
            // 图片损坏时保留占位但不中断读取
            throw new InvalidFormatException($exception->getMessage(), 0, $exception);
        }
        $this->mediaCache[$mediaPath] = $binary;

        return $binary;
    }

    /**
     * 探测媒体真实格式（低开销：流式只读头部 16 字节按 magic 识别）
     *
     * @param  string  $mediaPath  包内媒体路径
     * @return string png/jpg/gif/bmp/webp/unknown
     */
    private function probeMediaFormat(string $mediaPath): string
    {
        if ($this->zip === null) {
            return 'unknown';
        }
        $stream = $this->zip->getStream($mediaPath);
        if ($stream === false) {
            return 'unknown';
        }
        $header = (string) fread($stream, 16);
        fclose($stream);
        $guessed = $this->guessExtension($header);

        return $guessed === 'bin' ? 'unknown' : $guessed;
    }

    /**
     * 落盘图片
     *
     * @param  string  $binary  二进制
     * @param  string  $directory  目录
     * @param  string  $customName  自定义名（空则按部件名）
     * @param  string  $fallbackName  回退名
     * @return string 字符串结果
     */
    private function saveImage(string $binary, string $directory, string $customName, string $fallbackName): string
    {
        $fileName = $customName !== '' ? $customName : $fallbackName;
        if (! str_contains($fileName, '.')) {
            $extension = $this->guessExtension($binary);
            $fileName .= '.'.$extension;
        }
        $path = $this->security->buildSavePath($directory, $fileName);
        try {
            FileGuard::writeReadOnly($path, $binary);
        } catch (\RuntimeException $exception) {
            throw new WriteException($exception->getMessage(), 0, $exception);
        }

        return $path;
    }

    /**
     * 按 magic 猜扩展名（仅用于命名回退）
     *
     * @param  string  $binary  二进制内容
     * @return string 字符串结果
     */
    private function guessExtension(string $binary): string
    {
        if (str_starts_with($binary, "\x89PNG")) {
            return 'png';
        }
        if (str_starts_with($binary, "\xFF\xD8\xFF")) {
            return 'jpg';
        }
        if (str_starts_with($binary, 'GIF8')) {
            return 'gif';
        }
        if (str_starts_with($binary, 'BM')) {
            return 'bmp';
        }
        if (str_starts_with($binary, 'RIFF') && substr($binary, 8, 4) === 'WEBP') {
            return 'webp';
        }

        return 'bin';
    }

    /**
     * 仅返回子元素节点（跳过文本/注释）
     *
     * @param  DOMNode  $node  DOMNode 实例
     * @return iterable<DOMElement>
     */
    private function childElements(DOMNode $node): iterable
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                yield $child;
            }
        }
    }

    /**
     * 后代元素（排除自身）
     *
     * @param  DOMElement  $node  DOMNode 实例
     * @return iterable<DOMElement>
     */
    private function allDescendants(DOMElement $node): iterable
    {
        yield from $this->walk($node);
    }

    /**
     * 深度优先遍历后代元素
     *
     * @param  DOMElement  $root  参数 root
     * @return iterable<DOMElement>
     */
    private function walk(DOMElement $root): iterable
    {
        foreach ($this->childElements($root) as $child) {
            yield $child;
            yield from $this->walk($child);
        }
    }

    /**
     * 布尔属性取值（w:val="0|false|none" 为假，缺省为真）
     *
     * @param  DOMElement  $node  DOMNode 实例
     * @return bool 成功返回 true，失败返回 false
     */
    private function flagValue(DOMElement $node): bool
    {
        $val = strtolower($node->getAttributeNS(self::NS_W, 'val'));

        return ! in_array($val, ['0', 'false', 'none', 'off'], true);
    }

    /**
     * 解析嵌入附件（word/embeddings/* + o:OLEObject 关系链）
     *
     * 默认不启用（Security 会拒绝嵌入对象）；仅当 options['attachments'] = true 时调用，
     * 附件只按白名单做只读元数据/二进制提取，绝不执行或按脚本解释。
     *
     * @param  bool  $wantBinary  参数 wantBinary
     * @param  ?string  $saveDir  参数 saveDir
     * @return list<array<string,mixed>>
     */
    private function parseAttachments(bool $wantBinary, ?string $saveDir): array
    {
        $xpath = $this->xpath();
        $nodes = $xpath->query('//*[local-name()="OLEObject"]');
        if ($nodes === false || $nodes->length === 0) {
            return [];
        }
        $rels = $this->relationships('word/document.xml');
        $attachments = [];
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            $rid = $node->getAttributeNS(self::NS_RELTYPE, 'id');
            if ($rid === '') {
                $rid = $node->getAttribute('r:id');
            }
            $relation = $rels[$rid] ?? null;
            if ($relation === null || $relation['external']) {
                continue;
            }
            $part = $this->resolvePartPath('word/document.xml', $relation['target']);
            if (preg_match('#(^|/)word/embeddings/#i', $part) !== 1) {
                continue;
            }
            $name = basename($part);
            $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
            // 仅暴露安全白名单附件：脚本/可执行载体即使嵌入也不输出
            if (! in_array($extension, ['bin', 'pdf', 'txt', 'md', 'csv', 'json', 'xml', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
                continue;
            }
            $title = $this->findIconTitle($node);
            if ($title !== '') {
                $name = $title;
            }
            $binary = $this->readAttachmentBinary($part);
            $info = [
                'index' => count($attachments) + 1,
                'name' => $name,
                'part' => $part,
                'prog_id' => $node->getAttribute('ProgID') ?: 'Package',
                'shape_id' => $node->getAttribute('ShapeID'),
                'object_id' => $node->getAttribute('ObjectID'),
                'draw_aspect' => $node->getAttribute('DrawAspect') ?: 'Icon',
                'extension' => $extension,
                'size' => strlen($binary),
            ];
            if ($wantBinary) {
                $info['binary'] = $binary;
            }
            if ($saveDir !== null) {
                $info['saved_path'] = $this->saveImage($binary, $saveDir, $name, basename($part));
            }
            unset($binary);
            $attachments[] = $info;
        }

        return $attachments;
    }

    /**
     * 读取嵌入附件原始二进制（不走图片 magic 校验，但有独立 20MB 上限与空内容保护）
     *
     * @param  string  $part  参数 part
     * @return string 字符串结果
     */
    private function readAttachmentBinary(string $part): string
    {
        if ($this->zip === null) {
            return '';
        }
        $stat = $this->zip->statName($part);
        if (! is_array($stat) || (int) ($stat['size'] ?? 0) > 20971520) {
            throw new LimitExceededException("嵌入附件超过 20MB 上限或不存在：{$part}");
        }
        $binary = $this->zip->getFromName($part);

        return $binary === false ? '' : $binary;
    }

    /**
     * 从同一 w:object 的 v:imagedata/@o:title 中提取附件显示名
     *
     * @param  DOMElement  $oleObject  参数 oleObject
     * @return string 字符串结果
     */
    private function findIconTitle(DOMElement $oleObject): string
    {
        $parent = $oleObject->parentNode;
        if (! $parent instanceof DOMElement) {
            return '';
        }
        foreach ($this->childElements($parent) as $sibling) {
            if ($sibling->localName !== 'shape') {
                continue;
            }
            foreach ($this->allDescendants($sibling) as $descendant) {
                if ($descendant->localName === 'imagedata') {
                    return $descendant->getAttribute('o:title');
                }
            }
        }

        return '';
    }
}
