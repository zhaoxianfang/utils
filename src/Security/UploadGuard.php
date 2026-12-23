<?php

declare(strict_types=1);

namespace zxf\Utils\Security;

use RuntimeException;

/**
 * 文件上传与落盘安全守卫
 *
 * 集中处理上传场景中最常见的高危风险：
 *  1. 伪造 $_FILES（非 HTTP POST 上传、tmp_name 指向任意本地文件）→ 强制 is_uploaded_file()
 *  2. 篡改 size / type 字段 → 以磁盘真实文件为准重新校验
 *  3. 路径穿越（../../evil.php、Windows 反斜杠、NUL 字节）→ 净化文件名 + realpath 边界校验
 *  4. 可执行/脚本后缀（PHP、phar、htaccess、sh、exe 等）→ 黑名单 + 白名单双重校验
 *  5. 图片马/多语言文件（图片头中夹带 PHP 代码）→ finfo 真实 MIME + getimagesize + 脚本片段扫描
 *  6. 落盘文件权限过大 → 统一 chmod 0644（可读不可执行）
 *
 * 使用示例：
 * ```php
 * $result = \zxf\Utils\Security\UploadGuard::move($_FILES['avatar'], '/var/www/uploads', [
 *     'max_size' => 5 * 1024 * 1024,
 *     'allowed_extensions' => ['jpg', 'jpeg', 'png', 'webp'],
 * ]);
 * ```
 */
final class UploadGuard
{
    /** 默认单文件大小上限：20MB */
    public const DEFAULT_MAX_SIZE = 20 * 1024 * 1024;

    /** 高危扩展名：一旦出现在上传文件名中直接拒绝 */
    public const DANGEROUS_EXTENSIONS = [
        'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phar', 'phps', 'pht',
        'cgi', 'fcgi', 'pl', 'py', 'rb', 'sh', 'bash', 'zsh', 'bat', 'cmd', 'ps1',
        'exe', 'dll', 'so', 'dylib', 'msi', 'com', 'scr', 'vbs', 'vbe', 'wsf', 'wsh',
        'asp', 'aspx', 'asa', 'cer', 'jsp', 'jspx', 'do', 'action', 'htaccess', 'htpasswd',
        'svg', // SVG 可内嵌脚本，默认视为高风险，需显式放行的业务自行从黑名单覆盖
    ];

    /** 常见安全扩展名 → 允许的 finfo 真实 MIME 类型 */
    public const SAFE_MIME_MAP = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'bmp'  => ['image/bmp', 'image/x-ms-bmp'],
        'ico'  => ['image/x-icon', 'image/vnd.microsoft.icon'],
        'pdf'  => ['application/pdf'],
        'zip'  => ['application/zip'],
        'txt'  => ['text/plain'],
        'csv'  => ['text/plain', 'text/csv', 'application/csv'],
        'json' => ['application/json', 'text/plain'],
        'xml'  => ['application/xml', 'text/xml'],
        'doc'  => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xls'  => ['application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'ppt'  => ['application/vnd.ms-powerpoint'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'mp3'  => ['audio/mpeg'],
        'mp4'  => ['video/mp4'],
    ];

    /** 禁止出现在上传文件内容中的脚本特征（大小写不敏感） */
    private const SCRIPT_SIGNATURES = [
        '<?php',
        '<?=',
        '<script language="php"',
        '<?xml-stylesheet',
    ];

    private function __construct() {}

    /**
     * 判断文件名是否包含高危扩展名
     *
     * 同时检查末段与倒数第二段扩展名：除 "a.jpg.php" 这类末段脚本外，
     * 某些 Web 服务器（如启用 mod_mime 多重扩展的 Apache）会把 "a.php.jpg"
     * 也按 PHP 解析，因此多段后缀中的任何脚本扩展名都视为高危。
     */
    public static function isDangerousExtension(string $filename): bool
    {
        $name = basename(str_replace('\\', '/', $filename));
        $segments = explode('.', $name);
        if (count($segments) < 2) {
            return false;
        }
        array_shift($segments); // 首段是文件名主体，不是扩展名
        $tail = array_slice($segments, -2);

        foreach ($tail as $ext) {
            if ($ext !== '' && in_array(strtolower($ext), self::DANGEROUS_EXTENSIONS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 判断是否为 Windows 保留设备名（CON / PRN / AUX / NUL / COM1-9 / LPT1-9）
     */
    private static function isWindowsReservedName(string $name): bool
    {
        $stem = strtoupper(pathinfo($name, PATHINFO_FILENAME));
        $stem = preg_replace('/\s+$/', '', $stem) ?? $stem;

        return preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/', $stem) === 1;
    }

    /**
     * 净化用户提供的文件名
     *
     * 去除目录分隔符、NUL 与控制字符、开头点号（隐藏文件/.htaccess），
     * 并拒绝危险扩展名；返回安全的基础文件名（不含任何路径分隔符）。
     *
     * @param  string  $name     原始文件名
     * @param  string  $fallback 净化后为空时使用的默认文件名
     * @return string 安全文件名
     * @throws RuntimeException 含危险扩展名时抛出
     */
    public static function sanitizeFilename(string $name, string $fallback = 'upload'): string
    {
        if (str_contains($name, "\0")) {
            throw new RuntimeException('文件名包含非法 NUL 字节');
        }
        // Windows 与 POSIX 分隔符都剥离，避免任何形式的路径穿越
        $name = str_replace(['\\', '/'], '/', $name);
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? '';
        // 必须先按原始 basename 判定危险扩展名：否则 ".htaccess" 经 ltrim('.') 后会
        // 变成 "htaccess" 从而绕过拦截（虽然不生效，但语义上应明确拒绝）
        if (self::isDangerousExtension($name) || self::isWindowsReservedName($name)) {
            throw new RuntimeException('禁止上传可执行或脚本类型文件: ' . $name);
        }
        $name = ltrim($name, '.');

        if ($name === '') {
            $name = $fallback;
        }
        // 防止超长文件名导致部分文件系统写入失败
        if (strlen($name) > 255) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $name = substr($name, 0, 255 - ($ext !== '' ? strlen($ext) + 1 : 0));
            if ($ext !== '') {
                $name .= '.' . $ext;
            }
        }
        if (self::isDangerousExtension($name) || self::isWindowsReservedName($name)) {
            throw new RuntimeException('禁止上传可执行或脚本类型文件: ' . $name);
        }

        return $name;
    }

    /**
     * 校验路径必须位于指定根目录内部（防止目录穿越与符号链接逃逸）
     *
     * @param  string  $path    目标路径
     * @param  string  $baseDir 允许的根目录
     * @return string 规范化后的绝对路径
     * @throws RuntimeException 越界或路径非法时抛出
     */
    public static function assertSafePath(string $path, string $baseDir): string
    {
        if ($path === '' || $baseDir === '' || str_contains($path, "\0") || str_contains($baseDir, "\0")) {
            throw new RuntimeException('文件路径非法');
        }
        $base = realpath($baseDir);
        if ($base === false || ! is_dir($base)) {
            throw new RuntimeException('目标根目录不存在: ' . $baseDir);
        }
        $real = realpath($path);
        // 目标文件可能尚未创建，此时对父目录做 realpath 并拼接基础名
        if ($real === false) {
            $parent = realpath(dirname($path));
            if ($parent === false) {
                throw new RuntimeException('无法解析目标路径: ' . $path);
            }
            $real = rtrim($parent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($path);
        }
        $prefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($real !== $base && ! str_starts_with($real, $prefix)) {
            throw new RuntimeException('路径超出允许的目标目录范围');
        }

        return $real;
    }

    /**
     * 校验上传内容是否夹带脚本代码，并复核图片真实格式
     *
     * @param  string       $binary 文件二进制内容
     * @param  string       $mime   finfo 识别出的真实 MIME
     * @param  string|null  $ext    文件扩展名（用于图片头复核）
     * @throws RuntimeException 检测到脚本特征或图片格式不匹配时抛出
     */
    public static function assertSafeContent(string $binary, string $mime, ?string $ext = null): void
    {
        self::assertNoScriptSignature($binary, $mime);

        // 图片文件复核文件头，并比对声明的 MIME 与真实 MIME
        if (str_starts_with($mime, 'image/')) {
            $info = @getimagesizefromstring($binary);
            if ($info === false || ! isset($info['mime'])) {
                throw new RuntimeException('图片内容损坏或不是合法图片');
            }
            if ($ext !== null && isset(self::SAFE_MIME_MAP[$ext])
                && ! in_array($info['mime'], self::SAFE_MIME_MAP[$ext], true)) {
                throw new RuntimeException('图片扩展名与实际内容格式不符');
            }
        }
    }

    /**
     * 检查内容片段是否含脚本特征（供整块与流式扫描共用）
     */
    private static function assertNoScriptSignature(string $sample, string $mime): void
    {
        foreach (self::SCRIPT_SIGNATURES as $signature) {
            if (stripos($sample, $signature) !== false) {
                throw new RuntimeException('文件内容包含可疑脚本代码，已拒绝');
            }
        }
        // 文本型文件禁止 <script> 标签（防 HTML/SVG XSS 载荷）
        if (str_starts_with($mime, 'text/') || $mime === 'application/xml' || $mime === 'application/json') {
            if (stripos($sample, '<script') !== false) {
                throw new RuntimeException('文件内容包含可疑脚本标签，已拒绝');
            }
        }
    }

    /**
     * 流式扫描上传文件全文，检测夹带在任意位置的脚本特征
     *
     * 采用 64KB 分块 + 31 字节重叠窗口，兼顾低内存与跨块边界命中；
     * 图片同时用 getimagesize() 复核真实文件头，防止只改头部的图片马。
     *
     * @param  string       $path 已确认是合法上传临时文件的绝对路径
     * @param  string       $mime finfo 真实 MIME
     * @param  string|null  $ext  扩展名
     * @throws RuntimeException 检测到脚本特征或图片格式非法时抛出
     */
    public static function assertSafeFile(string $path, string $mime, ?string $ext = null): void
    {
        $overlap = 31; // 最长特征 "<script language=\"php\"" 长度 23，留足余量
        $chunkSize = 65536;
        $carry = '';
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('无法读取上传文件内容');
        }
        try {
            while (! feof($handle)) {
                $chunk = fread($handle, $chunkSize);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                self::assertNoScriptSignature($carry . $chunk, $mime);
                $carry = substr($carry . $chunk, -$overlap);
            }
        } finally {
            fclose($handle);
        }

        if (str_starts_with($mime, 'image/')) {
            $info = @getimagesize($path);
            if ($info === false || ! isset($info['mime'])) {
                throw new RuntimeException('图片内容损坏或不是合法图片');
            }
            if ($ext !== null && isset(self::SAFE_MIME_MAP[$ext])
                && ! in_array($info['mime'], self::SAFE_MIME_MAP[$ext], true)) {
                throw new RuntimeException('图片扩展名与实际内容格式不符');
            }
        }
    }

    /**
     * 对 $_FILES 中的单个上传项做完整安全校验（不移动文件）
     *
     * @param  array  $upload  单个 $_FILES 项，需含 name/type/tmp_name/error/size
     * @param  array  $options 可选配置：
     *                         - max_size: 最大字节数（默认 20MB）
     *                         - allowed_extensions: 允许的扩展名白名单（小写，不带点）
     *                         - allowed_mimes: 允许的 finfo 真实 MIME 白名单
     *                         - deny_dangerous_ext: 是否拦截高危扩展名（默认 true）
     *                         - check_content: 是否扫描脚本特征（默认 true）
     * @return array{name:string,original_name:string,ext:string,mime:string,client_mime:string,tmp_name:string,size:int,error:int}
     *               校验通过的标准化上传信息
     * @throws RuntimeException 任一校验失败时抛出
     */
    public static function validate(array $upload, array $options = []): array
    {
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            $messages = [
                UPLOAD_ERR_INI_SIZE => '上传文件超出 php.ini upload_max_filesize 限制',
                UPLOAD_ERR_FORM_SIZE => '上传文件超出表单 MAX_FILE_SIZE 限制',
                UPLOAD_ERR_PARTIAL => '文件仅部分上传',
                UPLOAD_ERR_NO_FILE => '没有文件被上传',
                UPLOAD_ERR_NO_TMP_DIR => '缺少临时目录',
                UPLOAD_ERR_CANT_WRITE => '写入临时文件失败',
                UPLOAD_ERR_EXTENSION => '上传被扩展中断',
            ];
            throw new RuntimeException($messages[$error] ?? "未知上传错误: {$error}");
        }

        $tmp = (string) ($upload['tmp_name'] ?? '');
        $original = (string) ($upload['name'] ?? '');
        if ($tmp === '' || str_contains($tmp, "\0") || str_contains($original, "\0")) {
            throw new RuntimeException('上传路径或文件名非法');
        }
        // 关键：必须是 PHP 通过 HTTP POST 真实上传的临时文件，杜绝伪造 $_FILES 读取本地文件
        if (! is_uploaded_file($tmp) || is_link($tmp) || ! is_file($tmp) || ! is_readable($tmp)) {
            throw new RuntimeException('文件不是通过 HTTP POST 上传的合法文件');
        }

        clearstatcache(true, $tmp);
        $realSize = filesize($tmp);
        if ($realSize === false) {
            throw new RuntimeException('无法读取上传文件大小');
        }
        $declaredSize = (int) ($upload['size'] ?? 0);
        $maxSize = (int) ($options['max_size'] ?? self::DEFAULT_MAX_SIZE);
        if ($maxSize > 0 && ($realSize > $maxSize || ($declaredSize > 0 && $declaredSize > $maxSize))) {
            throw new RuntimeException(sprintf('文件大小超过限制: %d > %d', $realSize, $maxSize));
        }
        if ($declaredSize > 0 && $declaredSize !== $realSize) {
            throw new RuntimeException('上传文件大小字段与真实文件不一致');
        }

        $safeName = self::sanitizeFilename($original);
        $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
        $denyDangerous = (bool) ($options['deny_dangerous_ext'] ?? true);
        if ($denyDangerous && self::isDangerousExtension($safeName)) {
            throw new RuntimeException('禁止上传可执行或脚本类型文件');
        }

        $allowedExt = $options['allowed_extensions'] ?? null;
        if (is_array($allowedExt) && $allowedExt !== []) {
            $normal = array_map(static fn ($v): string => strtolower(ltrim((string) $v, '.')), $allowedExt);
            if ($ext === '' || ! in_array($ext, $normal, true)) {
                throw new RuntimeException('不允许的文件扩展名: ' . ($ext === '' ? '(无)' : $ext));
            }
        }

        // 只信任 finfo 对文件内容的识别，绝不信任客户端传来的 $_FILES['type']
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) ($finfo->file($tmp) ?: 'application/octet-stream');
        $allowedMimes = $options['allowed_mimes'] ?? null;
        if (is_array($allowedMimes) && $allowedMimes !== []) {
            if (! in_array($mime, $allowedMimes, true)) {
                throw new RuntimeException('不允许的文件类型: ' . $mime);
            }
        }
        if (isset(self::SAFE_MIME_MAP[$ext]) && ! in_array($mime, self::SAFE_MIME_MAP[$ext], true)) {
            throw new RuntimeException(sprintf('文件扩展名 "%s" 与实际内容类型 "%s" 不符', $ext, $mime));
        }

        if ((bool) ($options['check_content'] ?? true)) {
            // 扫描全文而非仅前 256KB，避免把 PHP 载荷放在文件尾部绕过检测
            self::assertSafeFile($tmp, $mime, $ext !== '' ? $ext : null);
        }

        return [
            'name' => $safeName,
            'original_name' => $original,
            'ext' => $ext,
            'mime' => $mime,
            'client_mime' => (string) ($upload['type'] ?? ''),
            'tmp_name' => $tmp,
            'size' => $realSize,
            'error' => $error,
        ];
    }

    /**
     * 安全校验并移动上传文件到目标目录
     *
     * 默认使用密码学随机文件名（避免覆盖已有文件与原文件名中的恶意字符），
     * 落盘后统一 chmod 0644 保证可访问不可执行。
     *
     * @param  array       $upload          单个 $_FILES 项
     * @param  string      $targetDirectory 目标目录
     * @param  array       $options         validate() 选项外，另支持：
     *                                      - filename: 指定安全文件名（仍会净化与校验）
     *                                      - randomize: 是否随机命名（默认 true）
     *                                      - overwrite: 允许覆盖已存在文件（默认 false）
     *                                      - mode: 落盘权限（默认 0644，自动清除执行位）
     * @return array{path:string,filename:string,original_name:string,size:int,mime:string,ext:string}
     * @throws RuntimeException 校验或移动失败时抛出
     */
    public static function move(array $upload, string $targetDirectory, array $options = []): array
    {
        $info = self::validate($upload, $options);

        if ($targetDirectory === '' || str_contains($targetDirectory, "\0")) {
            throw new RuntimeException('目标目录非法');
        }
        if (! is_dir($targetDirectory) && ! @mkdir($targetDirectory, 0755, true) && ! is_dir($targetDirectory)) {
            throw new RuntimeException('无法创建目标目录: ' . $targetDirectory);
        }
        $base = realpath($targetDirectory);
        if ($base === false) {
            throw new RuntimeException('无法解析目标目录: ' . $targetDirectory);
        }

        $randomize = (bool) ($options['randomize'] ?? true);
        if (isset($options['filename']) && is_string($options['filename']) && $options['filename'] !== '') {
            $filename = self::sanitizeFilename($options['filename']);
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if ($ext === '' && $info['ext'] !== '') {
                $filename .= '.' . $info['ext'];
            }
        } elseif ($randomize) {
            $filename = bin2hex(random_bytes(12)) . ($info['ext'] !== '' ? '.' . $info['ext'] : '');
        } else {
            $filename = $info['name'];
        }
        if (self::isDangerousExtension($filename)) {
            throw new RuntimeException('禁止写入可执行或脚本类型文件');
        }

        $target = self::assertSafePath($base . DIRECTORY_SEPARATOR . $filename, $base);
        if (is_link($target)) {
            throw new RuntimeException('目标为符号链接，拒绝写入');
        }
        if (file_exists($target) && ! (bool) ($options['overwrite'] ?? false)) {
            throw new RuntimeException('目标文件已存在，拒绝覆盖');
        }
        if (! @move_uploaded_file($info['tmp_name'], $target)) {
            throw new RuntimeException('移动上传文件失败');
        }
        // 强制清除执行位：即使调用方误传 0777，落盘文件也只能读不能执行
        $mode = (int) ($options['mode'] ?? 0644) & ~0111;
        @chmod($target, $mode);

        return [
            'path' => $target,
            'filename' => basename($target),
            'original_name' => $info['original_name'],
            'size' => $info['size'],
            'mime' => $info['mime'],
            'ext' => $info['ext'],
        ];
    }
}
