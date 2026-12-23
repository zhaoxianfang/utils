<?php

/**
 * ============================================================================
 * Office 共享下载响应与 CLI 落盘基类
 * ============================================================================
 *
 * 把 Word\Response 与 Excel\Response 中完全一致的 HTTP 头构造、头注入防御、
 * 多框架响应适配（Laravel / ThinkPHP / 原生）、CLI 安全落盘逻辑合并为一处，
 * 两侧仅保留各自的默认文件名、MIME、扩展名白名单与异常类型，避免重复实现。
 *
 * @package     zxf\Utils\Office
 */

declare(strict_types=1);

namespace zxf\Utils\Office;

/**
 * 下载响应基类：由 Word\Response / Excel\Response 继承
 */
class DownloadResponse
{
    /** @var string DOCX MIME */
    public const MIME_DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** @var string DOCM MIME（本库不生成宏，仅作识别常量） */
    public const MIME_DOCM = 'application/vnd.ms-word.document.macroEnabled.12';

    /** @var string XLSX MIME */
    public const MIME_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** @var string CSV MIME */
    public const MIME_CSV = 'text/csv; charset=UTF-8';

    /** @var string 响应体二进制内容 */
    protected string $binary;

    /** @var string 清洗后的下载文件名 */
    protected string $fileName;

    /** @var string 响应 Content-Type */
    protected string $contentType;

    /** @var string disposition：attachment 或 inline */
    protected string $disposition;

    /**
     * @param  string  $binary       文件内容二进制
     * @param  string  $fileName     下载文件名
     * @param  string  $contentType  MIME 类型
     * @param  string  $disposition  attachment（下载）或 inline（预览）
     */
    public function __construct(
        string $binary,
        string $fileName = 'export.bin',
        string $contentType = 'application/octet-stream',
        string $disposition = 'attachment'
    ) {
        $safeName = OfficeUtil::sanitizeFileName($fileName);
        $this->binary = $binary;
        $this->fileName = $safeName !== '' ? $safeName : 'export.bin';
        $this->contentType = preg_replace('/[\r\n]/', '', $contentType) ?? 'application/octet-stream';
        $this->disposition = $disposition === 'inline' ? 'inline' : 'attachment';
    }

    /**
     * 静态工厂：优先返回 Laravel / ThinkPHP 原生响应对象，否则返回本类值对象
     *
     * @param  string  $binary       文件内容
     * @param  string  $fileName     下载文件名
     * @param  string  $contentType  MIME 类型
     * @param  string  $disposition  attachment / inline
     * @return object Laravel / ThinkPHP 响应对象，或子类实例
     */
    public static function make(
        string $binary,
        string $fileName = 'export.bin',
        string $contentType = 'application/octet-stream',
        string $disposition = 'attachment'
    ): object {
        $instance = new static($binary, $fileName, $contentType, $disposition);
        $headers = $instance->headers();

        // Laravel 适配：仅探测，不硬依赖
        if (function_exists('response') && class_exists('Illuminate\\Http\\Response')) {
            try {
                $laravelResponse = response($binary, 200, $headers);
                if ($laravelResponse instanceof \Illuminate\Http\Response) {
                    return $laravelResponse;
                }
            } catch (\Throwable) {
                // 探测失败时静默降级
            }
        }

        // ThinkPHP 适配：仅探测，不硬依赖
        if (class_exists('think\\Response') && method_exists('think\\Response', 'create')) {
            try {
                $thinkResponse = \think\Response::create($binary, 'html', 200);
                if (is_object($thinkResponse) && method_exists($thinkResponse, 'header')) {
                    $thinkResponse->header($headers);

                    return $thinkResponse;
                }
            } catch (\Throwable) {
                // 探测失败时静默降级
            }
        }

        return $instance;
    }

    /**
     * 构建安全的 HTTP 下载响应头（防头注入，兼容 UTF-8 文件名）
     *
     * @return array<string,string> 响应头键值表
     */
    public function headers(): array
    {
        $asciiName = preg_replace('/[^\x20-\x7E]/', '_', $this->fileName) ?? 'export.bin';
        $asciiName = str_replace(['"', '\\', ';', "\r", "\n"], '_', $asciiName);
        $encodedName = rawurlencode($this->fileName);

        return [
            'Content-Type' => $this->contentType,
            'Content-Disposition' => $this->disposition
                .'; filename="'.$asciiName.'"; filename*=UTF-8\'\''.$encodedName,
            'Content-Length' => (string) strlen($this->binary),
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }

    /**
     * 直接发送响应（CLI 环境自动调用子类的 saveCli 落盘）
     *
     * @throws \RuntimeException HTTP 响应头已发送时
     */
    public function send(): void
    {
        if (PHP_SAPI === 'cli') {
            $path = static::saveCli($this->binary, $this->fileName);
            fwrite(STDERR, "检测到 CLI 环境，下载内容已保存文件：{$path}（".strlen($this->binary)." 字节）\n");

            return;
        }
        if (headers_sent()) {
            throw new \RuntimeException('HTTP 响应头已发送，无法输出文档下载内容');
        }
        foreach ($this->headers() as $name => $value) {
            header($name.': '.$value, true);
        }
        echo $this->binary;
    }

    /**
     * 获取响应体二进制
     *
     * @return string 字符串结果
     */
    public function body(): string
    {
        return $this->binary;
    }

    /**
     * 获取清洗后的下载文件名
     *
     * @return string 字符串结果
     */
    public function fileName(): string
    {
        return $this->fileName;
    }

    /**
     * 共享 CLI 安全落盘实现（供子类 saveCli 调用）
     *
     * 依次执行：文件名清洗 → 扩展名白名单（非法后缀追加默认扩展名）→
     * 系统目录写保护 → 磁盘余量校验 → 安全覆盖写 → 0444 只读降权。
     *
     * @param  string        $binary            文件内容
     * @param  string        $fileName          目标文件名
     * @param  string|null   $directory         指定目录，null 使用系统临时目录
     * @param  string        $defaultExtension  追加用的默认扩展名（如 docx / xlsx）
     * @param  array<int,string>  $allowedExtensions  允许的扩展名白名单
     * @return string 实际保存路径
     * @throws \RuntimeException 路径、磁盘或写入失败时
     */
    protected static function saveCliFile(
        string $binary,
        string $fileName,
        ?string $directory,
        string $defaultExtension,
        array $allowedExtensions
    ): string {
        $safeName = OfficeUtil::sanitizeFileName($fileName);
        if ($safeName === '') {
            $safeName = 'export.'.$defaultExtension;
        }
        $extension = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
        if (! in_array($extension, $allowedExtensions, true)) {
            $safeName .= '.'.$defaultExtension;
        }
        $directory = $directory ?? sys_get_temp_dir();
        if (str_contains($directory, "\0")) {
            throw new \RuntimeException('下载保存目录包含非法 NUL 字节');
        }
        $path = rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$safeName;
        FileGuard::assertSafeTarget($path);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new \RuntimeException("无法创建下载保存目录：{$directory}");
        }
        FileGuard::writeReadOnly($path, $binary);

        return $path;
    }
}
