<?php

/**
 * ============================================================================
 * Office 落盘文件安全守卫（只可读、不可执行）
 * ============================================================================
 *
 * 面向"导出文件保存到服务器"这一高风险场景，提供四道防线：
 *
 * 1. 系统关键目录写保护：assertSafeTarget() 拒绝 /etc、/usr、/bin、/boot、
 *    /System、C:\Windows 等系统路径，realpath 归一消解 .. 穿越与软链；
 * 2. 落盘权限收紧：hardenFile() 写入成功即 chmod 0444（所有角色只读，
 *    剥除全部写位与执行位），保证文件"只可读不可执行"——即便上传目录被
 *    错误配置为脚本目录，文档文件本身也不会成为可执行或被二次篡改的载体；
 * 3. 安全覆盖写：prepareTarget() 在写入前拒绝软链并移除旧的只读文件，
 *    确保 0444 文件可被合法重复导出，同时不给攻击者留下可写窗口；
 * 4. 磁盘余量校验 + 上传目录加固：assertDiskBudget() 防磁盘打满；
 *    protectUploadDir() 生成 Apache .htaccess（关 PHP 引擎、禁脚本后缀、
 *    强制附件下载）与占位 index.html，并返回 nginx 等效片段。
 *
 * 设计原则：只做文件元数据层面的加固（权限/目录配置/磁盘预算），不改变文档内容；
 * chmod 失败（如只读映射文件系统）时由返回值如实报告，不中断业务写盘。
 *
 * @package     zxf\Utils\Office
 */

declare(strict_types=1);

namespace zxf\Utils\Office;

/**
 * 落盘文件安全守卫
 *
 * 典型用法：
 * ```php
 * use zxf\Utils\Office\FileGuard;
 *
 * // 导出自动接入（Word/Excel 的 save() 内部已调用，无需手动）：
 * //   assertSafeTarget() → assertDiskBudget() → prepareTarget() → 写盘 → hardenFile(0444)
 *
 * // 上传/导出目录一次性加固：
 * $result = FileGuard::protectUploadDir('/data/www/storage/exports');
 * // ['htaccess' => true, 'index' => true, 'nginx' => 'location ^~ /exports { … }']
 * ```
 */
final class FileGuard
{
    /** @var int 落盘文件统一权限：所有角色只读、无任何写位与执行位 */
    public const READ_ONLY_MODE = 0444;

    /** @var int 默认磁盘保留余量：低于此值拒绝继续写盘（1MB） */
    public const DEFAULT_DISK_RESERVE = 1048576;

    /**
     * @var array<int,string> 禁止写入的系统关键目录前缀（按规范化后的绝对路径比较）
     */
    private const SYSTEM_PATH_PREFIXES = [
        '/etc/', '/usr/', '/bin/', '/sbin/', '/boot/', '/dev/', '/proc/', '/sys/',
        '/lib/', '/lib64/', '/libexec/', '/root/',
        '/System/', '/Library/', '/usr/lib/',
        // macOS：realpath('/etc') = '/private/etc'，必须同样按系统目录拦截
        '/private/etc/', '/private/var/root/', '/private/var/mail/', '/private/var/at/',
        // Windows：统一把 \ 转成 / 后匹配小写盘符形式
        'c:/windows/', 'c:/program files/', 'c:/program files (x86)/', 'c:/programdata/',
    ];

    /**
     * @var array<int,string> 允许写入的网站数据目录前缀（仅前缀匹配，禁止子串绕过）
     */
    private const SYSTEM_PATH_ALLOW = [
        '/var/www/', '/www/', '/wwwroot/', '/data/www/', '/srv/www/',
    ];

    /** @var string Apache 加固配置的固定标记（幂等写入，标记包裹便于识别与升级） */
    private const HTACCESS_MARKER = '# zxf-utils Office FileGuard v1';

    /**
     * 校验写入目标是"业务可写、系统禁写"的安全路径，危险路径抛异常
     *
     * 判定链：NUL/空路径 → 展开为绝对路径并用 realpath 归一（消解 .. 与软链）
     * → 命中系统前缀且不以网站数据目录为前缀 → 拒绝。
     *
     * @param  string  $path  即将写入的文件绝对/相对路径
     * @throws \RuntimeException 目标位于系统关键目录时
     *
     * @example FileGuard::assertSafeTarget('/etc/cron.d/evil.docx') → 抛 RuntimeException
     * @example FileGuard::assertSafeTarget('/etc/evil/var/www/x.docx') → 抛 RuntimeException（防子串豁免绕过）
     * @scenario Word/Excel 导出目标路径来自用户输入（如"另存到指定目录"功能）
     */
    public static function assertSafeTarget(string $path): void
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new \RuntimeException('非法文件路径（空或包含 NUL 字节）');
        }

        // 已存在的文件用 realpath 归一（消解 .. 与软链）；新文件归一其所在目录
        $resolved = realpath($path);
        if ($resolved === false) {
            $directory = realpath(dirname($path));
            $resolved = ($directory === false ? self::absFallback(dirname($path)) : $directory)
                .DIRECTORY_SEPARATOR.basename($path);
        }
        $normalized = strtolower(str_replace('\\', '/', $resolved).'/');

        foreach (self::SYSTEM_PATH_PREFIXES as $prefix) {
            if (! str_starts_with($normalized, $prefix)) {
                continue;
            }
            foreach (self::SYSTEM_PATH_ALLOW as $allowed) {
                // 仅允许真正的网站数据目录前缀，防止 /etc/xxx/var/www/ 之类子串绕过
                if (str_starts_with($normalized, $allowed)) {
                    continue 2;
                }
            }
            throw new \RuntimeException("出于安全考虑禁止写入系统关键目录：{$resolved}");
        }
    }

    /**
     * 落盘后收紧文件权限：只可读、不可执行（0444）
     *
     * 无论 umask 或历史权限如何，写完立即剥掉全部写位与执行位；
     * chmod 失败（如跨文件系统、FUSE 只读映射）不抛异常，由返回值如实报告。
     *
     * @param  string  $path  已写盘的文件路径
     * @param  int     $mode  目标权限，默认 self::READ_ONLY_MODE（0444）
     * @return bool 权限是否为"无任何写位且无执行位"的期望状态
     *
     * @example FileGuard::hardenFile('/tmp/export.xlsx') → true（0444）
     * @scenario 导出接口把文档保存进 public 可达目录后的强制降权
     */
    public static function hardenFile(string $path, int $mode = self::READ_ONLY_MODE): bool
    {
        if (! is_file($path) || is_link($path)) {
            return false;
        }
        clearstatcache(true, $path);
        @chmod($path, $mode);

        $perms = @fileperms($path);
        if ($perms === false) {
            return false;
        }
        // 期望：无执行位(0111)、无任何写位(0222)
        return (int) ($perms & 0111) === 0 && (int) ($perms & 0222) === 0;
    }

    /**
     * 为即将写入的目标做安全准备：拒绝系统目录与软链，移除旧的只读文件
     *
     * 由于 hardenFile() 会把文件设为 0444，直接覆盖写会失败；
     * 本方法在写盘前原子移除旧文件（仅限普通文件），保证重复导出可用且
     * 不会写入攻击者预置的软链目标。
     *
     * @param  string  $path  即将写入的文件路径
     * @throws \RuntimeException 系统目录、软链或旧文件无法移除时
     *
     * @example FileGuard::prepareTarget('/tmp/export.xlsx')
     */
    public static function prepareTarget(string $path): void
    {
        self::assertSafeTarget($path);
        if (is_link($path)) {
            throw new \RuntimeException("拒绝写入符号链接目标：{$path}");
        }
        if (is_file($path) && ! @unlink($path)) {
            throw new \RuntimeException("无法替换已存在的只读文件：{$path}");
        }
    }

    /**
     * 原子化安全写入只读文件：消除「检查→删除→写入→降权」之间的 TOCTOU 与部分写入风险
     *
     * 流程：路径与磁盘预算校验 → 同目录以 O_CREAT|O_EXCL 独占创建随机临时文件 →
     * 分块写入并校验字节数 → 先降权 0444 再 rename 原子替换目标（绝不接受软链目标）。
     * 仅用于可整体替换的导出/图片/附件文件；需要保留自定义规则的 .htaccess 仍走 makeWritable()。
     *
     * @param  string  $path  即将写入的文件路径
     * @param  string  $binary  文件内容二进制
     * @return int 实际写入字节数
     * @throws \RuntimeException 路径非法、写入失败或权限异常时
     */
    public static function writeReadOnly(string $path, string $binary): int
    {
        self::assertSafeTarget($path);
        $directory = dirname($path);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new \RuntimeException("无法创建保存目录：{$directory}");
        }
        self::assertDiskBudget($directory);
        if (is_link($path)) {
            throw new \RuntimeException("拒绝写入符号链接目标：{$path}");
        }
        $tmp = rtrim($directory, '/\\').DIRECTORY_SEPARATOR.'.zxf_tmp_'.bin2hex(random_bytes(8));
        $handle = @fopen($tmp, 'xb');
        if ($handle === false) {
            throw new \RuntimeException("无法创建临时写入文件：{$tmp}");
        }
        $length = strlen($binary);
        try {
            $written = 0;
            while ($written < $length) {
                $chunk = @fwrite($handle, substr($binary, $written, 1048576));
                if ($chunk === false || $chunk === 0) {
                    throw new \RuntimeException("写入文件内容失败：{$path}");
                }
                $written += $chunk;
            }
            if ($written !== $length || ! @fflush($handle)) {
                throw new \RuntimeException("文件内容写入不完整：{$path}");
            }
        } finally {
            fclose($handle);
        }
        // 先降权再替换，杜绝目标文件出现可写窗口；chmod 失败不中断业务写盘（与 hardenFile 契约一致）
        @chmod($tmp, self::READ_ONLY_MODE);
        if (is_link($path)) {
            @unlink($tmp);
            throw new \RuntimeException("拒绝写入符号链接目标：{$path}");
        }
        if (is_file($path) && ! @unlink($path)) {
            @unlink($tmp);
            throw new \RuntimeException("无法替换已存在的文件：{$path}");
        }
        if (! @rename($tmp, $path)) {
            clearstatcache(true, $path);
            if (! is_file($path) || @filesize($path) !== $length) {
                @unlink($tmp);
                throw new \RuntimeException("文件原子替换失败：{$path}");
            }
            @unlink($tmp);
        }
        self::hardenFile($path);

        return $length;
    }

    /**
     * 临时解除只读位以便就地更新内容（仅限 .htaccess 这类需保留自定义规则的配置文件）
     *
     * 调用后必须立即写回并调用 hardenFile() 恢复 0444；绝不作用于软链。
     *
     * @param  string  $path  已存在的普通文件路径
     * @throws \RuntimeException 软链或无法解除只读位时
     */
    public static function makeWritable(string $path): void
    {
        self::assertSafeTarget($path);
        if (is_link($path) || ! is_file($path)) {
            throw new \RuntimeException("拒绝修改非普通文件：{$path}");
        }
        if (! @chmod($path, 0600)) {
            throw new \RuntimeException("无法解除文件只读位：{$path}");
        }
    }

    /**
     * 校验目标目录磁盘可用余量，防止写盘把磁盘打满
     *
     * 在文件系统不支持 disk_free_space() 时静默放行（避免误伤特殊挂载）；
     * 目录不可写时直接拒绝。
     *
     * @param  string  $directory     目标目录（不存在时检查其最近的存在父目录）
     * @param  int     $reserveBytes  要求保留的最小可用字节数，默认 1MB
     * @throws \RuntimeException 目录不可写或可用空间低于保留值时
     *
     * @example FileGuard::assertDiskBudget('/data/www/storage/exports')
     */
    public static function assertDiskBudget(string $directory, int $reserveBytes = self::DEFAULT_DISK_RESERVE): void
    {
        if ($directory === '' || str_contains($directory, "\0")) {
            throw new \RuntimeException('非法磁盘预算检查目录');
        }
        $probe = $directory;
        while ($probe !== '' && ! is_dir($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
        }
        if ($probe !== '' && ! is_writable($probe)) {
            throw new \RuntimeException("目标目录不可写：{$probe}");
        }
        $free = $probe !== '' ? @disk_free_space($probe) : false;
        if ($free !== false && $free < max(0, $reserveBytes)) {
            throw new \RuntimeException("磁盘可用空间不足（剩余 {$free} 字节，需保留 {$reserveBytes} 字节）");
        }
    }

    /**
     * 加固上传/导出目录：生成 Apache .htaccess 与占位 index.html，返回 nginx 片段
     *
     * .htaccess 三重防护（幂等，带标记块，重复调用只更新不追加）：
     * - php_flag engine off + SetHandler none（关 PHP 引擎，Apache 各版本双保险）；
     * - 对 php/phar/phtml/cgi/pl/py/asp/jsp 等脚本后缀 Deny；
     * - 文档后缀强制 attachment 附件下载 + nosniff。
     *
     * @param  string  $directory  需要加固的目录（不存在则创建）
     * @return array{directory:string,htaccess:bool,index:bool,nginx:string} 加固结果
     * @throws \RuntimeException 目录非法或位于系统关键目录时
     *
     * @example FileGuard::protectUploadDir('/data/www/storage/exports')
     * @scenario 部署一次性：把导出目录固定加固（可配合定时任务/初始化脚本）
     */
    public static function protectUploadDir(string $directory): array
    {
        if ($directory === '' || str_contains($directory, "\0")) {
            throw new \RuntimeException('非法目录路径');
        }
        $base = rtrim($directory, '/\\');
        self::assertSafeTarget($base.'/.htaccess');
        if (! is_dir($base) && ! @mkdir($base, 0755, true) && ! is_dir($base)) {
            throw new \RuntimeException("无法创建目录：{$base}");
        }

        $htaccessPath = $base.'/.htaccess';
        $indexPath = $base.'/index.html';
        $block = self::buildHtaccessBlock();

        $existing = is_file($htaccessPath) ? (string) file_get_contents($htaccessPath) : '';
        $markerEnd = '# end zxf-utils Office FileGuard';
        if (str_contains($existing, self::HTACCESS_MARKER)) {
            // 已加固：替换标记块内容，保留目录中其他自定义规则
            $updated = preg_replace(
                '/'.preg_quote(self::HTACCESS_MARKER, '/').'.*?'.preg_quote($markerEnd, '/').'/s',
                $block,
                $existing
            ) ?? $existing;
        } else {
            $updated = $existing === '' ? $block."\n" : rtrim($existing)."\n\n".$block."\n";
        }
        // .htaccess 需就地替换标记块以保留用户自定义规则，不能 unlink 重建
        if (is_file($htaccessPath)) {
            self::makeWritable($htaccessPath);
        }
        $htaccessOk = @file_put_contents($htaccessPath, $updated) !== false;
        self::hardenFile($htaccessPath);

        $indexOk = true;
        if (! is_file($indexPath)) {
            self::prepareTarget($indexPath);
            $indexOk = @file_put_contents($indexPath, '<!doctype html><title>403</title>') !== false;
            self::hardenFile($indexPath);
        }

        return [
            'directory' => $directory,
            'htaccess' => $htaccessOk,
            'index' => $indexOk,
            'nginx' => self::buildNginxFragment($directory),
        ];
    }

    /**
     * 当前环境是否已对目标目录存在有效加固（.htaccess 标记检测，供健康检查用）
     *
     * @param  string  $directory  待检查目录
     * @return bool 存在带标记的 .htaccess 时为 true
     */
    public static function isProtected(string $directory): bool
    {
        $htaccessPath = rtrim($directory, DIRECTORY_SEPARATOR).'/'.'.htaccess';

        return is_file($htaccessPath)
            && str_contains((string) file_get_contents($htaccessPath), self::HTACCESS_MARKER);
    }

    /* ---------------------------------------------------------------- 内部实现 */

    /**
     * 生成 Apache .htaccess 标记块
     *
     * @return string 字符串结果
     */
    private static function buildHtaccessBlock(): string
    {
        $extensions = 'php|php3|php4|php5|php7|php8|phtml|phar|pht|cgi|pl|py|jsp|asp|aspx|sh|exe|com|bat|cmd';

        return self::HTACCESS_MARKER."\n"
            ."# 目标：目录内文件可访问（下载）但绝不可被服务器执行\n"
            ."Options -Indexes -ExecCGI\n"
            ."<IfModule mod_php.c>\n    php_flag engine off\n</IfModule>\n"
            ."<IfModule mod_php7.c>\n    php_flag engine off\n</IfModule>\n"
            ."<FilesMatch \"\\.(".$extensions.")$\">\n"
            ."    <IfModule mod_authz_core.c>\n        Require all denied\n    </IfModule>\n"
            ."    <IfModule !mod_authz_core.c>\n        Order allow,deny\n        Deny from all\n    </IfModule>\n"
            ."    SetHandler none\n    SetHandler default-handler\n"
            ."</FilesMatch>\n"
            ."<FilesMatch \"\\.(docx|docm|xlsx|xlsm|pptx|csv)$\">\n"
            ."    <IfModule mod_headers.c>\n"
            ."        Header set Content-Disposition \"attachment\"\n"
            ."        Header set X-Content-Type-Options \"nosniff\"\n"
            ."    </IfModule>\n"
            ."</FilesMatch>\n"
            ."# end zxf-utils Office FileGuard";
    }

    /**
     * 生成等效 nginx 配置片段（FileGuard 无法直接写入服务器配置，交运维粘贴）
     *
     * @param  string  $directory  目录路径
     * @return string 字符串结果
     */
    private static function buildNginxFragment(string $directory): string
    {
        $location = rtrim($directory, DIRECTORY_SEPARATOR);

        return '# nginx：粘贴进对应 server {} 后 nginx -t && nginx -s reload'."\n"
            ."location ^~ {$location}/ {\n"
            ."    # 禁止任何脚本引擎解析该目录\n"
            ."    location ~* \\.(php[0-9]?|phtml|phar|pht|cgi|pl|py|jsp|asp|sh|exe)$ {\n"
            ."        deny all;\n"
            ."        return 403;\n"
            ."    }\n"
            ."    # Office 文档强制下载且禁止 MIME 嗅探\n"
            ."    location ~* \\.(docx|docm|xlsx|xlsm|pptx|csv)$ {\n"
            ."        types { application/octet-stream docx docm xlsx xlsm pptx; text/csv csv; }\n"
            ."        default_type application/octet-stream;\n"
            ."        add_header Content-Disposition \"attachment\";\n"
            ."        add_header X-Content-Type-Options \"nosniff\";\n"
            ."    }\n"
            ."    autoindex off;\n"
            ."}";
    }

    /**
     * 目录不存在时的保守绝对化（防 ../ 逃逸后误判豁免）
     *
     * @param  string  $directory  目录路径
     * @return string 字符串结果
     */
    private static function absFallback(string $directory): string
    {
        $base = str_contains($directory, ':') || str_starts_with($directory, '/')
            ? $directory
: (getcwd() ?: '.').'/'.$directory;
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $base)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        return '/'.implode('/', $parts);
    }
}
