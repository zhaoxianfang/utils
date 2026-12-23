<?php

/**
 * ============================================================================
 * Excel VBA 宏静态分析与安全剥离器
 * ============================================================================
 *
 * 纯 PHP 只读静态分析：解析 xl/vbaProject.bin 的 OLE2 复合文档（CFB）与
 * MS-OVBA 压缩流，提取模块名与源码，按危险关键字进行风险分级；绝不执行 VBA、
 * 不调用 COM / shell / eval。另提供 strip() 将 .xlsm 安全剥离为无宏 .xlsx。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use DOMDocument;
use DOMXPath;
use ZipArchive;
use zxf\Utils\Office\Excel\Exception\InvalidFormatException;
use zxf\Utils\Office\FileGuard;
use zxf\Utils\Office\ZipWriter;

/**
 * Excel VBA 宏静态分析与安全剥离器
 *
 * 典型用法：
 * ```php
 * $report = Macro::inspect('/path/report.xlsm');
 * if ($report['risk_level'] === 'high') {
 *     Macro::strip('/path/report.xlsm', '/path/report_clean.xlsx');
 * }
 * ```
 */
final class Macro
{
    /** @var string 宏项目主部件 */
    public const VBA_PROJECT_PART = 'xl/vbaProject.bin';

    /** @var int 单模块源码解压上限（字节） */
    private const MAX_MODULE_SOURCE = 524288;

    /** @var int 单个 vbaProject.bin 解析上限（字节） */
    private const MAX_PROJECT_SIZE = 20971520;

    /** @var array<int,array{level:string,pattern:string,reason:string}> 风险关键字（静态特征） */
    private const RISK_PATTERNS = [
        ['level' => 'high', 'pattern' => '/\b(?:Shell|CreateObject|GetObject|WScript|FileSystemObject|SendKeys|Kill|URLDownloadToFile|CreateProcess|WinExec|Shell\.Application|RegWrite|DeleteFile)\b|\b[A-Z]:\\[^\r\n]*\.(?:exe|bat|cmd|vbs|ps1|scr)\b/i', 'reason' => '外部程序 / 文件系统 / 注册表调用'],
        ['level' => 'high', 'pattern' => '/\b(?:Environ|CallByName|Execute|Eval|Run|ExecuteExcel4Macro|Application\.Run)\s*\(/i', 'reason' => '动态执行或环境变量读取'],
        ['level' => 'high', 'pattern' => '/\b(?:MSXML2|WinHttp|ADODB\.Stream|XMLHTTP|ServerXMLHTTP)\b/i', 'reason' => '网络外带 / 远程取数'],
        ['level' => 'medium', 'pattern' => '/\b(?:Auto_Open|Auto_Exec|Workbook_Open|Workbook_Activate|Workbook_BeforeClose|Document_Open|Worksheet_Change|Worksheet_SelectionChange)\b/i', 'reason' => '自动触发入口（打开/关闭/编辑事件）'],
        ['level' => 'medium', 'pattern' => '/\b(?:Open\s+[^\r\n]*\s+For\s+(?:Binary|Output|Append|Random)|Write\s+#|Print\s+#|Put\s+#)\b/i', 'reason' => '文件读写语句'],
    ];

    /**
     * 只读检查表格文件的宏信息、模块源码摘要与风险分级
     *
     * @param  string  $filePath  .xlsx / .xlsm 文件路径
     * @param  array<string,mixed>  $options  可选：include_source（默认 false）、security（Security 实例或选项数组）
     * @return array<string,mixed> 检查报告
     */
    public static function inspect(string $filePath, array $options = []): array
    {
        $security = ($options['security'] ?? null) instanceof Security
            ? $options['security']
            : new Security([
                'reject_macros' => false,
                'reject_embedded' => false,
                'reject_dangerous_formulas' => false,
                'reject_external_links' => false,
            ] + (is_array($options['security'] ?? null) ? $options['security'] : []));

        $zip = $security->open($filePath);
        try {
            $vbaData = $security->readOrNull($zip, self::VBA_PROJECT_PART);
            if ($vbaData === null || $vbaData === '') {
                return [
                    'has_macro' => false,
                    'risk_level' => 'none',
                    'vba_project' => null,
                    'modules' => [],
                    'indicators' => [],
                    'summary' => '未检测到 VBA 宏项目',
                ];
            }
            $report = self::analyzeProject($vbaData, (bool) ($options['include_source'] ?? false));
            $report['vba_project'] = [
                'part' => self::VBA_PROJECT_PART,
                'size' => strlen($vbaData),
                'sha256' => hash('sha256', $vbaData),
            ];

            return $report;
        } finally {
            $zip->close();
        }
    }

    /**
     * 将含宏 .xlsm 安全剥离为无宏 .xlsx（不修改源文件）
     *
     * 清除 vbaProject.bin、宏签名及 Content_Types / workbook.xml.rels 中的宏引用，
     * 并把工作簿主部件内容类型改写为标准 .xlsx；输出文件按 FileGuard 设为 0444 只读。
     *
     * @param  string  $source  源 .xlsm 文件
     * @param  string  $target  目标 .xlsx 文件
     * @return string 实际写入路径
     */
    public static function strip(string $source, string $target): string
    {
        $security = new Security([
            'reject_macros' => false,
            'reject_embedded' => false,
            'reject_dangerous_formulas' => false,
            'reject_external_links' => false,
        ]);
        $zip = $security->open($source);
        try {
            $writer = new ZipWriter;
            $macroRels = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if (! is_array($stat)) {
                    continue;
                }
                $name = (string) $stat['name'];
                if (preg_match('#(^|/)vbaProject(?:Signature)?\.bin$#i', $name) === 1) {
                    continue;
                }
                $data = $security->read($zip, $name, 104857600);
                if ($name === '[Content_Types].xml') {
                    $data = self::rewriteContentTypes($data);
                } elseif ($name === 'xl/_rels/workbook.xml.rels') {
                    $data = self::rewriteWorkbookRels($data, $macroRels);
                }
                $writer->add($name, $data);
            }
            $binary = $writer->archive();
        } finally {
            $zip->close();
        }
        try {
            FileGuard::writeReadOnly($target, $binary);
        } catch (\RuntimeException $exception) {
            throw new InvalidFormatException($exception->getMessage(), 0, $exception);
        }
        unset($binary);

        return $target;
    }

    /**
     * 分析 vbaProject.bin 的模块、源码与风险
     *
     * @param  string  $projectBin  vbaProject.bin 原始字节
     * @param  bool  $includeSource  是否返回模块源码
     * @return array<string,mixed>
     */
    private static function analyzeProject(string $projectBin, bool $includeSource): array
    {
        $streams = self::readCfbStreams($projectBin);
        $dirStream = $streams['VBA/dir'] ?? '';
        $modules = self::parseDirModules($dirStream);
        $indicators = [];
        $riskLevel = 'none';
        $rank = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];
        $parsedModules = [];

        foreach ($modules as $module) {
            $streamName = 'VBA/'.$module['stream'];
            $stream = $streams[$streamName] ?? '';
            $source = '';
            if ($stream !== '' && $module['text_offset'] >= 0) {
                $compressed = substr($stream, $module['text_offset']);
                $source = self::decompressVba($compressed, self::MAX_MODULE_SOURCE);
            }
            $moduleIndicators = self::scanSource($source);
            foreach ($moduleIndicators as $indicator) {
                $indicator['module'] = $module['name'];
                $indicators[] = $indicator;
                if ($rank[$indicator['level']] > $rank[$riskLevel]) {
                    $riskLevel = $indicator['level'];
                }
            }
            $entry = [
                'name' => $module['name'],
                'stream' => $module['stream'],
                'type' => $module['type'],
                'source_length' => strlen($source),
                'indicator_count' => count($moduleIndicators),
            ];
            if ($includeSource) {
                $entry['source'] = $source;
            }
            $parsedModules[] = $entry;
        }

        // 即使 dir 流解析失败，存在 vbaProject.bin 本身也至少视为 low 风险
        if ($riskLevel === 'none') {
            $riskLevel = 'low';
        }

        return [
            'has_macro' => true,
            'risk_level' => $riskLevel,
            'modules' => $parsedModules,
            'indicators' => $indicators,
            'summary' => sprintf('检测到 %d 个 VBA 模块，风险等级：%s，命中 %d 项静态特征', count($parsedModules), $riskLevel, count($indicators)),
        ];
    }

    /**
     * 静态扫描 VBA 源码中的风险特征
     *
     * @param  string  $source  VBA 源码
     * @return array<int,array{level:string,reason:string,keyword:string}>
     */
    private static function scanSource(string $source): array
    {
        if ($source === '') {
            return [];
        }
        // 去掉注释行，避免注释中的说明文字造成误报
        $lines = preg_split('/\r\n|\r|\n/', $source) ?: [];
        $codeLines = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || str_starts_with($trimmed, "'")) {
                continue;
            }
            $codeLines[] = $line;
        }
        $code = implode("\n", $codeLines);
        $hits = [];
        foreach (self::RISK_PATTERNS as $rule) {
            if (preg_match_all($rule['pattern'], $code, $matches) > 0) {
                $hits[] = [
                    'level' => $rule['level'],
                    'reason' => $rule['reason'],
                    'keyword' => $matches[0][0],
                ];
            }
        }

        return $hits;
    }

    /**
     * 解析 OLE2 复合文档（CFB），提取各流路径 => 字节内容
     *
     * @param  string  $data  vbaProject.bin 内容
     * @return array<string,string> 流路径 => 内容
     */
    private static function readCfbStreams(string $data): array
    {
        if (strlen($data) < 512 || substr($data, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            return [];
        }
        $sectorShift = unpack('v', substr($data, 30, 2))[1] ?? 9;
        $miniSectorShift = unpack('v', substr($data, 32, 2))[1] ?? 6;
        if ($sectorShift < 7 || $sectorShift > 12 || $miniSectorShift < 3 || $miniSectorShift > 8) {
            return [];
        }
        $sectorSize = 1 << $sectorShift;
        $miniSectorSize = 1 << $miniSectorShift;
        $numFatSectors = unpack('V', substr($data, 44, 4))[1] ?? 0;
        $firstDirSector = unpack('V', substr($data, 48, 4))[1] ?? 0xFFFFFFFE;
        $miniCutoff = unpack('V', substr($data, 56, 4))[1] ?? 4096;
        $firstMiniFatSector = unpack('V', substr($data, 60, 4))[1] ?? 0xFFFFFFFE;
        $numMiniFatSectors = unpack('V', substr($data, 64, 4))[1] ?? 0;
        $firstDifatSector = unpack('V', substr($data, 68, 4))[1] ?? 0xFFFFFFFE;
        $numDifatSectors = unpack('V', substr($data, 72, 4))[1] ?? 0;

        // 1) 收集 DIFAT 链中的 FAT 扇区号；限制 FAT 扇区总量，防止畸形头部把 FAT 表放大到 GB 级内存
        $maxFatSectors = 1024;
        $fatSectorIds = [];
        for ($i = 0; $i < 109 && $i < $numFatSectors && count($fatSectorIds) < $maxFatSectors; $i++) {
            $fatSectorIds[] = unpack('V', substr($data, 76 + $i * 4, 4))[1];
        }
        $difatSector = $firstDifatSector;
        $entriesPerSector = intdiv($sectorSize, 4);
        $seenDifat = [];
        for ($step = 0; $step < min($numDifatSectors, 1024)
            && $difatSector < 0xFFFFFFFA
            && count($fatSectorIds) < $maxFatSectors; $step++) {
            if (isset($seenDifat[$difatSector])) {
                break;
            }
            $seenDifat[$difatSector] = true;
            $sectorData = self::readSector($data, $difatSector, $sectorSize);
            if ($sectorData === null) {
                break;
            }
            $values = array_values(unpack('V*', substr($sectorData, 0, ($entriesPerSector - 1) * 4)));
            foreach ($values as $value) {
                if (count($fatSectorIds) >= min($numFatSectors, $maxFatSectors)) {
                    break;
                }
                $fatSectorIds[] = $value;
            }
            $difatSector = unpack('V', substr($sectorData, ($entriesPerSector - 1) * 4, 4))[1];
        }

        // 2) 拼接 FAT 表
        $fat = [];
        foreach ($fatSectorIds as $fatSectorId) {
            if ($fatSectorId >= 0xFFFFFFFA) {
                continue;
            }
            $sectorData = self::readSector($data, $fatSectorId, $sectorSize);
            if ($sectorData === null) {
                continue;
            }
            foreach (array_values(unpack('V*', $sectorData)) as $next) {
                $fat[] = $next;
            }
        }
        if ($fat === []) {
            return [];
        }

        // 3) 读取目录链
        $dirBytes = self::followChain($data, $fat, $firstDirSector, $sectorSize, self::MAX_PROJECT_SIZE);
        $entries = [];
        $entryCount = intdiv(strlen($dirBytes), 128);
        for ($i = 0; $i < $entryCount; $i++) {
            $entry = substr($dirBytes, $i * 128, 128);
            $nameLen = unpack('v', substr($entry, 64, 2))[1] ?? 0;
            $type = ord($entry[66] ?? "\0");
            if ($nameLen < 2 || $nameLen > 64 || ! in_array($type, [1, 2, 5], true)) {
                continue;
            }
            $rawName = substr($entry, 0, $nameLen - 2);
            $name = @mb_convert_encoding($rawName, 'UTF-8', 'UTF-16LE');
            if ($name === false || $name === '') {
                continue;
            }
            $entries[] = [
                'name' => $name,
                'type' => $type,
                'start' => unpack('V', substr($entry, 116, 4))[1] ?? 0,
                'size' => unpack('V', substr($entry, 120, 4))[1] ?? 0,
                'left' => unpack('v', substr($entry, 68, 2))[1] ?? 0xFFFF,
                'right' => unpack('v', substr($entry, 70, 2))[1] ?? 0xFFFF,
                'child' => unpack('v', substr($entry, 72, 2))[1] ?? 0xFFFF,
            ];
        }

        // 4) 构造 mini 流与 miniFAT
        $miniStream = '';
        $miniFat = [];
        foreach ($entries as $entry) {
            if ($entry['type'] === 5) {
                $miniStream = self::followChain($data, $fat, $entry['start'], $sectorSize, self::MAX_PROJECT_SIZE);
                break;
            }
        }
        if ($miniStream !== '' && $firstMiniFatSector < 0xFFFFFFFA && $numMiniFatSectors > 0) {
            $miniFatBytes = self::followChain($data, $fat, $firstMiniFatSector, $sectorSize, self::MAX_PROJECT_SIZE);
            $miniFat = array_values(unpack('V*', substr($miniFatBytes, 0, intdiv(strlen($miniFatBytes), 4) * 4)));
        }

        // 5) 按目录树路径提取全部流（根条目的名称不参与流路径拼接）
        $paths = [];
        $visited = [];
        $walk = static function (int $entryId, string $prefix) use (&$walk, &$paths, &$visited, $entries): void {
            if ($entryId < 0 || $entryId >= count($entries) || $entryId >= 0xFFFFFFFA || isset($visited[$entryId])) {
                return;
            }
            $visited[$entryId] = true;
            $entry = $entries[$entryId];
            $path = $prefix === '' ? $entry['name'] : $prefix.'/'.$entry['name'];
            if ($entry['type'] === 2) {
                $paths[$path] = $entry;
            }
            if ($entry['left'] < 0xFFFF) {
                $walk($entry['left'], $prefix);
            }
            if ($entry['type'] === 1 && $entry['child'] < 0xFFFF) {
                $walk($entry['child'], $path);
            }
            if ($entry['right'] < 0xFFFF) {
                $walk($entry['right'], $prefix);
            }
        };
        $root = $entries[0] ?? null;
        if ($root !== null && $root['type'] === 5) {
            if ($root['left'] < 0xFFFF) {
                $walk($root['left'], '');
            }
            if ($root['child'] < 0xFFFF) {
                $walk($root['child'], '');
            }
            if ($root['right'] < 0xFFFF) {
                $walk($root['right'], '');
            }
        } else {
            $walk(0, '');
        }

        $streams = [];
        foreach ($paths as $path => $entry) {
            $size = (int) $entry['size'];
            if ($size <= 0 || $size > self::MAX_PROJECT_SIZE) {
                continue;
            }
            if ($size < $miniCutoff && $miniStream !== '' && $miniFat !== []) {
                $streams[$path] = self::followMiniChain($miniStream, $miniFat, $entry['start'], $miniSectorSize, $size);
            } else {
                $streams[$path] = self::followChain($data, $fat, $entry['start'], $sectorSize, $size);
            }
        }

        return $streams;
    }

    /**
     * 读取单个扇区
     *
     * @param  string  $data  CFB 字节
     * @param  int  $sectorId  扇区号
     * @param  int  $sectorSize  扇区大小
     * @return string|null 扇区内容
     */
    private static function readSector(string $data, int $sectorId, int $sectorSize): ?string
    {
        if ($sectorId < 0 || $sectorId >= 0xFFFFFFFA) {
            return null;
        }
        $offset = ($sectorId + 1) * $sectorSize;

        return $offset + $sectorSize <= strlen($data) ? substr($data, $offset, $sectorSize) : null;
    }

    /**
     * 沿 FAT 链读取扇区数据
     *
     * @param  string  $data  CFB 字节
     * @param  array<int,int>  $fat  FAT 表
     * @param  int  $start  起始扇区
     * @param  int  $sectorSize  扇区大小
     * @param  int  $maxBytes  最大字节数
     * @return string 拼接后的内容
     */
    private static function followChain(string $data, array $fat, int $start, int $sectorSize, int $maxBytes): string
    {
        $out = '';
        $seen = [];
        $sectorId = $start;
        while ($sectorId < 0xFFFFFFFA && strlen($out) < $maxBytes && ! isset($seen[$sectorId])) {
            $seen[$sectorId] = true;
            $sector = self::readSector($data, $sectorId, $sectorSize);
            if ($sector === null) {
                break;
            }
            $out .= $sector;
            $sectorId = $fat[$sectorId] ?? 0xFFFFFFFE;
        }

        return substr($out, 0, $maxBytes);
    }

    /**
     * 沿 miniFAT 链读取 mini 流数据
     *
     * @param  string  $miniStream  mini 流
     * @param  array<int,int>  $miniFat  miniFAT 表
     * @param  int  $start  起始 mini 扇区
     * @param  int  $miniSectorSize  mini 扇区大小
     * @param  int  $size  流大小
     * @return string 流内容
     */
    private static function followMiniChain(string $miniStream, array $miniFat, int $start, int $miniSectorSize, int $size): string
    {
        $out = '';
        $seen = [];
        $sectorId = $start;
        while ($sectorId < 0xFFFFFFFA && strlen($out) < $size && ! isset($seen[$sectorId])) {
            $seen[$sectorId] = true;
            $offset = $sectorId * $miniSectorSize;
            if ($offset + $miniSectorSize > strlen($miniStream)) {
                break;
            }
            $out .= substr($miniStream, $offset, $miniSectorSize);
            $sectorId = $miniFat[$sectorId] ?? 0xFFFFFFFE;
        }

        return substr($out, 0, $size);
    }

    /**
     * 解析 MS-OVBA dir 流中的模块清单
     *
     * @param  string  $dir  VBA/dir 流
     * @return array<int,array{name:string,stream:string,type:string,text_offset:int}>
     */
    private static function parseDirModules(string $dir): array
    {
        if ($dir === '') {
            return [];
        }
        $modules = [];
        $name = '';
        $stream = '';
        $type = 'standard';
        $offset = 0;
        $length = strlen($dir);
        while ($offset + 6 <= $length && count($modules) < 512) {
            $recordId = unpack('v', substr($dir, $offset, 2))[1];
            $rawSize = unpack('V', substr($dir, $offset + 2, 4))[1];
            $offset += 6;
            $compressed = ($rawSize & 0x80000000) !== 0;
            $size = $rawSize & 0x0FFFFFFF;
            if ($size > $length - $offset) {
                break;
            }
            $payload = substr($dir, $offset, $size);
            $offset += $size;
            if ($compressed) {
                $payload = self::decompressChunk($payload, self::MAX_MODULE_SOURCE);
            }
            switch ($recordId) {
                case 0x0019: // MODULENAME
                case 0x0047: // MODULENAMEUNICODE
                    $name = trim($payload, "\0");
                    break;
                case 0x001A: // MODULESTREAMNAME
                    $stream = trim($payload, "\0");
                    break;
                case 0x0021: // MODULETYPE
                    $typeCode = strlen($payload) >= 4 ? unpack('V', substr($payload, 0, 4))[1] : 0;
                    $type = match ($typeCode) {
                        1 => 'document',
                        2 => 'class',
                        default => 'standard',
                    };
                    break;
                case 0x0031: // MODULEOFFSET（模块记录结束标志）
                    if ($name !== '' && $stream !== '' && strlen($payload) >= 4) {
                        $modules[] = [
                            'name' => $name,
                            'stream' => $stream,
                            'type' => $type,
                            'text_offset' => unpack('V', substr($payload, 0, 4))[1],
                        ];
                    }
                    $name = '';
                    $stream = '';
                    $type = 'standard';
                    break;
            }
        }

        return $modules;
    }

    /**
     * 解压 MS-OVBA 压缩容器（多个 Chunk）
     *
     * @param  string  $data  压缩数据
     * @param  int  $limit  最大解压字节数
     * @return string 解压结果
     */
    private static function decompressVba(string $data, int $limit = self::MAX_MODULE_SOURCE): string
    {
        if ($data === '' || ord($data[0]) !== 0x01) {
            return '';
        }
        $out = '';
        $offset = 1;
        $length = strlen($data);
        while ($offset + 2 <= $length && strlen($out) < $limit) {
            $header = unpack('v', substr($data, $offset, 2))[1];
            $offset += 2;
            $chunkSize = ($header & 0x0FFF) + 3;
            $isCompressed = (($header >> 15) & 1) === 1;
            $chunk = substr($data, $offset, $chunkSize);
            $offset += $chunkSize;
            if ($chunk === '') {
                break;
            }
            $out .= $isCompressed
                ? self::decompressChunk($chunk, $limit - strlen($out))
                : substr($chunk, 0, $limit - strlen($out));
        }

        return $out;
    }

    /**
     * 解压单个 MS-OVBA 压缩块（FlagByte + Literal / CopyToken）
     *
     * @param  string  $chunk  压缩块数据
     * @param  int  $limit  最大解压字节数
     * @return string 解压结果
     */
    private static function decompressChunk(string $chunk, int $limit = self::MAX_MODULE_SOURCE): string
    {
        $out = '';
        $pos = 0;
        $length = strlen($chunk);
        while ($pos < $length && strlen($out) < $limit) {
            $flags = ord($chunk[$pos++]);
            for ($bit = 0; $bit < 8 && $pos < $length && strlen($out) < $limit; $bit++) {
                if (($flags & (1 << $bit)) === 0) {
                    $out .= $chunk[$pos++];
                    continue;
                }
                if ($pos + 2 > $length) {
                    break 2;
                }
                $token = ord($chunk[$pos]) | (ord($chunk[$pos + 1]) << 8);
                $pos += 2;
                $backOffset = $token & 0x0FFF;
                $copyLength = ($token >> 12) + 3;
                for ($i = 0; $i < $copyLength && strlen($out) < $limit; $i++) {
                    $sourcePos = strlen($out) - $backOffset - 1;
                    if ($sourcePos < 0) {
                        break 2;
                    }
                    $out .= $out[$sourcePos];
                }
            }
        }

        return $out;
    }

    /**
     * 改写 [Content_Types].xml：移除宏部件并恢复正常 xlsx 主内容类型
     *
     * @param  string  $xml  原始 XML
     * @return string 改写后的 XML
     */
    private static function rewriteContentTypes(string $xml): string
    {
        if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new InvalidFormatException('宏剥离拒绝含 DOCTYPE / ENTITY 声明的内容类型部件');
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $loaded) {
            return $xml;
        }
        $xpath = new DOMXPath($dom);
        foreach ($xpath->query('//*[local-name()="Override"]') as $node) {
            $partName = $node->getAttribute('PartName');
            if (preg_match('#(^|/)vbaProject(?:Signature)?\.bin$#i', $partName) === 1) {
                $node->parentNode?->removeChild($node);
            } elseif ($partName === '/xl/workbook.xml'
                && str_contains($node->getAttribute('ContentType'), 'macroEnabled')) {
                $node->setAttribute('ContentType', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml');
            }
        }

        return $dom->saveXML() ?: $xml;
    }

    /**
     * 改写 xl/_rels/workbook.xml.rels：移除 vbaProject 关系
     *
     * @param  string  $xml  原始 XML
     * @param  array<int,string>  $removed  被移除的关系 ID（出参）
     * @return string 改写后的 XML
     */
    private static function rewriteWorkbookRels(string $xml, array &$removed): string
    {
        if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new InvalidFormatException('宏剥离拒绝含 DOCTYPE / ENTITY 声明的关系部件');
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $loaded) {
            return $xml;
        }
        $xpath = new DOMXPath($dom);
        foreach ($xpath->query('//*[local-name()="Relationship"]') as $node) {
            $target = $node->getAttribute('Target');
            $type = $node->getAttribute('Type');
            if (preg_match('#(^|/)vbaProject(?:Signature)?\.bin$#i', $target) === 1
                || str_contains($type, '/vbaProject')) {
                $removed[] = $node->getAttribute('Id');
                $node->parentNode?->removeChild($node);
            }
        }

        return $dom->saveXML() ?: $xml;
    }
}
