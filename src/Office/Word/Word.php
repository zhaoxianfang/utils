<?php

/**
 * ============================================================================
 * Word / WPS / Office 文档统一门面
 * ============================================================================
 *
 * 一行式入口，屏蔽 Import / Export / Response 的细节：
 * - Word::read() / text() / tables() / meta() / images()：读取（.docx / .docm）
 * - Word::write() / binary() / download() / response()：写入
 * - Word::builder() / reader() / official()：链式构建器、导入器与公文模板生成器
 *
 * 同一份规范 OOXML 输出可被 Microsoft Office Word 与 WPS 文字双端打开；
 * 读取侧自动识别文档厂商（docProps/app.xml 的 Application 字段）。
 *
 * 纯 PHP 实现，不依赖任何框架或第三方扩展包（写出仅需内置 dom / mbstring，零临时文件）。
 * 兼容 PHP 8.2 ~ 8.6，可直接用于 Laravel、ThinkPHP、Symfony、Yii 或原生项目。
 *
 * @package     zxf\Utils\Office\Word
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word;

use zxf\Utils\Office\Detector;

/**
 * 文档操作统一门面
 */
final class Word
{
    public const VERSION = '1.5.1';

    /* -------------------------------------------------------- 读取 */

    /**
     * 一行式读取文档（结构化全量结果，见 Import::parse()）
     *
     * @param  string  $filePath  .docx / .docm 文件路径
     * @param  array<string,mixed>  $options  读取选项（images/binary/save_images/include_hidden/comments 等），
     *         并支持安全贯通键：reject_macros（默认 true，含宏的 .docm 需显式传 false 才可读）、
     *         reject_embedded、max_entries 等（见 Security）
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
        return Import::read($filePath, $options);
    }

    /**
     * 一行式提取全文纯文本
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
        return Import::text($filePath, $options);
    }

    /**
     * 一行式提取表格数据
     *
     * @param  bool  $all  false 返回首表的行数组；true 返回全部表格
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
     * @return array<int,mixed>
     */
    public static function tables(string $filePath, bool $all = false, array $options = []): array
    {
        return Import::tables($filePath, $all, $options);
    }

    /**
     * 一行式读取元数据（低内存：标题/生成器/厂商/页数设置/统计）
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
        return Import::meta($filePath, $options);
    }

    /**
     * 一行式提取图片清单（可选二进制或落盘目录）
     *
     * @param  string  $filePath  文档路径
     * @param  string|null  $saveDirectory  落盘目录；null 时仅在 wantBinary 下携带二进制
     * @param  bool  $wantBinary  是否随结果返回 binary 字段
     * @return array<int,array<string,mixed>>
     */
    public static function images(string $filePath, ?string $saveDirectory = null, bool $wantBinary = false): array
    {
        $options = ['images' => true, 'binary' => $wantBinary];
        if ($saveDirectory !== null) {
            $options['save_images'] = $saveDirectory;
        }
        $data = Import::read($filePath, $options);

        return $data['images'];
    }

    /* -------------------------------------------------------- 写入 */

    /**
     * 块数组一步写出 .docx 文件
     *
     * @param  string  $filePath  目标路径（无扩展名自动补 .docx；非 docx/docm 扩展名安全改写为原名 + .docx）
     * @param  array<int,array<string,mixed>>  $blocks  内容块（heading/paragraph/image/table/list/section_break/comment…）
     * @param  array<string,mixed>  $options  page（含 start_page）/properties/base_style/
     *         header/footer 及 *_first/*_even 变体/limits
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
     * @return string 实际写入的文件路径（可能与传入不同，以返回值为准）
     */
    public static function write(string $filePath, array $blocks, array $options = []): string
    {
        $export = new Export();
        Export::applyOptions($export, $options);
        foreach ($blocks as $block) {
            $export->addBlock($block);
        }
        $export->save($filePath);

        return $export->savedPath() ?? $filePath;
    }

    /**
     * 块数组构建 docx 二进制（不写盘）
     *
     * @param  array<int,array<string,mixed>>  $blocks
     * @param  array<string,mixed>  $options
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
     * @return string 字符串结果
     */
    public static function binary(array $blocks, array $options = []): string
    {
        return Export::binaryFromArray($blocks, $options);
    }

    /**
     * 构建下载响应对象（attachment），交由调用方/框架发送；纯内存生成，零服务器临时文件
     *
     * 与 Excel::download() 语义一致：本方法不主动 send，避免在 Laravel 等
     * 框架内被二次发送导致内容重复。若在原生 PHP 或 CLI 环境需要立即输出，
     * 请对返回对象调用 send()，或改用 Export::download()（链式，自带发送）。
     *
     * @param  array<int,array<string,mixed>>  $blocks
     * @param  array<string,mixed>  $options
     * @param  string  $fileName  文件名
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
     * @return object 对象实例
     */
    public static function download(string $fileName, array $blocks, array $options = []): object
    {
        return Response::make(self::binary($blocks, $options), $fileName, Export::MIME_DOCX, 'attachment');
    }

    /**
     * 构建下载响应对象（自动适配 Laravel / ThinkPHP / 原生 PHP）
     *
     * @param  array<int,array<string,mixed>>  $blocks
     * @param  array<string,mixed>  $options
     * @param  string  $fileName  文件名
     * @param  bool  $inline  是否内联预览；默认 false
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
     * @return object 对象实例
     */
    public static function response(string $fileName, array $blocks, array $options = [], bool $inline = false): object
    {
        return Response::make(self::binary($blocks, $options), $fileName, Export::MIME_DOCX, $inline ? 'inline' : 'attachment');
    }

    /* -------------------------------------------------------- 高级对象 */

    /**
     * 获取链式导出构建器
     *
     * @return Export Export 类型结果
     */
    public static function builder(): Export
    {
        return new Export();
    }

    /**
     * 获取公文/表单模板高层生成器（红头文件、通知书、汇报表、内容填空模板等）
     *
     * @param  array<string,mixed>  $config  页面/页码/水印/属性等全局配置
     * @return OfficialDocument OfficialDocument 类型结果
     */
    public static function official(array $config = []): OfficialDocument
    {
        return new OfficialDocument($config);
    }

    /**
     * 获取商业模板高层生成器（合同、报价单、发票、订单、简历、证书等）
     *
     * @param  array<string,mixed>  $config  页面/页码/水印/属性等全局配置
     * @return BusinessDocument BusinessDocument 类型结果
     */
    public static function business(array $config = []): BusinessDocument
    {
        return new BusinessDocument($config);
    }

    /**
     * 获取导入器实例（可复用同一打开的包做多次查询）
     *
     * @param  string  $filePath  文件路径
     * @param  ?Security  $security  安全校验器实例；默认 null
     * @return Import Import 类型结果
     */
    public static function reader(string $filePath, ?Security $security = null): Import
    {
        return new Import($filePath, $security);
    }

    /* -------------------------------------------------------- 工具 */

    /**
     * 快速判断文件是否 docx/docm 包（结构级检测，委托 Detector，防扩展名与 PK 头伪造）
     *
     * 判定依据（零解压，仅文件头 + ZIP 中央目录）：
     * - ZIP magic（PK\x03\x04）为硬前提；
     * - 中央目录存在规范位置的 word/document.xml 主部件；
     * - 含 vbaProject.bin（.docm 宏）时默认返回 false，与 Security 默认拒宏策略一致，
     *   传 $allowMacros = true 时放行（仅表示"结构上是文档"，读取仍受 reject_macros 约束）。
     *
     * @param  string  $filePath  待判定文件路径
     * @param  bool  $allowMacros  是否把宏文档（docm）也视为可读
     * @return bool 成功返回 true，失败返回 false
     *
     * @example Word::canRead('/tmp/memo.docx') → true
     * @example Word::canRead('/tmp/sheet.docx') → false（扩展名是 docx 但内部是 xl/workbook.xml）
     * @scenario 上传入口预筛、批量转换前过滤非法附件
     */
    public static function canRead(string $filePath, bool $allowMacros = false): bool
    {
        return in_array(Detector::detect($filePath)['kind'], $allowMacros ? ['docx', 'docm'] : ['docx'], true);
    }

    /**
     * 判断文件是否为「文档」（WordprocessingML 包：docx；docm 宏文档需显式放行）
     *
     * 与 canRead 语义一致，命名上与 Excel::isExcel 配对，供业务代码以
     * 「是不是文档？」的自然意图直接调用；基于内容结构判定，不信任扩展名。
     *
     * @param  string  $filePath  待判定文件路径
     * @param  bool  $allowMacros  是否把宏文档（docm）计入
     * @return bool 成功返回 true，失败返回 false
     *
     * @example Word::isWord('/tmp/upload.bin') → true（无扩展名，结构是 WordprocessingML）
     */
    public static function isWord(string $filePath, bool $allowMacros = false): bool
    {
        return self::canRead($filePath, $allowMacros);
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
     *   - `reject_dde_fields`（bool，默认 true）：是否拒绝 DDE/DDEAUTO/INCLUDETEXT/IMPORT/FILTERXML 危险域指令
     *
     * @return array{kind:string,components:array<int,string>,size:int|null,extension:string,obfuscated:bool,encrypted:bool,dangerous:bool}
     *
     * @example Word::inspect('/tmp/mystery') → ['kind' => 'docm', 'components' => [...], …]
     */
    public static function inspect(string $filePath, array $options = []): array
    {
        return Detector::detect($filePath, $options);
    }

    /**
     * 识别文档厂商：'office' | 'wps' | 'unknown'（读取失败返回 unknown，低内存）
     *
     * @param  string  $filePath  文件路径
     * @return string 字符串结果
     */
    public static function vendor(string $filePath): string
    {
        try {
            return (string) Import::meta($filePath)['vendor'];
        } catch (\Throwable) {
            return 'unknown';
        }
    }
}
