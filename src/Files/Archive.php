<?php

declare(strict_types=1);

namespace zxf\Utils\Files;

use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * ZIP 归档压缩解压工具
 *
 * 封装 PHP ZipArchive 扩展，提供链式 API 进行压缩包创建、文件添加、
 * 解压、密码保护和注释管理等操作。
 *
 * @package Files
 * @version 1.0.0
 * @license MIT
 */
class Archive
{
    private ?ZipArchive $zip = null;

    private string $file = '';

    /**
     * 创建或打开一个 ZIP 文件
     *
     * @param string $file   ZIP 文件路径
     * @param bool   $create 不存在时是否创建（默认 true）
     * @return static
     */
    public static function open(string $file, bool $create = true): static
    {
        if ($file === '' || str_contains($file, "\0")) {
            throw new InvalidArgumentException('ZIP 文件路径非法');
        }
        $instance = new static();
        $instance->zip = new ZipArchive();
        $instance->file = $file;

        $flags = $create ? ZipArchive::CREATE | ZipArchive::OVERWRITE : 0;
        if ($instance->zip->open($file, $flags) !== true) {
            throw new RuntimeException("无法打开 ZIP 文件: {$file}");
        }

        return $instance;
    }

    /**
     * 添加单个文件到压缩包
     *
     * @param string      $path     源文件路径
     * @param string|null $localName 压缩包内的路径名（默认使用文件名）
     * @return static
     */
    public function addFile(string $path, ?string $localName = null): static
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException("文件不存在: {$path}");
        }
        $name = $localName ?? basename($path);
        self::assertSafeLocalName($name);
        $this->zip->addFile($path, $name);
        return $this;
    }

    /**
     * 添加字符串内容作为压缩包内的文件
     *
     * @param string $localName 压缩包内的路径名
     * @param string $content   文件内容
     * @return static
     */
    public function addString(string $localName, string $content): static
    {
        self::assertSafeLocalName($localName);
        $this->zip->addFromString($localName, $content);
        return $this;
    }

    /**
     * 递归添加整个目录到压缩包
     *
     * @param string $directory 源目录路径
     * @param string $prefix    压缩包内的前缀路径
     * @return static
     */
    public function addDirectory(string $directory, string $prefix = ''): static
    {
        if (!is_dir($directory)) {
            throw new InvalidArgumentException("目录不存在: {$directory}");
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        $baseLen = strlen(rtrim($directory, '/\\'));
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), $baseLen);
            $relative = ltrim(str_replace(['\\', '/'], '/', $relative), '/');
            $localName = $prefix ? rtrim($prefix, '/') . '/' . $relative : $relative;
            self::assertSafeLocalName($localName);

            if ($file->isDir()) {
                $this->zip->addEmptyDir($localName);
            } else {
                $this->zip->addFile($file->getPathname(), $localName);
            }
        }

        return $this;
    }

    /**
     * 设置压缩包密码（加密）
     *
     * @param string $password 密码
     * @return static
     */
    public function setPassword(string $password): static
    {
        $this->zip->setPassword($password);
        return $this;
    }

    /**
     * 设置压缩包注释
     *
     * 写入 ZIP 归档级的注释（显示在压缩软件的文件属性中），不是单个条目的注释；
     * 需在 close() 之前调用才会随归档一起保存，返回自身以支持链式调用。
     *
     * @param string $comment 注释内容
     * @return static 当前实例，便于链式调用
     */
    public function setComment(string $comment): static
    {
        $this->zip->setArchiveComment($comment);
        return $this;
    }

    /**
     * 关闭并保存压缩包
     */
    public function close(): void
    {
        if ($this->zip !== null) {
            $this->zip->close();
            $this->zip = null;
        }
    }

    /**
     * 解压整个压缩包到指定目录
     *
     * 内置 Zip Slip 路径穿越、危险扩展名、符号链接条目与压缩包炸弹防护。
     *
     * @param string      $destination 目标目录
     * @param string|null $password    解压密码（如有）
     * @param array       $options     可选安全配置：
     *                                 - deny_dangerous_ext: 拒绝脚本/可执行文件条目（默认 true）
     *                                 - allowed_extensions: 允许的扩展名白名单（小写，不带点）
     *                                 - max_total_size: 解压总字节上限（默认 512MB，0 表示不限制）
     * @return array 解压的文件列表
     */
    public function extract(string $destination, ?string $password = null, array $options = []): array
    {
        if ($destination === '' || str_contains($destination, "\0")) {
            throw new InvalidArgumentException('解压目标目录非法');
        }
        if ($password !== null) {
            // 注意：PHP ZipArchive 的 setPassword() 仅对 ZipCrypto/WinZip AES 加密有效，
            // 且 extractTo() 会按条目自动解密；若密码错误解压出的内容将是损坏的。
            // 这里仅设置密码，真正的校验在解压失败时由调用方自行判断。
            $this->zip->setPassword($password);
        }

        if (!is_dir($destination) && !@mkdir($destination, 0755, true) && !is_dir($destination)) {
            throw new RuntimeException('无法创建解压目标目录: ' . $destination);
        }
        $baseDir = realpath($destination);
        if ($baseDir === false) {
            throw new RuntimeException('无法解析目标目录: ' . $destination);
        }
        $baseDir = rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        $files = [];
        $denyDangerous = (bool) ($options['deny_dangerous_ext'] ?? true);
        $allowedExt = $options['allowed_extensions'] ?? null;
        $allowedExt = is_array($allowedExt) && $allowedExt !== []
            ? array_map(static fn ($v): string => strtolower(ltrim((string) $v, '.')), $allowedExt)
            : null;
        $maxTotalSize = (int) ($options['max_total_size'] ?? 536870912);
        $totalSize = 0;

        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            // getNameIndex() 在读取失败时返回 false，直接参与字符串运算会触发 TypeError
            $name = $this->zip->getNameIndex($i);
            if ($name === false) {
                throw new RuntimeException("无法读取压缩包内第 {$i} 个条目的名称");
            }
            self::assertSafeLocalName($name);

            $stat = $this->zip->statIndex($i);
            if ($stat !== false && isset($stat['external_attributes'])
                && ((($stat['external_attributes'] >> 16) & 0170000) === 0120000)) {
                throw new RuntimeException('压缩包包含符号链接条目，拒绝解压: ' . $name);
            }
            if ($denyDangerous && \zxf\Utils\Security\UploadGuard::isDangerousExtension($name)) {
                throw new RuntimeException('压缩包包含可执行或脚本文件，拒绝解压: ' . $name);
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($allowedExt !== null && $ext !== '' && !in_array($ext, $allowedExt, true)) {
                throw new RuntimeException(sprintf('压缩包包含不允许的扩展名 "%s": "%s"', $ext, $name));
            }
            if ($stat !== false && isset($stat['size'])) {
                $totalSize += (int) $stat['size'];
                if ($maxTotalSize > 0 && $totalSize > $maxTotalSize) {
                    throw new RuntimeException('压缩包解压后总大小超过安全上限，疑似压缩包炸弹');
                }
            }
            $files[] = $name;
        }

        if (!$this->zip->extractTo($destination)) {
            throw new RuntimeException('ZIP 文件解压失败: ' . $destination);
        }
        return $files;
    }

    /**
     * 校验压缩包条目名必须为安全的相对路径（Zip Slip 防护）
     */
    private static function assertSafeLocalName(string $name): void
    {
        // 同时按 "/" 与 "\" 切分：Windows 下反斜杠同样是目录分隔符，
        // 只按 "/" 切分会让 "..\..\evil.exe" 绕过校验。
        if ($name === '' || str_contains($name, "\0")
            || str_starts_with($name, '/') || str_starts_with($name, '\\')
            || preg_match('#^[A-Za-z]:#', $name) === 1) {
            throw new RuntimeException('压缩包内含非法路径，拒绝处理以防路径穿越: ' . $name);
        }

        $resolved = [];
        foreach (preg_split('#[\\\\/]+#', $name) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($resolved === []) {
                    throw new RuntimeException('压缩包内含非法路径，拒绝处理以防路径穿越: ' . $name);
                }
                array_pop($resolved);
                continue;
            }
            $resolved[] = $part;
        }
        if ($resolved === []) {
            throw new RuntimeException('压缩包内含非法路径，拒绝处理以防路径穿越: ' . $name);
        }
    }

    /**
     * 获取压缩包内的文件列表
     *
     * @return string[]
     */
    public function list(): array
    {
        $files = [];
        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            // getNameIndex() 失败时返回 false，跳过以保证返回值是 string[]
            $name = $this->zip->getNameIndex($i);
            if ($name !== false) {
                $files[] = $name;
            }
        }
        return $files;
    }

    /**
     * 读取压缩包内指定文件的内容
     *
     * @param string $localName 压缩包内的文件名
     * @return string|false
     */
    public function read(string $localName): string|false
    {
        return $this->zip->getFromName($localName);
    }

    /**
     * 快捷压缩文件或目录
     *
     * @param string       $zipFile     输出 ZIP 文件路径
     * @param string|array $source      源文件或目录（字符串或数组）
     * @param string|null  $password    加密密码
     * @return string 生成的 ZIP 文件路径
     */
    public static function compress(string $zipFile, string|array $source, ?string $password = null): string
    {
        $archive = self::open($zipFile);
        if ($password !== null) {
            $archive->setPassword($password);
        }

        foreach ((array) $source as $path) {
            if (is_dir($path)) {
                $archive->addDirectory($path);
            } elseif (is_file($path)) {
                $archive->addFile($path);
            }
        }

        $archive->close();
        return $zipFile;
    }

    /**
     * 快捷解压文件
     *
     * 以只读方式打开已有 ZIP（不会新建），把全部条目解压到 $destination
     * 并返回条目名列表；解压过程包含 Zip Slip 路径穿越校验，遇到越界路径
     * 会抛异常并中止。完成后自动关闭归档句柄。
     *
     * @param string      $zipFile     ZIP 文件路径
     * @param string      $destination 目标目录
     * @param string|null $password    解压密码
     * @return array 解压的文件列表（压缩包内的原始条目名）
     *
     * @throws RuntimeException ZIP 无法打开、条目名非法或解压失败时抛出
     */
    public static function decompress(string $zipFile, string $destination, ?string $password = null, array $options = []): array
    {
        $archive = self::open($zipFile, false);
        $files = $archive->extract($destination, $password, $options);
        $archive->close();
        return $files;
    }

    /**
     * 析构时自动关闭并保存压缩包，释放 ZipArchive 资源
     */
    public function __destruct()
    {
        $this->close();
    }
}
