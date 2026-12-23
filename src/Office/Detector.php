<?php

/**
 * ============================================================================
 * Office 文件类型检测器（isWord / isExcel 的结构级判定引擎）
 * ============================================================================
 *
 * 与「只看扩展名 / 只看 PK 头」的朴素判定不同，本检测器从三个层次确认文件的
 * 真实身份，可防御扩展名伪造、magic 前缀伪造与多语言（polyglot）混叠文件：
 *
 * 1. 文件头 magic bytes：ZIP（PK\x03\x04）、OLE2/CFB（D0 CF 11 E0，旧式
 *    .doc/.xls/.ppt）、RTF（{\rtf）、以及 PDF / PE / ELF / Mach-O / 镜像等
 *    「伪装成 Office 的载体」特征；
 * 2. ZIP 中央目录条目特征（零解压，仅读目录区）：存在 word/document.xml 即为
 *    WordprocessingML 包，存在 xl/workbook.xml 即为 SpreadsheetML 包，
 *    存在 vbaProject.bin 即宏启用变体（docm/xlsm），存在 EncryptedPackage
 *    即受密码保护的加密文档；
 * 3. ZipArchive 回退解析：中央目录偏移被篡改或 Zip64 等特殊包，退回库级
 *    解析核对条目清单。
 *
 * 全程不读取、不解压任何文件内容（仅目录区 + 头部样本字节），单次判定内存
 * 峰值恒定在 KB 级，适合上传入口的高频调用。
 *
 * @package     zxf\Utils\Office
 */

declare(strict_types=1);

namespace zxf\Utils\Office;

use ZipArchive;

/**
 * Office 文件类型检测器
 *
 * 典型用法：
 * ```php
 * use zxf\Utils\Office\Detector;
 *
 * $info = Detector::detect('/tmp/upload.bin');
 * // ['kind' => 'xlsx', 'components' => ['[Content_Types].xml','xl/workbook.xml',…], …]
 *
 * if (Detector::isSpreadsheet('/tmp/upload.bin')) { … }   // 是表格（xlsx/xlsm/csv）
 * if (Detector::isDocument('/tmp/upload.bin')) { … }      // 是文档（docx/docm）
 * ```
 */
final class Detector
{
    /** @var string ZIP 本地文件头 */
    private const MAGIC_ZIP = "PK\x03\x04";

    /** @var string ZIP 空包（仅中央目录结束记录） */
    private const MAGIC_ZIP_EMPTY = "PK\x05\x06";

    /** @var string ZIP 分段（spanned）存档起始，罕见但真实存在 */
    private const MAGIC_ZIP_SPANNED = "PK\x07\x08";

    /** @var string OLE2/CFB 复合文档（旧式 doc/xls/ppt） */
    private const MAGIC_OLE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /** @var string 中央目录条目签名 */
    private const CD_SIGNATURE = "PK\x01\x02";

    /** @var string 中央目录结束记录签名 */
    private const EOCD_SIGNATURE = "PK\x05\x06";

    /** @var int EOCD 定长部分 */
    private const EOCD_SIZE = 22;

    /** @var int 搜索 EOCD 时读取文件尾部的最大字节数（65535 注释上限 + 22 定长） */
    private const TAIL_SCAN_BYTES = 65557;

    /** @var int 头部采样字节数 */
    private const HEADER_BYTES = 16;

    /** @var int 文本嗅探样本字节数 */
    private const TEXT_SAMPLE_BYTES = 8192;

    /** @var int 默认条目扫描上限 */
    private const DEFAULT_MAX_ENTRIES = 10000;

    /** @var int ZipArchive 回退解析的默认文件大小上限（100MB，与 Security 对齐） */
    private const DEFAULT_FALLBACK_MAX_SIZE = 104857600;

    /**
     * @var array<string,string> 非 Office 载体特征 → 描述（用于识别伪装文件；
     *                           长前缀在前，避免 'BM' 抢占 'RIFF…' 之类判定）
     */
    private const FOREIGN_MAGICS = [
        "\x89PNG\r\n\x1a\n" => 'png',
        "\xFF\xD8\xFF" => 'jpeg',
        "GIF87a" => 'gif',
        "GIF89a" => 'gif',
        "%PDF" => 'pdf',
        "\x7FELF" => 'elf',
        "MZ" => 'pe',
        "\xCA\xFE\xBA\xBE" => 'java-class',
        "\xFE\xED\xFA\xCE" => 'macho',
        "\xCE\xFA\xED\xFE" => 'macho',
        "RIFF" => 'riff',
        "BM" => 'bmp',
        "<?xml" => 'xml',
        "<!DOC" => 'html',
        "<HTML" => 'html',
        "<html" => 'html',
    ];

    /* ---------------------------------------------------------------- 公开 API */

    /**
     * 检测文件的真实类型（永不抛异常，异常路径以 kind 表达）
     *
     * kind 取值：
     * - 'docx' / 'docm'   WordprocessingML（docm 含 vbaProject.bin 宏部件）
     * - 'xlsx' / 'xlsm'   SpreadsheetML（xlsm 含宏部件）
     * - 'pptx'            PresentationML（本类库不支持解析，仅识别）
     * - 'encrypted'       Office 加密文档（EncryptedPackage 部件）
     * - 'zip'             普通 ZIP（是 ZIP 但不含任何 Office 主部件）
     * - 'ole'             旧式二进制 OLE2（.doc/.xls/.ppt，纯 PHP 无法解析）
     * - 'rtf'             RTF 富文本（Word 可打开，但非 OOXML）
     * - 'text'            纯文本（csv/tsv/log 等）
     * - 'binary'          其它二进制；若命中 FOREIGN_MAGICS 则 obfuscated=true
     * - 'missing' / 'directory' / 'unreadable' / 'empty' / 'invalid'（NUL 路径）
     *
     * @param  string  $path  待检测文件路径
     * @param  array<string,mixed>  $options  max_entries 条目扫描上限；
     *         fallback 是否允许 ZipArchive 回退（默认 true）；
     *         fallback_max_size 回退解析的文件大小上限
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `max_entries`（int，默认 2048）：ZIP 中央目录最大扫描条目数
     *   - `fallback`（bool，默认 true）：中央目录不可信时是否允许 ZipArchive 回退
     *   - `fallback_max_size`（int，默认 209715200）：允许回退解析的最大文件字节数
     *   - `allow_csv`（bool，默认 true）：isSpreadsheet 是否把 CSV 识别为表格
     *
     * @return array{kind:string,components:array<int,string>,size:int|null,extension:string,obfuscated:bool,encrypted:bool,dangerous:bool}
     *
     * @example Detector::detect('report.docx')['kind'] → 'docx'
     * @example Detector::detect('shell.php.docx')['kind'] → 'binary' 且 dangerous=true（内容是 PE）
     * @scenario 上传入口先 detect 再路由解析，杜绝扩展名伪造
     */
    public static function detect(string $path, array $options = []): array
    {
        $result = [
            'kind' => 'invalid',
            'components' => [],
            'size' => null,
            'extension' => '',
            'obfuscated' => false,
            'encrypted' => false,
            'dangerous' => false,
        ];

        if ($path === '' || str_contains($path, "\0")) {
            return $result;
        }
        $result['extension'] = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (is_dir($path)) {
            $result['kind'] = 'directory';

            return $result;
        }
        if (! is_file($path)) {
            $result['kind'] = 'missing';

            return $result;
        }

        $size = @filesize($path);
        if ($size === false) {
            $result['kind'] = 'unreadable';

            return $result;
        }
        $result['size'] = $size;
        if ($size === 0) {
            $result['kind'] = 'empty';

            return $result;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            $result['kind'] = 'unreadable';

            return $result;
        }

        try {
            $header = (string) fread($handle, self::HEADER_BYTES);
            // 空包（仅 EOCD 记录）不是合法 Office 文档
            if (str_starts_with($header, self::MAGIC_ZIP_EMPTY)
                || str_starts_with($header, self::MAGIC_ZIP_SPANNED)) {
                $result['kind'] = 'zip';

                return $result;
            }

            // OLE2：旧式 doc/xls/ppt 或 OLE 容器
            if (str_starts_with($header, self::MAGIC_OLE)) {
                $result['kind'] = 'ole';

                return $result;
            }

            // ZIP：继续中央目录特征判定；失败时按非 Office 特征兜底
            if (str_starts_with($header, self::MAGIC_ZIP)) {
                return self::classifyZip($path, $handle, $size, $result, $options);
            }

            // RTF（Word 可打开的旧文本格式）
            if (str_starts_with($header, '{\\rtf')) {
                $result['kind'] = 'rtf';

                return $result;
            }

            // 非 Office 载体特征：识别 polyglot / 伪装文件
            foreach (self::FOREIGN_MAGICS as $magic => $label) {
                if (str_starts_with($header, $magic)) {
                    $result['kind'] = 'binary';
                    $result['obfuscated'] = true;
                    $result['components'] = ['magic:' . $label];
                    // 可执行载体伪装成 Office 文档扩展名 → 高危
                    $result['dangerous'] = in_array($label, ['pe', 'elf', 'macho', 'java-class'], true)
                        && in_array($result['extension'], ['docx', 'docm', 'xlsx', 'xlsm', 'doc', 'xls', 'ppt', 'pptx', 'csv'], true);

                    return $result;
                }
            }

            // 文本判定（csv/tsv 等）：NUL 短路 + 可打印率
            $sampleLength = min($size, self::TEXT_SAMPLE_BYTES);
            fseek($handle, 0);
            $sample = (string) fread($handle, $sampleLength);
            if (! str_contains($sample, "\0") && self::printableRatio($sample) >= 0.85) {
                $result['kind'] = 'text';
            } else {
                $result['kind'] = 'binary';
            }

            return $result;
        } finally {
            fclose($handle);
        }
    }

    /**
     * 判断文件是否为「表格」：.xlsx / .xlsm（结构级），csv/tsv 可选计入
     *
     * @param  string  $path  待判定文件路径
     * @param  array<string,mixed>  $options  detect() 选项，另支持 allow_csv（默认 true）
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `allow_csv`（bool，默认 true）：isSpreadsheet 是否把 CSV 识别为表格
     *
     * @return bool 仅当内容结构确为可解析表格时为 true
     *
     * @example Excel::isExcel('/tmp/upload') → true（无扩展名，但内部是 SpreadsheetML）
     * @example Excel::isExcel('/tmp/evil.xlsx') → false（扩展名合法但内容是 PE，防伪造）
     * @scenario 上传校验、批量导入前的预筛、报表入口防护
     */
    public static function isSpreadsheet(string $path, array $options = []): bool
    {
        $info = self::detect($path, $options);
        if (in_array($info['kind'], ['xlsx', 'xlsm'], true)) {
            return true;
        }
        if (($options['allow_csv'] ?? true) !== true) {
            return false;
        }

        // CSV/TSV：结构上是纯文本，用「文本 + 扩展名或分隔符嗅探」双条件
        if ($info['kind'] === 'text') {
            if (in_array($info['extension'], ['csv', 'tsv'], true)) {
                return true;
            }

            return self::sniffDelimitedText($path);
        }

        return false;
    }

    /**
     * 判断文件是否为「文档」：.docx / .docm（结构级，扩展名与内容不符时为 false）
     *
     * @param  string  $path  待判定文件路径
     * @param  array<string,mixed>  $options  detect() 选项
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `max_entries`（int，默认 2048）：ZIP 中央目录最大扫描条目数
     *   - `fallback`（bool，默认 true）：中央目录不可信时是否允许 ZipArchive 回退
     *   - `fallback_max_size`（int，默认 209715200）：允许回退解析的最大文件字节数
     *   - `allow_csv`（bool，默认 true）：isSpreadsheet 是否把 CSV 识别为表格
     *
     * @return bool 仅当内容结构确为 WordprocessingML 包时为 true
     *
     * @example Word::isWord('/tmp/memo.docx') → true
     * @example Word::isWord('/tmp/sheet-as-word.docx') → false（内部是 xl/workbook.xml）
     * @scenario 文档上传校验、@Modules/Docs 附件入口、批量转换预筛
     */
    public static function isDocument(string $path, array $options = []): bool
    {
        return in_array(self::detect($path, $options)['kind'], ['docx', 'docm'], true);
    }

    /* ---------------------------------------------------------------- 内部实现 */

    /**
     * ZIP 分类：解析中央目录条目清单并按 Office 主部件特征定性
     *
     * @param  resource  $handle  已打开的文件句柄
     * @param  array<string,mixed>  $result  基础结果（引用补充 kind/components）
     * @param  string  $path  文件路径
     * @param  int  $size  尺寸
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `max_entries`（int，默认 2048）：ZIP 中央目录最大扫描条目数
     *   - `fallback`（bool，默认 true）：中央目录不可信时是否允许 ZipArchive 回退
     *   - `fallback_max_size`（int，默认 209715200）：允许回退解析的最大文件字节数
     *   - `allow_csv`（bool，默认 true）：isSpreadsheet 是否把 CSV 识别为表格
     *
     * @return array<string,mixed>
     */
    private static function classifyZip(string $path, $handle, int $size, array $result, array $options): array
    {
        $maxEntries = max(1, (int) ($options['max_entries'] ?? self::DEFAULT_MAX_ENTRIES));
        $names = self::readCentralNames($handle, $size, $maxEntries);

        // 中央目录不可信（偏移篡改 / Zip64 等）→ ZipArchive 回退
        if ($names === null && ($options['fallback'] ?? true) !== false
            && $size <= max(1, (int) ($options['fallback_max_size'] ?? self::DEFAULT_FALLBACK_MAX_SIZE))) {
            $names = self::namesViaZipArchive($path, $maxEntries);
        }
        if ($names === null) {
            $result['kind'] = 'binary';

            return $result;
        }

        $result['components'] = $names['matched'];
        if ($names['encrypted']) {
            $result['kind'] = 'encrypted';
            $result['encrypted'] = true;

            return $result;
        }
        if (in_array('word/document.xml', $names['matched'], true)) {
            $result['kind'] = $names['has_macros'] ? 'docm' : 'docx';

            return $result;
        }
        if (in_array('xl/workbook.xml', $names['matched'], true)) {
            $result['kind'] = $names['has_macros'] ? 'xlsm' : 'xlsx';

            return $result;
        }
        if (in_array('ppt/presentation.xml', $names['matched'], true)) {
            $result['kind'] = 'pptx';

            return $result;
        }
        $result['kind'] = 'zip';

        return $result;
    }

    /**
     * 零解压解析中央目录（CD）：定位 EOCD → 校验 cdOffset/cdSize → 顺序读条目名
     *
     * @param  resource  $handle  文件句柄
     * @param  int  $size  尺寸
     * @param  int  $maxEntries  最大条目数
     * @return array{matched:array<int,string>,encrypted:bool,has_macros:bool}|null  解析失败返回 null（触发回退）
     */
    private static function readCentralNames($handle, int $size, int $maxEntries): ?array
    {
        $tailLength = min($size, self::TAIL_SCAN_BYTES);
        fseek($handle, -$tailLength, SEEK_END);
        $tail = (string) fread($handle, $tailLength);
        $eocdPosition = strrpos($tail, self::EOCD_SIGNATURE);
        if ($eocdPosition === false) {
            return null;
        }
        $eocd = substr($tail, $eocdPosition);
        if (strlen($eocd) < self::EOCD_SIZE) {
            return null;
        }
        // EOCD 布局（签名后）：本盘号 v | CD 起始盘 v | 本盘条目 v | 总条目 v | CD 大小 V | CD 偏移 V | 注释长度 v
        $fields = unpack('vdisk1/vdisk2/vcount1/vcount2/VcdSize/VcdOffset/vcommentLen', substr($eocd, 4, 18));
        if (! is_array($fields)) {
            return null;
        }
        $totalEntries = (int) $fields['count2'];
        $cdSize = (int) $fields['cdSize'];
        $cdOffset = (int) $fields['cdOffset'];
        // Zip64（0xFFFFFFFF 哨兵）或偏移越界 → 交给回退解析
        if ($totalEntries === 0 || $totalEntries >= 0xFFFF || $cdOffset === 0xFFFFFFFF
            || $cdOffset < 0 || $cdSize < 0 || $cdOffset + $cdSize > $size) {
            return null;
        }

        $matched = [];
        $hasMacros = false;
        $encrypted = false;
        $offset = $cdOffset;
        $end = $cdOffset + $cdSize;
        $scanned = 0;
        while ($offset + 46 <= $end && $scanned < $maxEntries) {
            fseek($handle, $offset);
            $entryHeader = (string) fread($handle, 46);
            if (! str_starts_with($entryHeader, self::CD_SIGNATURE)) {
                // 条目区损坏，放弃自解析（回退 ZipArchive）
                return null;
            }
            $lengths = unpack('vnameLen/vextraLen/vcommentLen', substr($entryHeader, 28, 6));
            if (! is_array($lengths)) {
                return null;
            }
            $nameLength = (int) $lengths['nameLen'];
            if ($nameLength > 1024 || $offset + 46 + $nameLength > $end) {
                return null;
            }
            $name = (string) fread($handle, $nameLength);
            self::classifyEntryName(strtolower($name), $name, $matched, $hasMacros, $encrypted);
            // 特征齐备可提前结束（仍保留宏/加密扫描直到确认，故只在三类主部件+宏+加密全命中时短路）
            if (count($matched) >= 5 && $hasMacros && $encrypted) {
                break;
            }

            $offset += 46 + $nameLength + (int) $lengths['extraLen'] + (int) $lengths['commentLen'];
            $scanned++;
        }

        return [
            'matched' => array_keys($matched),
            'encrypted' => $encrypted,
            'has_macros' => $hasMacros,
        ];
    }

    /**
     * ZipArchive 回退：仅读条目清单不解压内容（供篡改 CD / Zip64 的包使用）
     *
     * @param  string  $path  文件路径
     * @param  int  $maxEntries  最大条目数
     * @return array{matched:array<int,string>,encrypted:bool,has_macros:bool}|null
     */
    private static function namesViaZipArchive(string $path, int $maxEntries): ?array
    {
        $zip = new ZipArchive;
        $opened = @$zip->open($path);
        if ($opened !== true) {
            return null;
        }
        try {
            $matched = [];
            $hasMacros = false;
            $encrypted = false;
            $count = min($zip->numFiles, $maxEntries);
            for ($index = 0; $index < $count; $index++) {
                $stat = $zip->statIndex($index);
                $lower = strtolower((string) ($stat['name'] ?? ''));
                self::classifyEntryName($lower, $lower, $matched, $hasMacros, $encrypted);
            }

            return ['matched' => array_keys($matched), 'encrypted' => $encrypted, 'has_macros' => $hasMacros];
        } finally {
            $zip->close();
        }
    }

    /**
     * 单个 ZIP 条目名的结构特征归类（中央目录与 ZipArchive 两条链共用）
     *
     * @param  string             $lower     小写条目名
     * @param  string             $original  记录用的原始条目名
     * @param  array<string,bool> $matched   命中的规范部件（引用修改）
     * @param  bool               $hasMacros 是否发现宏部件（引用修改）
     * @param  bool               $encrypted 是否发现加密部件（引用修改）
     */
    private static function classifyEntryName(
        string $lower,
        string $original,
        array &$matched,
        bool &$hasMacros,
        bool &$encrypted
    ): void {
        $base = substr(strrchr('/'.$lower, '/') ?: $lower, 1);
        if ($lower === 'word/document.xml' || $lower === 'xl/workbook.xml' || $lower === 'ppt/presentation.xml') {
            // 仅接受规范位置，拒绝任意目录下的同名干扰项
            $matched[$lower] = true;
        } elseif ($base === '[content_types].xml') {
            $matched['[Content_Types].xml'] = true;
        } elseif ($base === 'vbaproject.bin') {
            $hasMacros = true;
            $matched[$original] = true;
        } elseif ($base === 'encryptedpackage' || $base === 'encryptioninfo') {
            $encrypted = true;
            $matched[$original] = true;
        }
    }

    /**
     * 嗅探无扩展名文本是否为分隔表格：抽样首 4 行，要求至少 2 行且分隔符次数一致
     *
     * @param  string  $path  文件路径
     * @return bool 成功返回 true，失败返回 false
     */
    private static function sniffDelimitedText(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            $lines = [];
            $lineNumber = 0;
            while ($lineNumber < 64 && ($line = fgets($handle, 4096)) !== false) {
                if (strlen($line) > 2048) {
                    break;
                }
                $lines[] = $line;
                $lineNumber++;
            }
            if (count($lines) < 2) {
                return false;
            }
            foreach ([',', "\t", ';', '|'] as $delimiter) {
                $counts = array_map(static fn (string $line): int => substr_count($line, $delimiter), $lines);
                $first = $counts[0];
                if ($first >= 1 && ! in_array(-1, $counts, true)) {
                    // 每行分隔符数量完全一致才视为表格
                    $uniform = true;
                    foreach ($counts as $count) {
                        if ($count !== $first) {
                            $uniform = false;
                            break;
                        }
                    }
                    if ($uniform) {
                        return true;
                    }
                }
            }

            return false;
        } finally {
            fclose($handle);
        }
    }

    /**
     * 判断路径是否属于代码/脚本/可执行配置文件（导入前预筛，避免将代码文件送入 Office 解析链）
     *
     * 仅按扩展名做保守判定：哪怕内容伪装成 zip/docx，也不应被 Office 导入器当作文档解析。
     *
     * @example Detector::isCodeFile('/app/index.php') === true
     * @example Detector::isCodeFile('/tmp/report.xlsx') === false
     *
     * @param  string  $path  文件路径
     * @return bool 成功返回 true，失败返回 false
     */
    public static function isCodeFile(string $path): bool
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension === '') {
            return false;
        }

        return in_array($extension, [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar',
            'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'vue', 'svelte',
            'py', 'pyw', 'rb', 'pl', 'pm', 'go', 'rs', 'java', 'class', 'jar', 'kt', 'swift',
            'c', 'h', 'cpp', 'hpp', 'cs', 'vb', 'sh', 'bash', 'zsh', 'fish', 'bat', 'cmd', 'ps1', 'vbs',
            'sql', 'html', 'htm', 'xhtml', 'css', 'scss', 'less', 'asp', 'aspx', 'jsp', 'jspx', 'cgi',
            'exe', 'dll', 'so', 'dylib', 'bin', 'com', 'scr', 'msi', 'elf', 'apk', 'ipynb',
            'htaccess', 'env', 'ini', 'cfg', 'conf', 'yaml', 'yml', 'toml', 'lock', 'json', 'xml',
        ], true);
    }

    /**
     * 样本可打印率（允许 \t \n \r，其余控制字符计为不可打印）
     *
     * @param  string  $sample  参数 sample
     * @return float 浮点数结果
     */
    private static function printableRatio(string $sample): float
    {
        $length = strlen($sample);
        if ($length === 0) {
            return 0.0;
        }
        $printable = preg_match_all('/[\x20-\x7E\x09\x0A\x0D\x80-\xFF]/', $sample);

        return $printable === false ? 0.0 : $printable / $length;
    }
}
