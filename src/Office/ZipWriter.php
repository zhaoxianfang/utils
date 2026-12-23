<?php

/**
 * ============================================================================
 * Office 共享纯内存 ZIP 打包器（零临时文件、零 ext-zip 依赖）
 * ============================================================================
 *
 * 以纯 PHP 在内存中直接构造符合 PKZIP APPNOTE 与 OPC 规范的 OOXML 包：
 * - 全程不调用 tempnam()/ZipArchive，不产生任何服务器临时文件；
 * - 压缩优先使用 zlib deflate（raw deflate），不可用时自动退化为 store；
 * - 统一设置 UTF-8 文件名标志位（bit 11），兼容 Microsoft Office / WPS；
 * - 严格校验条目名、重复名、条目数量与 4GB 边界，防止异常输入产出损坏包。
 *
 * @package     zxf\Utils\Office
 */

declare(strict_types=1);

namespace zxf\Utils\Office;

/**
 * 纯内存 ZIP 归档写入器
 */
final class ZipWriter
{
    /** @var int 本地文件头签名 */
    private const LOCAL_HEADER_SIG = 0x04034B50;

    /** @var int 中央目录头签名 */
    private const CENTRAL_HEADER_SIG = 0x02014B50;

    /** @var int 中央目录结束记录签名 */
    private const EOCD_SIG = 0x06054B50;

    /** @var int 通用标志位：UTF-8 条目名 */
    private const FLAG_UTF8 = 0x0800;

    /** @var int 压缩方法：存储（不压缩） */
    private const METHOD_STORE = 0;

    /** @var int 压缩方法：deflate */
    private const METHOD_DEFLATE = 8;

    /** @var int ZIP32 单字段上限（4GB - 1） */
    private const MAX_ZIP32_SIZE = 0xFFFFFFFF;

    /** @var int ZIP32 最大条目数 */
    private const MAX_ENTRIES = 0xFFFF;

    /** @var array<int,array{name:string,crc:int,method:int,compressed:string,size:int,csize:int,offset:int}> 已登记条目 */
    private array $entries = [];

    /** @var array<string,true> 已登记条目名索引（防重复） */
    private array $names = [];

    /** @var string 已拼接的本地文件头与压缩数据 */
    private string $body = '';

    /** @var int DOS 格式修改时间 */
    private int $dosTime;

    /** @var int DOS 格式修改日期 */
    private int $dosDate;

    /**
     * 初始化并固定本次归档的 DOS 时间戳
     */
    public function __construct()
    {
        $now = getdate();
        // DOS 日期字段的年份仅支持 1980..2107，越界会写出无法被 Office 打开的 ZIP
        $year = min(2107, max(1980, (int) $now['year']));
        $this->dosTime = ((int) $now['hours'] << 11) | ((int) $now['minutes'] << 5) | (int) floor((int) $now['seconds'] / 2);
        $this->dosDate = (($year - 1980) << 9) | ((int) $now['mon'] << 5) | (int) $now['mday'];
    }

    /**
     * 添加一个部件（压缩后直接追加到内存缓冲区）
     *
     * @param  string  $name  部件路径（如 word/document.xml）
     * @param  string  $data  部件原始字节
     * @throws \InvalidArgumentException 条目名非法或重复时
     * @throws \RuntimeException 超出 ZIP32 容量时
     */
    public function add(string $name, string $data): void
    {
        $name = str_replace('\\', '/', $name);
        if ($name === '' || str_contains($name, "\0") || str_starts_with($name, '/')) {
            throw new \InvalidArgumentException('ZIP 条目名非法：'.$name);
        }
        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new \InvalidArgumentException('ZIP 条目名包含非法路径段：'.$name);
            }
        }
        if (strlen($name) > 0xFFFF) {
            throw new \InvalidArgumentException('ZIP 条目名超过 65535 字节');
        }
        if (isset($this->names[$name])) {
            throw new \InvalidArgumentException('ZIP 条目名重复：'.$name);
        }
        if (count($this->entries) >= self::MAX_ENTRIES) {
            throw new \RuntimeException('ZIP 条目数超过上限（65535）');
        }

        $size = strlen($data);
        $crc = (int) hexdec(sprintf('%08X', crc32($data)));
        [$method, $compressed] = self::compress($data);
        $csize = strlen($compressed);
        $offset = strlen($this->body);

        if ($offset + 30 + strlen($name) + $csize > self::MAX_ZIP32_SIZE) {
            throw new \RuntimeException('ZIP 内容超过 4GB 上限，请拆分导出');
        }

        $this->body .= pack('VvvvvvVVVvv',
            self::LOCAL_HEADER_SIG,
            20,
            self::FLAG_UTF8,
            $method,
            $this->dosTime,
            $this->dosDate,
            $crc,
            $csize,
            $size,
            strlen($name),
            0
        ).$name.$compressed;

        $this->entries[] = [
            'name' => $name,
            'crc' => $crc,
            'method' => $method,
            'compressed' => $compressed,
            'size' => $size,
            'csize' => $csize,
            'offset' => $offset,
        ];
        $this->names[$name] = true;
    }

    /**
     * 生成完整 ZIP 二进制（本地文件区 + 中央目录 + EOCD）
     *
     * @return string 可直接写入或作为 HTTP 响应输出的 ZIP 字节
     * @throws \RuntimeException 中央目录超出 ZIP32 边界时
     */
    public function archive(): string
    {
        $central = '';
        foreach ($this->entries as $entry) {
            $central .= pack('VvvvvvvVVVvvvvvVV',
                self::CENTRAL_HEADER_SIG,
                0x0314,
                20,
                self::FLAG_UTF8,
                $entry['method'],
                $this->dosTime,
                $this->dosDate,
                $entry['crc'],
                $entry['csize'],
                $entry['size'],
                strlen($entry['name']),
                0,
                0,
                0,
                0,
                0,
                $entry['offset']
            ).$entry['name'];
        }
        $cdOffset = strlen($this->body);
        $cdSize = strlen($central);
        $count = count($this->entries);
        if ($cdOffset + $cdSize + 22 > self::MAX_ZIP32_SIZE) {
            throw new \RuntimeException('ZIP 中央目录超过 4GB 上限，请拆分导出');
        }
        $eocd = pack('VvvvvVVv',
            self::EOCD_SIG,
            0,
            0,
            $count,
            $count,
            $cdSize,
            $cdOffset,
            0
        );

        return $this->body.$central.$eocd;
    }

    /**
     * 已登记部件数量
     *
     * @return int 条目数
     */
    public function count(): int
    {
        return count($this->entries);
    }

    /**
     * 已登记部件名列表
     *
     * @return array<int,string> 条目名数组
     */
    public function names(): array
    {
        return array_keys($this->names);
    }

    /**
     * 当前本地文件区字节数（不含中央目录）
     *
     * @return int 字节数
     */
    public function size(): int
    {
        return strlen($this->body);
    }

    /**
     * 清空归档，便于实例复用
     */
    public function reset(): void
    {
        $this->entries = [];
        $this->names = [];
        $this->body = '';
    }

    /**
     * 选择压缩方式并生成 raw deflate 数据
     *
     * @param  string  $data  原始字节
     * @return array{0:int,1:string} [压缩方法, 写入 ZIP 的字节]
     */
    private static function compress(string $data): array
    {
        if ($data !== '' && function_exists('gzcompress')) {
            $zlib = @gzcompress($data, 6);
            // gzcompress 输出为 2 字节 zlib 头 + raw deflate + 4 字节 Adler32 校验
            if (is_string($zlib) && strlen($zlib) > 6) {
                $raw = substr($zlib, 2, -4);
                if ($raw !== false && strlen($raw) < strlen($data)) {
                    return [self::METHOD_DEFLATE, $raw];
                }
            }
        }

        return [self::METHOD_STORE, $data];
    }
}
