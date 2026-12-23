<?php

/**
 * ============================================================================
 * Office 导出与临时文件自动清理器
 * ============================================================================
 *
 * 防止长期运行的服务器因导出/导入落盘文件不断累积而把磁盘打满：
 * - 按修改时间（TTL）自动清理过期文件；
 * - 按文件数量与总字节数配额清理最旧文件；
 * - 支持 register() 挂接 PHP shutdown 钩子，请求结束自动执行；
 * - 严格限制在指定业务目录内，不递归、不删软链、不删 .htaccess / index.html、
 *   不触碰系统关键目录（复用 FileGuard::assertSafeTarget）。
 *
 * @package     zxf\Utils\Office
 */

declare(strict_types=1);

namespace zxf\Utils\Office;

/**
 * 文件自动清理器
 *
 * 典型用法：
 * ```php
 * use zxf\Utils\Office\FileCleaner;
 *
 * // 方式一：请求结束自动清理（推荐放入入口/导出控制器初始化）
 * FileCleaner::register('/data/www/storage/exports', [
 *     'max_age' => 86400, 'max_files' => 500, 'max_bytes' => 524288000,
 * ]);
 *
 * // 方式二：定时任务或导出后立即执行
 * $result = FileCleaner::clean('/data/www/storage/exports', ['dry_run' => true]);
 * ```
 */
final class FileCleaner
{
    /** @var int 默认文件最长保留时间（24 小时，秒） */
    public const DEFAULT_MAX_AGE = 86400;

    /** @var int 默认最多保留文件数 */
    public const DEFAULT_MAX_FILES = 500;

    /** @var int 默认目录最大占用字节数（500MB） */
    public const DEFAULT_MAX_BYTES = 524288000;

    /** @var int 单次调用最多删除文件数（硬上限） */
    public const DEFAULT_MAX_DELETE = 200;

    /** @var int 单次调用允许的最大删除数（防误删风暴） */
    public const HARD_MAX_DELETE = 1000;

    /** @var int 单次扫描文件硬上限，防止超大目录导致内存暴涨 */
    public const HARD_MAX_SCAN = 20000;

    /** @var array<int,string> 受保护文件：即使过期也不删除 */
    public const PROTECTED_NAMES = ['.htaccess', 'index.html'];

    /** @var array<string,array<string,mixed>> 已注册的清理任务（按目录去重） */
    private static array $registrations = [];

    /** @var bool 是否已挂载 shutdown 钩子 */
    private static bool $hookRegistered = false;

    /**
     * 清理指定目录中的过期/超额文件
     *
     * 所有可选参数（$options）：
     * - max_age：int 保留秒数，默认 86400；0 表示不按过期时间清理
     * - max_files：int 最多保留文件数，默认 500；0 表示不限制数量
     * - max_bytes：int 最多保留总字节数，默认 524288000；0 表示不限制体积
     * - max_delete：int 单次最多删除数，默认 200，内部钳制到 1~1000
     * - extensions：array<int,string> 仅清理这些后缀（如 ['xlsx','docx']，不区分大小写）；
     *               空数组表示清理目录中全部普通文件
     * - dry_run：bool 默认 false；true 仅统计不实际删除
     * - recursive：bool 默认 false；true 时遍历子目录（仍拒绝软链与系统目录）
     *
     * @param  string               $directory  业务目录（系统关键目录会被拒绝）
     * @param  array<string,mixed>  $options    清理策略，见上方枚举
     * @return array{deleted:int,freed_bytes:int,scanned:int,remaining:int,remaining_bytes:int,dry_run:bool,deleted_files:array<int,string>} 清理统计
     * @throws \RuntimeException 目录非法、为软链或位于系统关键目录时
     *
     * @example FileCleaner::clean('/data/www/storage/exports', ['max_age' => 3600, 'dry_run' => true])
     * @scenario 定时任务每日清理，或导出目录写入后按配额自动收缩
     */
    /**
     * 清理指定目录中的过期/超额文件
     *
     * 所有可选参数（$options）：
     * - max_age：int 保留秒数，默认 86400；0 表示不按过期时间清理
     * - max_files：int 最多保留文件数，默认 500；0 表示不限制数量
     * - max_bytes：int 最多保留总字节数，默认 524288000；0 表示不限制体积
     * - max_delete：int 单次最多删除数，默认 200，内部钳制到 1~1000
     * - extensions：array<int,string> 仅清理这些后缀（如 ['xlsx','docx']，不区分大小写）；
     *               空数组表示清理目录中全部普通文件
     * - dry_run：bool 默认 false；true 仅统计不实际删除
     * - recursive：bool 默认 false；true 时遍历子目录（仍拒绝软链与系统目录）
     *
     * @param  string               $directory  业务目录（系统关键目录会被拒绝）
     * @param  array<string,mixed>  $options    清理策略，见上方枚举
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `max_age`（int，默认 86400）：文件保留秒数，0 表示不按时间清理
     *   - `max_files`（int，默认 500）：最多保留文件数，0 不限
     *   - `max_bytes`（int，默认 524288000）：目录最大占用字节数，0 不限
     *   - `max_delete`（int，默认 200）：单次最多删除文件数（硬上限 1000）
     *   - `extensions`（array<int,string>，默认 []）：仅清理指定后缀（不区分大小写），空数组表示全部
     *   - `dry_run`（bool，默认 false）：仅统计不实际删除
     *   - `recursive`（bool，默认 false）：是否递归子目录，默认仅顶层
     *
     * @return array{deleted:int,freed_bytes:int,scanned:int,remaining:int,remaining_bytes:int,dry_run:bool,deleted_files:array<int,string>} 清理统计
     * @throws \RuntimeException 目录非法、为软链或位于系统关键目录时
     *
     * @example FileCleaner::clean('/data/www/storage/exports', ['max_age' => 3600, 'dry_run' => true])
     * @scenario 定时任务每日清理，或导出目录写入后按配额自动收缩
     */
    public static function clean(string $directory, array $options = []): array
    {
        $base = self::assertCleanableDirectory($directory);
        $maxAge = max(0, (int) ($options['max_age'] ?? self::DEFAULT_MAX_AGE));
        $maxFiles = max(0, (int) ($options['max_files'] ?? self::DEFAULT_MAX_FILES));
        $maxBytes = max(0, (int) ($options['max_bytes'] ?? self::DEFAULT_MAX_BYTES));
        $maxDelete = min(self::HARD_MAX_DELETE, max(1, (int) ($options['max_delete'] ?? self::DEFAULT_MAX_DELETE)));
        $extensions = self::normalizeExtensions($options['extensions'] ?? []);
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $recursive = (bool) ($options['recursive'] ?? false);

        $files = self::collectFiles($base, $extensions, $recursive);
        // 按修改时间升序：最旧优先，保证配额清理总是淘汰最老文件
        usort($files, static fn (array $a, array $b): int => $a['mtime'] <=> $b['mtime']);

        $now = time();
        $toDelete = [];
        $protectedCount = 0;
        $protectedBytes = 0;
        foreach ($files as $file) {
            if ($maxAge > 0 && $now - $file['mtime'] >= $maxAge) {
                $toDelete[$file['path']] = true;
            } else {
                $protectedCount++;
                $protectedBytes += $file['size'];
            }
        }

        // 过期清理后仍超配额时，继续从剩余最旧文件淘汰，直到达标或触及单次删除上限
        $remainingCount = $protectedCount;
        $remainingBytes = $protectedBytes;
        foreach ($files as $file) {
            if (isset($toDelete[$file['path']]) || count($toDelete) >= $maxDelete) {
                continue;
            }
            $overQuota = ($maxFiles > 0 && $remainingCount > $maxFiles)
                || ($maxBytes > 0 && $remainingBytes > $maxBytes);
            if (! $overQuota) {
                break;
            }
            $toDelete[$file['path']] = true;
            $remainingCount--;
            $remainingBytes -= $file['size'];
        }

        $deleted = 0;
        $freedBytes = 0;
        $deletedFiles = [];
        foreach ($files as $file) {
            if (! isset($toDelete[$file['path']])) {
                continue;
            }
            if ($deleted >= $maxDelete) {
                break;
            }
            if (! $dryRun && ! @unlink($file['path'])) {
                continue; // 删除失败（如被占用）不中断整体清理
            }
            $deleted++;
            $freedBytes += $file['size'];
            $deletedFiles[] = $file['path'];
        }

        return [
            'deleted' => $deleted,
            'freed_bytes' => $freedBytes,
            'scanned' => count($files),
            'remaining' => count($files) - $deleted,
            'remaining_bytes' => array_sum(array_column($files, 'size')) - $freedBytes,
            'dry_run' => $dryRun,
            'deleted_files' => $deletedFiles,
        ];
    }

    /**
     * 注册请求结束时的自动清理任务（同目录幂等）
     *
     * 参数与 clean() 完全一致，见 clean() 的 $options 枚举。
     *
     * @param  string               $directory  业务目录
     * @param  array<string,mixed>  $options    清理策略
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `max_age`（int，默认 86400）：文件保留秒数，0 表示不按时间清理
     *   - `max_files`（int，默认 500）：最多保留文件数，0 不限
     *   - `max_bytes`（int，默认 524288000）：目录最大占用字节数，0 不限
     *   - `max_delete`（int，默认 200）：单次最多删除文件数（硬上限 1000）
     *   - `extensions`（array<int,string>，默认 []）：仅清理指定后缀（不区分大小写），空数组表示全部
     *   - `dry_run`（bool，默认 false）：仅统计不实际删除
     *   - `recursive`（bool，默认 false）：是否递归子目录，默认仅顶层
     *
     */
    public static function register(string $directory, array $options = []): void
    {
        self::assertCleanableDirectory($directory);
        $key = realpath($directory) ?: $directory;
        self::$registrations[$key] = ['directory' => $directory, 'options' => $options];
        if (! self::$hookRegistered) {
            self::$hookRegistered = true;
            register_shutdown_function(static function (): void {
                $tasks = self::$registrations;
                self::$registrations = [];
                foreach ($tasks as $task) {
                    try {
                        self::clean($task['directory'], $task['options']);
                    } catch (\Throwable) {
                        // shutdown 阶段不得抛异常中断响应
                    }
                }
            });
        }
    }

    /**
     * 取消全部已注册的 shutdown 自动清理任务（测试与特殊流程使用）
     */
    public static function unregister(): void
    {
        self::$registrations = [];
    }

    /**
     * 查询目录当前可用磁盘字节数
     *
     * @param  string       $directory  目录（不存在时向上查找最近的父目录）
     * @return int|false 可用字节数（向下取整）；文件系统不支持时返回 false
     */
    public static function freeSpace(string $directory): int|false
    {
        $probe = $directory;
        while ($probe !== '' && ! is_dir($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
        }
        $free = $probe !== '' ? @disk_free_space($probe) : false;

        return $free === false ? false : (int) floor($free);
    }

    /* ---------------------------------------------------------------- 内部实现 */

    /**
     * 校验目录安全：拒绝系统目录、NUL、软链
     *
     * @param  string  $directory  目录路径
     * @return string 字符串结果
     */
    private static function assertCleanableDirectory(string $directory): string
    {
        if ($directory === '' || str_contains($directory, "\0")) {
            throw new \RuntimeException('清理目录非法（空或包含 NUL 字节）');
        }
        if (is_link($directory)) {
            throw new \RuntimeException("拒绝清理符号链接目录：{$directory}");
        }
        FileGuard::assertSafeTarget(rtrim($directory, '/\\').DIRECTORY_SEPARATOR.'.cleaner-sentinel');

        return rtrim($directory, '/\\');
    }

    /**
     * 规范化后缀白名单为小写无点形式
     *
     * @param  mixed  $extensions  后缀数组
     * @return array<int,string>
     */
    private static function normalizeExtensions(mixed $extensions): array
    {
        if (! is_array($extensions)) {
            return [];
        }
        $normalized = [];
        foreach ($extensions as $extension) {
            if (is_string($extension) && $extension !== '') {
                $normalized[] = strtolower(ltrim($extension, '.'));
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * 收集目录内可清理的普通文件（不含软链与受保护文件）
     *
     * @param  array<int,string>  $extensions
     * @param  string  $base  参数 base
     * @param  bool  $recursive  是否递归
     * @return array<int,array{path:string,size:int,mtime:int}>
     */
    private static function collectFiles(string $base, array $extensions, bool $recursive): array
    {
        $result = [];
        $iterator = $recursive
            ? new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            )
: new \DirectoryIterator($base);

        foreach ($iterator as $entry) {
            if (! $entry->isFile() || $entry->isLink()) {
                continue;
            }
            $name = $entry->getFilename();
            if (in_array($name, self::PROTECTED_NAMES, true)) {
                continue;
            }
            if ($extensions !== [] && ! in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $extensions, true)) {
                continue;
            }
            $size = (int) $entry->getSize();
            $mtime = (int) $entry->getMTime();
            if ($size < 0 || $mtime < 0) {
                continue;
            }
            $result[] = ['path' => $entry->getPathname(), 'size' => $size, 'mtime' => $mtime];
            if (count($result) >= self::HARD_MAX_SCAN) {
                break;
            }
        }

        return $result;
    }
}
