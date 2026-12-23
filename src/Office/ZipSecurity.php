<?php

/**
 * ============================================================================
 * Office 共享压缩包安全校验基类（Word / Excel 共用）
 * ============================================================================
 *
 * 把 Word\Security 与 Excel\Security 中完全一致的 ZIP 炸弹防护、条目遍历、
 * 大小限流、XXE 拦截、图片 magic 白名单与落盘文件名清洗合并到一处；
 * Word / Excel 子类只保留各自的主部件校验、危险域指令与危险公式逻辑。
 *
 * @package     zxf\Utils\Office
 */

declare(strict_types=1);

namespace zxf\Utils\Office;

use DOMDocument;
use InvalidArgumentException;
use Throwable;
use ZipArchive;

/**
 * OOXML 压缩包安全校验基类
 */
abstract class ZipSecurity
{
    /** @var int 源文件默认上限 100MB */
    public const DEFAULT_MAX_SOURCE_SIZE = 104857600;

    /** @var int 解压后总量默认上限 500MB */
    public const DEFAULT_MAX_UNCOMPRESSED_SIZE = 524288000;

    /** @var int 单条目默认压缩比上限 200:1 */
    public const DEFAULT_MAX_COMPRESSION_RATIO = 200;

    /** @var int 默认最大条目数 */
    public const DEFAULT_MAX_ENTRIES = 10000;

    /** @var int 单个 XML 默认上限 50MB */
    public const DEFAULT_MAX_XML_SIZE = 52428800;

    /** @var int 单张图片默认上限 20MB */
    public const DEFAULT_MAX_IMAGE_SIZE = 20971520;

    /** @var int 默认最大图片数量 */
    public const DEFAULT_MAX_IMAGES = 500;

    /** @var int 压缩比检查的最小解压体积：小于此值不构成内存威胁 */
    public const RATIO_CHECK_MIN_SIZE = 1048576;

    /** @var array<int,string> 落盘文件名禁止的脚本/可执行扩展名（纵深防御） */
    protected const DANGEROUS_EXTENSIONS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8',
        'exe', 'dll', 'so', 'dylib', 'js', 'jse', 'vbs', 'vbe', 'ps1',
        'sh', 'bash', 'bat', 'cmd', 'jsp', 'jspx', 'asp', 'aspx', 'py',
        'rb', 'pl', 'cgi', 'htaccess', 'svg', 'html', 'htm', 'xhtml',
        'jar', 'class',
    ];

    /** @var int 源文件大小上限 */
    protected int $maxSourceSize;

    /** @var int 解压后总大小上限 */
    protected int $maxUncompressedSize;

    /** @var int 单条目压缩比上限 */
    protected int $maxCompressionRatio;

    /** @var int 最大条目数 */
    protected int $maxEntries;

    /** @var int 单个 XML 上限 */
    protected int $maxXmlSize;

    /** @var int 单张图片上限 */
    protected int $maxImageSize;

    /** @var int 最大图片数量 */
    protected int $maxImages;

    /** @var bool 是否拒绝宏 */
    protected bool $rejectMacros;

    /** @var bool 是否拒绝嵌入对象 */
    protected bool $rejectEmbedded;

    /** @var array<string,int> 本次读取的图片计数（按包内路径） */
    protected array $imageReadCount = [];

    /**
     * 通用安全选项初始化；子类构造时先调用本方法
     *
     * 支持选项：max_source_size、max_uncompressed_size、max_compression_ratio、
     * max_entries、max_xml_size、max_image_size、max_images、reject_macros、
     * reject_embedded（各子类另有专属选项）
     *
     * @param  array<string,mixed>  $options  安全限制配置
     */
    public function __construct(array $options = [])
    {
        $this->maxSourceSize = max(1, (int) ($options['max_source_size'] ?? self::DEFAULT_MAX_SOURCE_SIZE));
        $this->maxUncompressedSize = max(1, (int) ($options['max_uncompressed_size'] ?? self::DEFAULT_MAX_UNCOMPRESSED_SIZE));
        $this->maxCompressionRatio = max(1, (int) ($options['max_compression_ratio'] ?? self::DEFAULT_MAX_COMPRESSION_RATIO));
        $this->maxEntries = max(1, (int) ($options['max_entries'] ?? self::DEFAULT_MAX_ENTRIES));
        $this->maxXmlSize = max(1, (int) ($options['max_xml_size'] ?? self::DEFAULT_MAX_XML_SIZE));
        $this->maxImageSize = max(1, (int) ($options['max_image_size'] ?? self::DEFAULT_MAX_IMAGE_SIZE));
        $this->maxImages = max(1, (int) ($options['max_images'] ?? self::DEFAULT_MAX_IMAGES));
        $this->rejectMacros = (bool) ($options['reject_macros'] ?? true);
        $this->rejectEmbedded = (bool) ($options['reject_embedded'] ?? true);
        $this->imageReadCount = [];
    }

    /**
     * 安全地打开 OOXML 压缩包：扩展名白名单 + 大小上限 + 主部件校验
     *
     * @param  string  $filePath  文件路径
     * @return ZipArchive 已完成安全校验的压缩包
     */
    public function open(string $filePath): ZipArchive
    {
        // PHP 8.6 起 filesize()/is_file() 等遇 NUL 字节抛 ValueError，@ 无法抑制，必须先拒绝
        if (str_contains($filePath, "\0")) {
            throw new InvalidArgumentException($this->label().'路径包含非法的 NUL 字节');
        }
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        // 空扩展名放行：交由主部件校验兜底（结构级判定不应被扩展名绕过或误拒）
        if ($extension !== '' && ! in_array($extension, $this->allowedExtensions(), true)) {
            throw new InvalidArgumentException(
                "不支持的文件扩展名：.{$extension}，仅接受 "
                .implode(' / ', array_map(static fn (string $ext): string => '.'.$ext, $this->allowedExtensions()))
                .'（或无扩展名的合法 OOXML 包）'
            );
        }
        if (! is_file($filePath)) {
            throw $this->ex('invalid_format', $this->label()."不存在或不是普通文件：{$filePath}");
        }
        $size = @filesize($filePath);
        if ($size === false) {
            throw $this->ex('invalid_format', "无法读取{$this->label()}大小：{$filePath}");
        }
        if ($size > $this->maxSourceSize) {
            throw $this->ex('limit_exceeded', "{$this->label()}超过大小上限（{$this->maxSourceSize} 字节）");
        }
        if ($size < 4) {
            throw $this->ex('invalid_format', "{$this->label()}过小，内容无效");
        }

        $zip = new ZipArchive;
        $result = @$zip->open($filePath);
        if ($result !== true) {
            throw $this->ex('invalid_format', "无法打开{$this->label()}（ZipArchive 错误码 {$result}）");
        }

        try {
            $this->validateArchive($zip);
            $mainPart = $this->mainPart();
            if ($zip->locateName($mainPart) === false) {
                throw $this->ex('invalid_format', "不是合法的{$this->label()}：缺少 {$mainPart} 主部件");
            }
        } catch (Throwable $exception) {
            $zip->close();
            throw $exception;
        }

        return $zip;
    }

    /**
     * 校验压缩包条目（ZIP 炸弹、重复条目、路径穿越与危险名称）
     *
     * @param  ZipArchive  $zip  ZipArchive 实例
     */
    protected function validateArchive(ZipArchive $zip): void
    {
        if ($zip->numFiles > $this->maxEntries) {
            throw $this->ex('limit_exceeded', "压缩包条目数 {$zip->numFiles} 超过上限 {$this->maxEntries}");
        }

        $totalUncompressed = 0;
        $seenNames = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if (! is_array($stat)) {
                continue;
            }
            $name = (string) ($stat['name'] ?? '');
            $this->validateEntryName($name);
            // 拒绝重复条目：不同解析器对同名条目取首个或末个可能不一致，
            // 会造成「校验安全条目、实际读取恶意条目」的绕过风险。
            $nameKey = strtolower($name);
            if (isset($seenNames[$nameKey])) {
                throw $this->ex('security', "压缩包包含重复条目：{$name}");
            }
            $seenNames[$nameKey] = true;

            $uncompressed = (int) ($stat['size'] ?? 0);
            $compressed = (int) ($stat['comp_size'] ?? 0);
            if ($uncompressed > $this->maxUncompressedSize) {
                throw $this->ex('limit_exceeded', "条目 {$name} 解压后大小 {$uncompressed} 超过上限");
            }
            $totalUncompressed += $uncompressed;
            if ($totalUncompressed > $this->maxUncompressedSize) {
                throw $this->ex('limit_exceeded', "压缩包解压后总大小超过上限（{$this->maxUncompressedSize} 字节）");
            }
            // 压缩比检查带绝对体积门槛：合法高重复文本解压后很小，不构成内存威胁
            if ($uncompressed >= self::RATIO_CHECK_MIN_SIZE
                && $compressed > 0
                && intdiv($uncompressed, $compressed) > $this->maxCompressionRatio) {
                throw $this->ex('security', "条目 {$name} 压缩比异常（疑似 ZIP 炸弹）");
            }
        }
    }

    /**
     * 校验压缩包内成员名称（子类可覆写追加专属规则，但须先调用 parent）
     *
     * @param  string  $name  名称
     */
    protected function validateEntryName(string $name): void
    {
        if ($name === '' || str_contains($name, "\0")) {
            throw $this->ex('security', '压缩包包含非法条目名称');
        }
        if (str_starts_with($name, '/') || str_starts_with($name, '\\') || preg_match('/^[A-Za-z]:/', $name) === 1) {
            throw $this->ex('security', "压缩包包含绝对路径条目：{$name}");
        }
        if (preg_match('#(^|/)\.\.(/|$)#', $name) === 1 || str_contains($name, '\\')) {
            throw $this->ex('security', "压缩包包含路径穿越条目：{$name}");
        }
        if ($this->rejectMacros && preg_match('#(^|/)vbaProject\.bin$#i', $name) === 1) {
            throw $this->ex('security', $this->label().'包含宏代码（vbaProject.bin），出于安全考虑已拒绝');
        }
        if (preg_match('#(^|/)(word|xl)/activeX/#i', $name) === 1) {
            throw $this->ex('security', "压缩包包含 ActiveX 控件（{$name}），出于安全考虑已拒绝");
        }
        $dangerousExtensions = implode('|', array_map('preg_quote', static::DANGEROUS_EXTENSIONS));
        if (preg_match('#\.('.$dangerousExtensions.')$#i', $name) === 1) {
            throw $this->ex('security', "压缩包包含危险条目：{$name}");
        }
    }

    /**
     * 按大小限制安全读取包内条目
     *
     * @param  int|null  $maxSize  本次读取上限，null 时使用 max_xml_size
     * @param  ZipArchive  $zip  ZipArchive 实例
     * @param  string  $name  名称
     * @return string 字符串结果
     */
    public function read(ZipArchive $zip, string $name, ?int $maxSize = null): string
    {
        $limit = $maxSize ?? $this->maxXmlSize;
        $stat = $zip->statName($name);
        if (! is_array($stat)) {
            throw $this->ex('invalid_format', "包内条目不存在：{$name}");
        }
        if ((int) ($stat['size'] ?? 0) > $limit) {
            throw $this->ex('limit_exceeded', "条目 {$name} 大小超过本次读取上限（{$limit} 字节）");
        }
        $data = $zip->getFromName($name);
        if ($data === false) {
            throw $this->ex('invalid_format', "无法读取包内条目：{$name}");
        }
        if (strlen($data) > $limit) {
            throw $this->ex('limit_exceeded', "条目 {$name} 实际内容超过大小上限");
        }

        return $data;
    }

    /**
     * 尝试读取包内条目，不存在或超限时返回 null
     *
     * @param  ZipArchive  $zip  ZipArchive 实例
     * @param  string  $name  名称
     * @return ?string ?string 类型结果
     */
    public function readOrNull(ZipArchive $zip, string $name): ?string
    {
        $stat = $zip->statName($name);
        if (! is_array($stat) || (int) ($stat['size'] ?? 0) > $this->maxXmlSize) {
            return null;
        }
        $data = $zip->getFromName($name);
        // 与 read() 一致，对实际解压内容再次校验长度，防止 ZIP 头部虚报 size 绕过上限
        if ($data === false || strlen($data) > $this->maxXmlSize) {
            return null;
        }

        return $data;
    }

    /**
     * 安全解析 XML：拒绝 DTD/实体，禁用网络访问与实体展开
     *
     * 子类可覆写本方法，在调用 parent::parseXml() 之前追加领域级扫描
     *
     * @param  string  $xml  XML 文本
     * @return ?DOMDocument ?DOMDocument 类型结果
     */
    public function parseXml(string $xml): ?DOMDocument
    {
        if (strlen($xml) > $this->maxXmlSize) {
            throw $this->ex('limit_exceeded', 'XML 内容超过大小上限');
        }
        if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw $this->ex('security', 'XML 包含禁止的 DOCTYPE / ENTITY 声明');
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        // 仅使用 LIBXML_NONET | LIBXML_NOBLANKS；绝不使用 NOENT / DTDLOAD（防 XXE）
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $ok ? $dom : null;
    }

    /**
     * 校验图片二进制并推断真实格式（仅 PNG/JPEG/GIF/BMP/WebP）
     *
     * @param  string  $data  数据
     * @param  string  $mediaPath  包内媒体路径
     * @return array{extension:string,mime:string,size:int}
     */
    public function validateImage(string $data, string $mediaPath): array
    {
        $size = strlen($data);
        if ($size > $this->maxImageSize) {
            throw $this->ex('limit_exceeded', "图片 {$mediaPath} 超过大小上限（{$this->maxImageSize} 字节）");
        }
        if (! isset($this->imageReadCount[$mediaPath])) {
            if (count($this->imageReadCount) >= $this->maxImages) {
                throw $this->ex('limit_exceeded', "图片读取数量超过上限（{$this->maxImages}）");
            }
            $this->imageReadCount[$mediaPath] = 1;
        }
        $extension = $this->detectImageExtension($data);
        if ($extension === null) {
            throw $this->ex('security', "图片 {$mediaPath} 不是受支持的图片格式（仅 PNG/JPEG/GIF/BMP/WebP）");
        }
        $mimeMap = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'gif' => 'image/gif',
            'bmp' => 'image/bmp',
            'webp' => 'image/webp',
        ];

        return ['extension' => $extension, 'mime' => $mimeMap[$extension], 'size' => $size];
    }

    /**
     * 清洗文件名：去除路径分隔符、控制字符与危险扩展名
     *
     * @param  string  $name  名称
     * @return string 字符串结果
     */
    public function safeFileName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? '';
        $name = str_replace(['/', '\\', '..', ':', '*', '?', '"', '<', '>', '|'], '_', $name);
        $name = trim($name, '. ');
        $name = mb_substr($name, 0, 120);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (in_array($extension, static::DANGEROUS_EXTENSIONS, true)) {
            $name = preg_replace('/\.'.preg_quote($extension, '/').'$/i', '.bin', $name) ?? $name.'.bin';
        }

        return $name !== '' ? $name : 'file';
    }

    /**
     * 构造安全的落盘路径，确保文件名不会逃逸目标目录
     *
     * @param  string  $savePath  保存目录路径
     * @param  string  $fileName  文件名
     * @return string 字符串结果
     */
    public function buildSavePath(string $savePath, string $fileName): string
    {
        if (str_contains($savePath, "\0")) {
            throw new InvalidArgumentException('图片保存目录包含非法 NUL 字节');
        }
        $safeName = $this->safeFileName($fileName);
        $directory = rtrim($savePath, '/\\');
        if ($directory === '') {
            throw new InvalidArgumentException('图片保存目录不能为空');
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw $this->ex('write', "无法创建图片保存目录：{$directory}");
        }
        // 纵深防御：拒绝把落盘资源写入系统关键目录（与导出/附件保存保持一致）
        FileGuard::assertSafeTarget($directory.DIRECTORY_SEPARATOR.'.guard');
        // 保留用户传入的目录前缀（不改写为 realpath，避免 macOS /var → /private/var 差异）；
        // 文件名已由 safeFileName 清洗，不含路径分隔符与 ..，不会逃逸目标目录。
        return $directory.DIRECTORY_SEPARATOR.$safeName;
    }

    /**
     * 单张图片字节上限（供媒体读取前置校验复用）
     *
     * @return int 整数结果（字节数/索引/数量）
     */
    public function imageSizeLimit(): int
    {
        return $this->maxImageSize;
    }

    /**
     * 重置本次读取的图片计数
     */
    public function reset(): void
    {
        $this->imageReadCount = [];
    }

    /* ------------------------------------------------------------ 子类钩子 */

    /** @return array<int,string> 允许的源文件扩展名 */
    abstract protected function allowedExtensions(): array;

    /** @return string 主部件路径，如 word/document.xml */
    abstract protected function mainPart(): string;

    /** @return string 人类可读的类别名称（用于异常消息） */
    abstract protected function label(): string;

    /**
     * 按异常语义返回子类专属异常类名
     *
     * @param  string  $kind  invalid_format | limit_exceeded | security | write
     * @return class-string<\RuntimeException>
     */
    abstract protected function exceptionClass(string $kind): string;

    /* ------------------------------------------------------------ 内部实现 */

    /**
     * 构造子类专属异常实例
     *
     * @param  string  $kind  参数 kind
     * @param  string  $message  异常或提示消息
     * @return \RuntimeException \RuntimeException 类型结果
     */
    private function ex(string $kind, string $message): \RuntimeException
    {
        $class = $this->exceptionClass($kind);

        return new $class($message);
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
            $dibSize = unpack('V', substr($data, 14, 4));
            $dibSizes = [12, 40, 52, 56, 108, 124];

            return is_array($dibSize) && in_array($dibSize[1], $dibSizes, true) ? 'bmp' : null;
        }
        if (substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP') {
            return 'webp';
        }

        return null;
    }
}
