<?php

/**
 * ============================================================================
 * Excel 公式安全求值与缓存值生成器
 * ============================================================================
 *
 * 纯 PHP 实现的公式词法分析、递归下降语法分析与求值器，不调用 eval / shell，
 * 不访问网络或外部文件，仅对白名单内的确定性函数进行计算。
 *
 * 用途：
 *  1. 导出侧：为 <f> 公式单元格计算并写入真实缓存值 <v>，让 Excel / WPS /
 *     LibreOffice / 预览器 / 本类库读取器都能直接看到「和值」而非公式表达式或空值。
 *  2. 导入侧：当上传文件缺少 <v> 缓存值（常见于程序生成、WPS 另存、流式写出）
 *     时，依据工作表数据即时求值，避免把 "=SUM(E2:E4)" 当字符串展示。
 *
 * 支持能力：
 *  - 运算符：+ - * / ^ % & = <> < <= > >=，一元正负号，括号
 *  - 引用：A1 / $A$1 / Sheet1!A1 / '销售明细'!A1:B5 / 3D 区域首表
 *  - 区域：冒号范围展开为二维单元格数组，支持函数参数扁平化
 *  - 函数：聚合、数学、逻辑、文本、查找、日期、信息、财务、统计、债券、工作日等 180+ 个函数
 *  - 错误值：#DIV/0! / #VALUE! / #REF! / #NAME? / #NUM! / #N/A / #NULL!
 *  - 防护：最大公式长度、最大递归深度、最大求值步数、循环引用检测
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use zxf\Utils\Office\OfficeUtil;

/**
 * Excel 公式安全求值器
 */
final class Formula
{
    use FormulaFinancial;

    /** 单条公式最大字符数，防止超长表达式耗尽 CPU */
    public const MAX_FORMULA_LENGTH = 8192;

    /** 最大递归深度（含跨单元格依赖链） */
    public const MAX_DEPTH = 32;

    /** 单次求值最大运算步数，防止恶意嵌套公式造成拒绝服务 */
    public const MAX_STEPS = 20000;

    /** 单个区域最多展开的单元格数 */
    public const MAX_RANGE_CELLS = 100000;

    /** Excel 标准错误值集合 */
    public const ERROR_CODES = ['#DIV/0!', '#VALUE!', '#REF!', '#NAME?', '#NUM!', '#N/A', '#NULL!'];

    /** 需要惰性求值参数的函数（支持短路与 IFERROR 捕获） */
    private const LAZY_FUNCTIONS = ['IF', 'IFS', 'IFERROR', 'IFNA'];

    /**
     * 不应由本求值器计算的特殊公式（图片、超链接、外部数据等）
     * 它们由 OOXML 图片/附件/超链接专用链路处理，求值会破坏原有语义。
     */
    public const SPECIAL_FORMULA_PATTERN = '/_xlfn\.DISPIMG\b|\bDISPIMG\s*\(|\bHYPERLINK\s*\(|\bWEBSERVICE\s*\(|\bRTD\s*\(|\bDDE/i';

    /** @var array<string,array<int,array<int,mixed>>> 工作表名 => 行数组（0 起始） */
    private array $values = [];

    /** @var array<string,array<string,string>> 工作表名 => 单元格坐标 => 公式（不含前导 =） */
    private array $formulas = [];

    /** @var array<string,array<string,mixed>> 已求值缓存 */
    private array $computed = [];

    /** @var array<string,true> 当前求值栈，用于循环引用检测 */
    private array $visiting = [];

    /** @var array<string,string> 工作簿定义名称（大写名称 => 引用/表达式） */
    private array $definedNames = [];

    /** @var int 定义名称递归展开深度 */
    private int $nameDepth = 0;

    /** @var array<int,array{type:string,value:mixed}> 当前词法单元流 */
    private array $tokens = [];

    /** @var int 当前语法分析游标 */
    private int $pos = 0;

    /** @var int 当前求值步数 */
    private int $steps = 0;

    /** @var int 当前递归深度 */
    private int $depth = 0;

    /** @var string 当前公式所属工作表名 */
    private string $currentSheet = '';

    /**
     * @param  array<string,array<int,array<int,mixed>>>  $sheets  工作表名 => 行数据
     * @param  array<string,array<string,string>>  $formulas  工作表名 => 坐标 => 公式
     * @param  array<string,string>  $definedNames  工作簿级定义名称
     */
    public function __construct(array $sheets = [], array $formulas = [], array $definedNames = [])
    {
        foreach ($sheets as $name => $rows) {
            $this->setSheet((string) $name, is_array($rows) ? $rows : []);
        }
        foreach ($formulas as $name => $map) {
            if (! is_array($map)) {
                continue;
            }
            foreach ($map as $ref => $formula) {
                if (is_string($formula) && $formula !== '') {
                    $this->setFormula((string) $name, (string) $ref, $formula);
                }
            }
        }
        if ($definedNames !== []) {
            $this->setDefinedNames($definedNames);
        }
    }

    /**
     * 登记工作表原始单元格值。
     *
     * @param  string  $name  工作表名
     * @param  array<int,array<int,mixed>>  $rows  行数组（0 起始）
     */
    public function setSheet(string $name, array $rows): void
    {
        $this->values[$name] = [];
        foreach ($rows as $rowIndex => $row) {
            if (! is_array($row)) {
                continue;
            }
            foreach (array_values($row) as $colIndex => $value) {
                if ($value !== null && $value !== '') {
                    $this->values[$name][(int) $rowIndex][$colIndex] = $value;
                }
            }
        }
        unset($this->computed[$name]);
    }

    /**
     * 登记单元格公式（自动去除前导 =）。
     *
     * @param  string  $sheet  工作表名
     * @param  string  $ref  单元格坐标，如 C5
     * @param  string  $formula  公式文本
     */
    public function setFormula(string $sheet, string $ref, string $formula): void
    {
        $clean = ltrim(trim($formula), '=');
        if ($clean === '' || preg_match(self::SPECIAL_FORMULA_PATTERN, $clean) === 1) {
            return;
        }
        $this->formulas[$sheet][strtoupper($ref)] = $clean;
        unset($this->computed[$sheet][strtoupper($ref)]);
    }

    /**
     * 登记单元格缓存值（导入侧用于覆盖原始值）。
     *
     * @param  string  $sheet  工作表名
     * @param  string  $ref  单元格坐标
     * @param  mixed  $value  单元格值
     */
    public function setValue(string $sheet, string $ref, mixed $value): void
    {
        [$row, $col] = self::coordToIndex($ref);
        if ($row < 0 || $col < 0) {
            return;
        }
        $this->values[$sheet][$row][$col] = $value;
        unset($this->computed[$sheet][strtoupper($ref)]);
    }

    /**
     * 判断一个单元格是否存在可求值公式。
     *
     * @param  string  $sheet  工作表名
     * @param  string  $ref  单元格坐标
     * @return bool 判断结果
     */
    public function hasFormula(string $sheet, string $ref): bool
    {
        return isset($this->formulas[$sheet][strtoupper($ref)]);
    }

    /**
     * 取得单元格的值：若该格有公式则先求值，否则取原始值。
     *
     * @param  string  $sheet  工作表名
     * @param  string  $ref  单元格坐标
     * @return mixed 单元格计算结果
     */
    public function value(string $sheet, string $ref): mixed
    {
        $ref = strtoupper($ref);
        if (array_key_exists($ref, $this->computed[$sheet] ?? [])) {
            return $this->computed[$sheet][$ref];
        }
        if (! isset($this->formulas[$sheet][$ref])) {
            [$row, $col] = self::coordToIndex($ref);
            if ($row < 0 || $col < 0 || $row >= Cell::MAX_ROWS || $col >= Cell::MAX_COLUMNS) {
                return '#REF!';
            }

            return $this->values[$sheet][$row][$col] ?? null;
        }

        $key = $sheet.'!'.$ref;
        if (isset($this->visiting[$key]) || $this->depth >= self::MAX_DEPTH) {
            // Excel 对循环引用通常给出 0 并告警；此处返回 #REF! 明确提示并杜绝无限递归
            return '#REF!';
        }
        $this->visiting[$key] = true;
        $this->depth++;
        try {
            $result = $this->evaluate($this->formulas[$sheet][$ref], $sheet);
        } catch (FormulaError $error) {
            $result = $error->errorCode;
        } finally {
            $this->depth--;
            unset($this->visiting[$key]);
        }
        // 按 Excel 15 位有效数字消除二进制浮点尾差（如 0.1+0.2 → 0.3）
        if (is_float($result)) {
            $result = OfficeUtil::normalizeFloat($result);
        }
        $this->computed[$sheet][$ref] = $result;

        return $result;
    }

    /**
     * 返回当前已计算出的全部公式结果（工作表名 => 坐标 => 值）。
     *
     * @return array<string,array<string,mixed>> 计算结果映射
     */
    public function computed(): array
    {
        return $this->computed;
    }

    /**
     * 对全部已登记公式求值并返回结果映射。
     *
     * @return array<string,array<string,mixed>> 工作表名 => 单元格坐标 => 计算结果
     */
    public function evaluateAll(): array
    {
        foreach ($this->formulas as $sheet => $map) {
            foreach (array_keys($map) as $ref) {
                $this->value((string) $sheet, (string) $ref);
            }
        }

        return $this->computed;
    }

    /**
     * 注册工作簿级定义名称（如 ['税率' => '参数与说明!$B$2', '收入区域' => '经营明细!$C$2:$C$6']）。
     *
     * 定义名称在公式中作为 IDENT 展开，支持跨表引用、区域与常量表达式；
     * 递归展开深度受限，循环定义返回 #NAME?。
     *
     * @param  array<string,mixed>  $definedNames  名称 => 引用或常量
     */
    public function setDefinedNames(array $definedNames): void
    {
        $this->definedNames = [];
        foreach ($definedNames as $name => $expression) {
            if (is_string($name) && trim($name) !== '' && (is_string($expression) || is_scalar($expression))) {
                $this->definedNames[mb_strtoupper(trim($name), 'UTF-8')] = is_string($expression)
                    ? ltrim(trim($expression), '=') : (string) $expression;
            }
        }
    }

    /**
     * 求值单条公式字符串。
     *
     * @param  string  $formula  公式文本（可带前导 =）
     * @param  string  $currentSheet  公式所属工作表名，用于相对引用解析
     * @return mixed 计算结果（数值 / 字符串 / 布尔 / Excel 错误码）
     */
    public function evaluate(string $formula, string $currentSheet = ''): mixed
    {
        $expression = ltrim(trim($formula), '=');
        if ($expression === '') {
            return null;
        }
        if (strlen($expression) > self::MAX_FORMULA_LENGTH) {
            return '#VALUE!';
        }
        if (preg_match(self::SPECIAL_FORMULA_PATTERN, $expression) === 1) {
            return null;
        }

        $previousTokens = $this->tokens;
        $previousPos = $this->pos;
        $previousSheet = $this->currentSheet;
        $previousSteps = $this->steps;

        $this->currentSheet = $currentSheet !== '' ? $currentSheet : array_key_first($this->values) ?? '';
        $this->tokens = [];
        $this->pos = 0;
        $this->steps = 0;

        try {
            $this->tokenize($expression);
            $result = $this->parseComparison();
            if ($this->pos < count($this->tokens)) {
                return '#VALUE!';
            }

            return is_array($result) ? (self::firstScalar($result) ?? 0) : $result;
        } catch (FormulaError $error) {
            return $error->errorCode;
        } finally {
            $this->tokens = $previousTokens;
            $this->pos = $previousPos;
            $this->currentSheet = $previousSheet;
            $this->steps = $previousSteps;
        }
    }

    /**
     * 判断值是否为 Excel 标准错误码字符串。
     *
     * @param  mixed  $value  待判断值
     * @return bool 判断结果
     */
    public static function isError(mixed $value): bool
    {
        return is_string($value) && in_array($value, self::ERROR_CODES, true);
    }

    /**
     * 将单元格坐标（如 $B$3）拆分为 0 起始的行列号。
     *
     * @param  string  $ref  单元格坐标
     * @return array{0:int,1:int} [行, 列]，非法时返回 [-1, -1]
     */
    public static function coordToIndex(string $ref): array
    {
        if (preg_match('/^\$?([A-Za-z]{1,3})\$?([1-9]\d{0,6})$/', trim($ref), $matches) !== 1) {
            return [-1, -1];
        }
        $col = Cell::columnToIndex($matches[1]);
        $row = (int) $matches[2] - 1;
        if ($col < 0 || $row < 0 || $col >= Cell::MAX_COLUMNS || $row >= Cell::MAX_ROWS) {
            return [-1, -1];
        }

        return [$row, $col];
    }

    /* ------------------------------------------------------------------------
     * 词法分析
     * ---------------------------------------------------------------------- */

    /**
     * 校验并返回 UTF-8 单字符字节长度，非法序列返回 0。
     *
     * @param  string  $expression  完整公式
     * @param  int  $i  当前字节偏移
     * @param  int  $length  字节总长
     * @return int 合法字符长度（2..4）或 0
     */
    private static function utf8CharLength(string $expression, int $i, int $length): int
    {
        $lead = ord($expression[$i]);
        $span = match (true) {
            $lead >= 0xF0 && $lead <= 0xF4 => 4,
            $lead >= 0xE0 && $lead <= 0xEF => 3,
            $lead >= 0xC2 && $lead <= 0xDF => 2,
            default => 0,
        };
        if ($span === 0 || $i + $span > $length) {
            return 0;
        }
        for ($k = 1; $k < $span; $k++) {
            $continuation = ord($expression[$i + $k]);
            if ($continuation < 0x80 || $continuation > 0xBF) {
                return 0;
            }
        }

        return $span;
    }

    /**
     * 把公式字符串切分为词法单元流。
     *
     * @param  string  $expression  不含前导 = 的公式
     */
    private function tokenize(string $expression): void
    {
        $length = strlen($expression);
        $i = 0;
        // 每个 token 至少消耗 1 字节，token 数绝不可能超过公式字节数；
        // 以此兜底防止任何非 ASCII / 畸形字符造成游标停滞与内存耗尽。
        $guard = 0;
        while ($i < $length) {
            if (++$guard > $length + 1) {
                self::fail('#VALUE!');
            }
            $char = $expression[$i];
            if ($char === ' ' || $char === "\t" || $char === "\r" || $char === "\n") {
                $i++;
                continue;
            }
            if ($char === '"') {
                $i++;
                $text = '';
                $closed = false;
                while ($i < $length) {
                    if ($expression[$i] === '"') {
                        if ($i + 1 < $length && $expression[$i + 1] === '"') {
                            $text .= '"';
                            $i += 2;
                            continue;
                        }
                        $i++;
                        $closed = true;
                        break;
                    }
                    $text .= $expression[$i++];
                }
                if (! $closed) {
                    self::fail('#VALUE!');
                }
                $this->tokens[] = ['type' => 'STR', 'value' => $text];
                continue;
            }
            if ($char === '{') {
                // 数组常量：{"A","B"} 或 {1,2;3,4}，分号分隔行，逗号分隔列
                $i++;
                $rows = [[]];
                $closed = false;
                $elements = 0;
                while ($i < $length) {
                    if (++$guard > $length + 1) {
                        self::fail('#VALUE!');
                    }
                    $c = $expression[$i];
                    if ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n") {
                        $i++;
                        continue;
                    }
                    if ($c === '}') {
                        $i++;
                        $closed = true;
                        break;
                    }
                    if ($c === ';') {
                        $rows[] = [];
                        $i++;
                        continue;
                    }
                    if ($c === ',') {
                        $i++;
                        continue;
                    }
                    if (++$elements > self::MAX_RANGE_CELLS) {
                        self::fail('#VALUE!');
                    }
                    $last = array_key_last($rows);
                    if ($c === '"') {
                        $i++;
                        $text = '';
                        $quoted = false;
                        while ($i < $length) {
                            if ($expression[$i] === '"') {
                                if ($i + 1 < $length && $expression[$i + 1] === '"') {
                                    $text .= '"';
                                    $i += 2;
                                    continue;
                                }
                                $i++;
                                $quoted = true;
                                break;
                            }
                            $text .= $expression[$i++];
                        }
                        if (! $quoted) {
                            self::fail('#VALUE!');
                        }
                        $rows[$last][] = $text;
                        continue;
                    }
                    if ($c === '#') {
                        $start = $i++;
                        while ($i < $length && preg_match('/[A-Za-z0-9\/!?]/', $expression[$i]) === 1) {
                            $i++;
                        }
                        $code = substr($expression, $start, $i - $start);
                        if (! in_array($code, self::ERROR_CODES, true)) {
                            self::fail('#NAME?');
                        }
                        $rows[$last][] = $code;
                        continue;
                    }
                    if (preg_match('/^(TRUE|FALSE|(?:[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?))/i', substr($expression, $i), $match) === 1) {
                        $i += strlen($match[1]);
                        $upper = strtoupper($match[1]);
                        $rows[$last][] = $upper === 'TRUE' ? true : ($upper === 'FALSE' ? false : (float) $match[1]);
                        continue;
                    }
                    self::fail('#VALUE!');
                }
                if (! $closed) {
                    self::fail('#VALUE!');
                }
                $cols = max(array_map('count', $rows));
                foreach ($rows as &$row) {
                    $row = array_pad($row, $cols, null);
                }
                unset($row);
                $this->tokens[] = ['type' => 'ARRAY', 'value' => $rows];
                continue;
            }
            if ($char === '#') {
                $start = $i++;
                while ($i < $length && preg_match('/[A-Za-z0-9\/!?]/', $expression[$i]) === 1) {
                    $i++;
                }
                $errorCode = substr($expression, $start, $i - $start);
                if (! in_array($errorCode, self::ERROR_CODES, true)) {
                    self::fail('#NAME?');
                }
                $this->tokens[] = ['type' => 'ERR', 'value' => $errorCode];
                continue;
            }
            if ($char === "'") {
                // 带引号的工作表名：'销售明细'!A1 或 '销售明细'!A1:C5
                $i++;
                $sheet = '';
                $closed = false;
                while ($i < $length) {
                    if ($expression[$i] === "'") {
                        if ($i + 1 < $length && $expression[$i + 1] === "'") {
                            $sheet .= "'";
                            $i += 2;
                            continue;
                        }
                        $i++;
                        $closed = true;
                        break;
                    }
                    $sheet .= $expression[$i++];
                }
                if (! $closed || $i >= $length || $expression[$i] !== '!') {
                    self::fail('#REF!');
                }
                $i++;
                $this->pushSheetReference($sheet, $expression, $i);
                continue;
            }
            // 使用 ASCII 字节判定，避免 ctype_alpha/ctype_digit 在部分 locale 下
            // 把 UTF-8 中文首字节误判为字母/数字，导致游标停滞。
            $byte = ord($char);
            if ($byte >= 0x80) {
                // UTF-8 多字节标识符（中文定义名称 / 未加引号中文表名）：严格逐码点校验，游标单调递增
                if (self::utf8CharLength($expression, $i, $length) === 0) {
                    self::fail('#VALUE!');
                }
                $start = $i;
                while ($i < $length) {
                    $lead = ord($expression[$i]);
                    $step = $lead >= 0x80 ? self::utf8CharLength($expression, $i, $length) : 1;
                    if ($step === 0) {
                        self::fail('#VALUE!');
                    }
                    if ($lead < 0x80 && preg_match('/[A-Za-z0-9_.$]/', $expression[$i]) !== 1) {
                        break;
                    }
                    $i += $step;
                }
                $word = substr($expression, $start, $i - $start);
                if ($i < $length && $expression[$i] === '!') {
                    $i++;
                    $this->pushSheetReference($word, $expression, $i);
                    continue;
                }
                if ($i < $length && $expression[$i] === '(') {
                    $this->tokens[] = ['type' => 'FUNC', 'value' => mb_strtoupper($word, 'UTF-8')];
                    continue;
                }
                $this->tokens[] = ['type' => 'IDENT', 'value' => $word];
                continue;
            }
            $isAsciiDigit = $byte >= 48 && $byte <= 57;
            if ($isAsciiDigit || ($char === '.' && $i + 1 < $length && ord($expression[$i + 1]) >= 48 && ord($expression[$i + 1]) <= 57)) {
                $start = $i;
                while ($i < $length && ((ord($expression[$i]) >= 48 && ord($expression[$i]) <= 57) || $expression[$i] === '.')) {
                    $i++;
                }
                if ($i < $length && ($expression[$i] === 'e' || $expression[$i] === 'E')) {
                    $save = $i;
                    $i++;
                    if ($i < $length && ($expression[$i] === '+' || $expression[$i] === '-')) {
                        $i++;
                    }
                    if ($i < $length && ord($expression[$i]) >= 48 && ord($expression[$i]) <= 57) {
                        while ($i < $length && ord($expression[$i]) >= 48 && ord($expression[$i]) <= 57) {
                            $i++;
                        }
                    } else {
                        $i = $save;
                    }
                }
                $this->tokens[] = ['type' => 'NUM', 'value' => (float) substr($expression, $start, $i - $start)];
                continue;
            }
            $isAsciiLetter = ($byte >= 65 && $byte <= 90) || ($byte >= 97 && $byte <= 122);
            if ($char === '$' || $isAsciiLetter || $char === '_') {
                $start = $i;
                while ($i < $length && preg_match('/[A-Za-z0-9_.$]/', $expression[$i]) === 1) {
                    $i++;
                }
                $word = substr($expression, $start, $i - $start);
                if ($i < $length && $expression[$i] === '!') {
                    $i++;
                    $this->pushSheetReference($word, $expression, $i);
                    continue;
                }
                if ($i < $length && $expression[$i] === '(') {
                    $name = strtoupper($word);
                    if (str_starts_with($name, '_XLFN.')) {
                        $name = substr($name, 6);
                    }
                    $this->tokens[] = ['type' => 'FUNC', 'value' => $name];
                    continue;
                }
                $upper = strtoupper($word);
                if ($upper === 'TRUE' || $upper === 'FALSE') {
                    $this->tokens[] = ['type' => 'BOOL', 'value' => $upper === 'TRUE'];
                    continue;
                }
                if (preg_match('/^\$?[A-Za-z]{1,3}\$?[1-9]\d{0,6}$/', $word) === 1) {
                    $this->tokens[] = ['type' => 'REF', 'value' => ['sheet' => '', 'ref' => strtoupper(str_replace('$', '', $word))]];
                    continue;
                }
                // 未加引号的工作表名 / 定义名称：仅支持内建定义名称解析，其余按 #NAME? 处理
                $this->tokens[] = ['type' => 'IDENT', 'value' => $upper];
                continue;
            }
            $two = $i + 1 < $length ? substr($expression, $i, 2) : '';
            if (in_array($two, ['<=', '>=', '<>'], true)) {
                $this->tokens[] = ['type' => 'OP', 'value' => $two];
                $i += 2;
                continue;
            }
            if (str_contains('+-*/^%&=<>', $char)) {
                $this->tokens[] = ['type' => 'OP', 'value' => $char];
                $i++;
                continue;
            }
            if ($char === '(') {
                $this->tokens[] = ['type' => 'LP', 'value' => '('];
                $i++;
                continue;
            }
            if ($char === ')') {
                $this->tokens[] = ['type' => 'RP', 'value' => ')'];
                $i++;
                continue;
            }
            if ($char === ',') {
                $this->tokens[] = ['type' => 'COMMA', 'value' => ','];
                $i++;
                continue;
            }
            if ($char === ':') {
                $this->tokens[] = ['type' => 'COLON', 'value' => ':'];
                $i++;
                continue;
            }
            self::fail('#VALUE!');
        }
    }

    /**
     * 解析 "工作表名!引用" 或 "工作表名!区域"，支持 $ 绝对引用与 : 范围。
     *
     * @param  string  $sheet  工作表名
     * @param  string  $expression  完整公式
     * @param  int  $i  当前游标（引用后位置，按引用更新）
     */
    private function pushSheetReference(string $sheet, string $expression, int &$i): void
    {
        $first = $this->readRefToken($expression, $i);
        if ($first === null) {
            self::fail('#REF!');
        }
        $first['sheet'] = $sheet;
        $length = strlen($expression);
        if ($i + 1 < $length && $expression[$i] === ':' && $this->peekRef($expression, $i + 1) !== null) {
            $i++;
            $second = $this->readRefToken($expression, $i);
            if ($second === null) {
                self::fail('#REF!');
            }
            $this->tokens[] = ['type' => 'RANGE', 'value' => [
                'sheet1' => $sheet,
                'ref1' => $first['ref'],
                'sheet2' => $sheet,
                'ref2' => $second['ref'],
            ]];

            return;
        }
        $this->tokens[] = ['type' => 'REF', 'value' => $first];
    }

    /**
     * 从当前游标读取一个单元格引用（如 $C$3）。
     *
     * @param  string  $expression  公式文本
     * @param  int  $i  游标（按引用更新）
     * @return ?array{sheet:string,ref:string} 引用描述
     */
    private function readRefToken(string $expression, int &$i): ?array
    {
        if (preg_match('/\G(\$?[A-Za-z]{1,3}\$?[1-9]\d{0,6})/', $expression, $matches, 0, $i) !== 1) {
            return null;
        }
        $i += strlen($matches[1]);

        return ['sheet' => '', 'ref' => strtoupper(str_replace('$', '', $matches[1]))];
    }

    /**
     * 预判下一位置是否为单元格引用（用于识别区域冒号）。
     *
     * @param  string  $expression  公式文本
     * @param  int  $i  位置
     * @return ?string 引用文本
     */
    private function peekRef(string $expression, int $i): ?string
    {
        return preg_match('/\G(\$?[A-Za-z]{1,3}\$?[1-9]\d{0,6})/', $expression, $matches, 0, $i) === 1
            ? $matches[1] : null;
    }

    /* ------------------------------------------------------------------------
     * 语法分析（优先级由低到高）
     * ---------------------------------------------------------------------- */

    /**
     * 比较运算：= <> < <= > >=
     *
     * @return mixed 计算结果
     */
    private function parseComparison(): mixed
    {
        $left = $this->parseConcat();
        while ($this->peekType() === 'OP' && in_array($this->peekValue(), ['=', '<>', '<', '<=', '>', '>='], true)) {
            $operator = $this->consumeValue();
            $right = $this->parseConcat();
            $left = $this->compare(self::scalar($left), self::scalar($right), (string) $operator);
        }

        return $left;
    }

    /**
     * 字符串连接 &
     *
     * @return mixed 计算结果
     */
    private function parseConcat(): mixed
    {
        $left = $this->parseAdditive();
        while ($this->peekType() === 'OP' && $this->peekValue() === '&') {
            $this->pos++;
            $right = $this->parseAdditive();
            $left = $this->asText(self::scalar($left)).$this->asText(self::scalar($right));
        }

        return $left;
    }

    /**
     * 加减法
     *
     * @return mixed 计算结果
     */
    private function parseAdditive(): mixed
    {
        $left = $this->parseMultiplicative();
        while ($this->peekType() === 'OP' && ($this->peekValue() === '+' || $this->peekValue() === '-')) {
            $operator = $this->consumeValue();
            $right = $this->parseMultiplicative();
            $a = $this->toNumber(self::scalar($left));
            $b = $this->toNumber(self::scalar($right));
            $left = $operator === '+' ? $a + $b : $a - $b;
        }

        return $left;
    }

    /**
     * 乘除法
     *
     * @return mixed 计算结果
     */
    private function parseMultiplicative(): mixed
    {
        $left = $this->parsePower();
        while ($this->peekType() === 'OP' && ($this->peekValue() === '*' || $this->peekValue() === '/')) {
            $operator = $this->consumeValue();
            $right = $this->parsePower();
            $a = $this->toNumber(self::scalar($left));
            $b = $this->toNumber(self::scalar($right));
            if ($operator === '/' && $b == 0.0) {
                self::fail('#DIV/0!');
            }
            $left = $operator === '*' ? $a * $b : $a / $b;
        }

        return $left;
    }

    /**
     * 幂运算（右结合）与百分号后缀
     *
     * @return mixed 计算结果
     */
    private function parsePower(): mixed
    {
        $left = $this->parseUnary();
        if ($this->peekType() === 'OP' && $this->peekValue() === '^') {
            $this->pos++;
            $right = $this->parsePower();
            $result = pow($this->toNumber(self::scalar($left)), $this->toNumber(self::scalar($right)));
            if (! is_finite($result)) {
                self::fail('#NUM!');
            }

            return $result;
        }
        while ($this->peekType() === 'OP' && $this->peekValue() === '%') {
            $this->pos++;
            $left = $this->toNumber(self::scalar($left)) / 100.0;
        }

        return $left;
    }

    /**
     * 一元正负号
     *
     * @return mixed 计算结果
     */
    private function parseUnary(): mixed
    {
        if ($this->peekType() === 'OP' && ($this->peekValue() === '+' || $this->peekValue() === '-')) {
            $operator = $this->consumeValue();
            $value = $this->toNumber(self::scalar($this->parseUnary()));

            return $operator === '-' ? -$value : $value;
        }

        return $this->parsePrimary();
    }

    /**
     * 基本表达式：数字、字符串、布尔、错误、引用、区域、函数、括号
     *
     * @return mixed 计算结果
     */
    private function parsePrimary(): mixed
    {
        $this->tick();
        $token = $this->tokens[$this->pos] ?? null;
        if ($token === null) {
            self::fail('#VALUE!');
        }
        switch ($token['type']) {
            case 'NUM':
            case 'STR':
            case 'BOOL':
            case 'ARRAY':
                $this->pos++;

                return $token['value'];
            case 'ERR':
                $this->pos++;
                self::fail((string) $token['value']);
            case 'REF':
                $this->pos++;
                $info = $token['value'];
                $sheet = ($info['sheet'] !== '' ? $info['sheet'] : $this->currentSheet);
                $coords = self::coordToIndex((string) $info['ref']);
                if ($coords[0] >= 0) {
                    $this->lastRef = ['row' => $coords[0] + 1, 'col' => $coords[1] + 1];
                }
                // 无工作表前缀的区域 C2:C4（或带 $ 的绝对区域）
                if (($this->tokens[$this->pos]['type'] ?? '') === 'COLON'
                    && ($this->tokens[$this->pos + 1]['type'] ?? '') === 'REF') {
                    $this->pos += 2;
                    $second = $this->tokens[$this->pos - 1]['value'];

                    return $this->resolveRange([
                        'sheet1' => (string) $info['sheet'],
                        'ref1' => (string) $info['ref'],
                        'sheet2' => (string) ($second['sheet'] ?? ''),
                        'ref2' => (string) $second['ref'],
                    ]);
                }

                return $this->value($sheet, (string) $info['ref']);
            case 'RANGE':
                $this->pos++;
                $coords = self::coordToIndex((string) $token['value']['ref1']);
                if ($coords[0] >= 0) {
                    $this->lastRef = ['row' => $coords[0] + 1, 'col' => $coords[1] + 1];
                }

                return $this->resolveRange($token['value']);
            case 'IDENT':
                $this->pos++;

                return $this->resolveDefinedName((string) $token['value']);
            case 'FUNC':
                $this->pos++;
                if (($this->tokens[$this->pos]['type'] ?? '') !== 'LP') {
                    self::fail('#NAME?');
                }
                $this->pos++;
                $args = [];
                $lazy = in_array((string) $token['value'], self::LAZY_FUNCTIONS, true);
                if (($this->tokens[$this->pos]['type'] ?? '') !== 'RP') {
                    if ($lazy) {
                        $start = $this->pos;
                        $this->skipArgumentTokens();
                        $args[] = ['__lazy__' => array_slice($this->tokens, $start, $this->pos - $start)];
                    } else {
                        $args[] = $this->parseComparison();
                    }
                    while (($this->tokens[$this->pos]['type'] ?? '') === 'COMMA') {
                        $this->pos++;
                        if ($lazy) {
                            $start = $this->pos;
                            $this->skipArgumentTokens();
                            $args[] = ['__lazy__' => array_slice($this->tokens, $start, $this->pos - $start)];
                        } else {
                            $args[] = $this->parseComparison();
                        }
                    }
                }
                if (($this->tokens[$this->pos]['type'] ?? '') !== 'RP') {
                    self::fail('#VALUE!');
                }
                $this->pos++;

                return $this->callFunction((string) $token['value'], $args);
            case 'LP':
                $this->pos++;
                $inner = $this->parseComparison();
                if (($this->tokens[$this->pos]['type'] ?? '') !== 'RP') {
                    self::fail('#VALUE!');
                }
                $this->pos++;

                return $inner;
            default:
                self::fail('#VALUE!');
        }
    }

    /**
     * 跳过一个函数实参对应的词法单元（停在 COMMA 或 RP 处），供惰性求值使用。
     */
    private function skipArgumentTokens(): void
    {
        $depth = 0;
        $total = count($this->tokens);
        while ($this->pos < $total) {
            $type = $this->tokens[$this->pos]['type'];
            if ($type === 'LP') {
                $depth++;
            } elseif ($type === 'RP') {
                if ($depth === 0) {
                    return;
                }
                $depth--;
            } elseif ($type === 'COMMA' && $depth === 0) {
                return;
            }
            $this->pos++;
        }
    }

    /**
     * 求值单个惰性实参；公式错误被转换为标准错误码字符串而非中断外层函数。
     *
     * @param  mixed  $arg  实参（普通值或惰性词法切片）
     * @return mixed 求值结果
     */
    private function evaluateLazy(mixed $arg): mixed
    {
        if (! is_array($arg) || ! isset($arg['__lazy__']) || ! is_array($arg['__lazy__'])) {
            return $arg;
        }
        $savedTokens = $this->tokens;
        $savedPos = $this->pos;
        $this->tokens = $arg['__lazy__'];
        $this->pos = 0;
        try {
            $result = $this->parseComparison();
            if ($this->pos < count($this->tokens)) {
                return '#VALUE!';
            }

            return is_array($result) ? (self::firstScalar($result) ?? 0) : $result;
        } catch (FormulaError $error) {
            return $error->errorCode;
        } finally {
            $this->tokens = $savedTokens;
            $this->pos = $savedPos;
        }
    }

    /**
     * 展开单元格区域为二维数组（行优先）。
     *
     * @param  array<string,string>  $spec  sheet1/ref1/sheet2/ref2
     * @return array<int,array<int,mixed>> 单元格值矩阵
     */
    private function resolveRange(array $spec): array
    {
        [$r1, $c1] = self::coordToIndex($spec['ref1']);
        [$r2, $c2] = self::coordToIndex($spec['ref2']);
        if ($r1 < 0 || $c1 < 0 || $r2 < 0 || $c2 < 0) {
            self::fail('#REF!');
        }
        $sheet = $spec['sheet1'] !== '' ? $spec['sheet1'] : $this->currentSheet;
        if ($spec['sheet2'] !== '' && $spec['sheet2'] !== $spec['sheet1'] && $spec['sheet2'] !== '') {
            // 3D 引用仅取首表，避免跨多表无界展开
            $sheet = $spec['sheet1'] !== '' ? $spec['sheet1'] : $this->currentSheet;
        }
        $minRow = min($r1, $r2);
        $maxRow = max($r1, $r2);
        $minCol = min($c1, $c2);
        $maxCol = max($c1, $c2);
        if (($maxRow - $minRow + 1) * ($maxCol - $minCol + 1) > self::MAX_RANGE_CELLS) {
            self::fail('#REF!');
        }
        $matrix = [];
        for ($row = $minRow; $row <= $maxRow; $row++) {
            $line = [];
            for ($col = $minCol; $col <= $maxCol; $col++) {
                $line[] = $this->value($sheet, Cell::indexToColumn($col).($row + 1));
            }
            $matrix[] = $line;
        }

        return $matrix;
    }

    /* ------------------------------------------------------------------------
     * 函数分派与实现（确定性白名单）
     * ---------------------------------------------------------------------- */

    /**
     * 调用白名单函数；未知函数统一返回 #NAME?。
     *
     * @param  string  $name  函数大写名
     * @param  array<int,mixed>  $args  已求值参数（区域为二维数组）
     * @return mixed 函数结果
     */
    private function callFunction(string $name, array $args): mixed
    {
        return match ($name) {
            // 聚合统计
            'SUM' => $this->fnSum($args),
            'AVERAGE', 'AVERAGEA' => $this->fnAverage($args, $name === 'AVERAGEA'),
            'COUNT' => $this->countNumeric($this->flatten($args)),
            'COUNTA' => $this->countNonEmpty($this->flatten($args)),
            'COUNTBLANK' => $this->countBlank($this->flatten($args)),
            'MIN', 'MINA' => $this->fnMinMax($args, false, $name === 'MINA'),
            'MAX', 'MAXA' => $this->fnMinMax($args, true, $name === 'MAXA'),
            'PRODUCT' => $this->fnProduct($args),
            'SUMPRODUCT' => $this->fnSumProduct($args),
            'SUMIF' => $this->fnSumIf($args),
            'SUMIFS' => $this->fnSumIfs($args),
            'COUNTIF' => $this->fnCountIf($args),
            'COUNTIFS' => $this->fnCountIfs($args),
            'AVERAGEIF' => $this->fnAverageIf($args),
            'AVERAGEIFS' => $this->fnAverageIfs($args),
            'MEDIAN' => $this->fnMedian($args),

            // 数学与三角
            'ABS' => abs($this->toNumber($this->arg($args, 0))),
            'ROUND' => $this->fnRound($args, 'round'),
            'ROUNDUP' => $this->fnRound($args, 'up'),
            'ROUNDDOWN' => $this->fnRound($args, 'down'),
            'INT' => (float) floor($this->toNumber($this->arg($args, 0))),
            'TRUNC' => $this->fnTrunc($args),
            'MOD' => $this->fnMod($args),
            'POWER' => $this->fnPower($args),
            'SQRT' => $this->fnSqrt($args),
            'SIGN' => (float) ($this->toNumber($this->arg($args, 0)) <=> 0),
            'EXP' => $this->fnExp($args),
            'LN' => $this->fnLog($args, 'ln'),
            'LOG', 'LOG10' => $this->fnLog($args, $name === 'LOG10' ? 'log10' : 'log'),
            'PI' => M_PI,
            'FACT' => $this->fnFact($args),
            'QUOTIENT' => (float) intdiv((int) $this->toNumber($this->arg($args, 0)), (int) $this->callDivisor($args)),
            'CEILING' => $this->fnCeiling($args),
            'FLOOR' => $this->fnFloor($args),
            'SUMSQ' => $this->fnSumSq($args),
            'GCD' => $this->fnGcd($args),
            'LCM' => $this->fnLcm($args),

            // 逻辑与信息
            'IF' => $this->fnIf($args),
            'IFS' => $this->fnIfs($args),
            'AND' => $this->fnAnd($args),
            'OR' => $this->fnOr($args),
            'NOT' => ! $this->toBool($this->arg($args, 0)),
            'XOR' => $this->fnXor($args),
            'IFERROR' => $this->fnIfError($args, false),
            'IFNA' => $this->fnIfError($args, true),
            'ISBLANK' => $this->isEmptyValue($this->arg($args, 0)),
            'ISNUMBER' => is_int($this->arg($args, 0)) || is_float($this->arg($args, 0)) || (is_string($this->arg($args, 0)) && is_numeric($this->arg($args, 0))),
            'ISTEXT' => is_string($this->arg($args, 0)) && ! self::isError($this->arg($args, 0)),
            'ISLOGICAL' => is_bool($this->arg($args, 0)),
            'ISERROR' => self::isError($this->arg($args, 0)),
            'ISNA' => $this->arg($args, 0) === '#N/A',
            'N' => $this->fnN($args),
            'T' => is_string($this->arg($args, 0)) && ! self::isError($this->arg($args, 0)) ? $this->arg($args, 0) : '',
            'TYPE' => $this->fnType($args),
            'NA' => '#N/A',
            'TRUE' => true,
            'FALSE' => false,

            // 文本处理
            'CONCAT', 'CONCATENATE' => $this->fnConcat($args),
            'TEXTJOIN' => $this->fnTextJoin($args),
            'LEN' => mb_strlen($this->asText($this->arg($args, 0)), 'UTF-8'),
            'LEFT' => $this->fnLeft($args),
            'RIGHT' => $this->fnRight($args),
            'MID' => $this->fnMid($args),
            'UPPER' => mb_strtoupper($this->asText($this->arg($args, 0)), 'UTF-8'),
            'LOWER' => mb_strtolower($this->asText($this->arg($args, 0)), 'UTF-8'),
            'PROPER' => mb_convert_case($this->asText($this->arg($args, 0)), MB_CASE_TITLE, 'UTF-8'),
            'TRIM' => trim(preg_replace('/ +/u', ' ', $this->asText($this->arg($args, 0))) ?? ''),
            'CLEAN' => preg_replace('/[\x00-\x1F]/', '', $this->asText($this->arg($args, 0))) ?? '',
            'SUBSTITUTE' => $this->fnSubstitute($args),
            'REPLACE' => $this->fnReplace($args),
            'FIND' => $this->fnFind($args, false),
            'SEARCH' => $this->fnFind($args, true),
            'REPT' => $this->fnRept($args),
            'VALUE' => $this->toNumber($this->arg($args, 0)),
            'TEXT' => $this->fnText($args),
            'EXACT' => $this->asText($this->arg($args, 0)) === $this->asText($this->arg($args, 1)),
            'CHAR' => $this->fnChar($args),
            'CODE' => ord((string) $this->arg($args, 0)),

            // 查找与引用
            'VLOOKUP' => $this->fnVLookup($args),
            'HLOOKUP' => $this->fnHLookup($args),
            'INDEX' => $this->fnIndex($args),
            'MATCH' => $this->fnMatch($args),
            'CHOOSE' => $this->fnChoose($args),
            'ROW' => $this->fnRowCol($args, true),
            'COLUMN' => $this->fnRowCol($args, false),
            'ROWS' => $this->fnRowsCols($args, true),
            'COLUMNS' => $this->fnRowsCols($args, false),

            // 日期与时间
            'DATE' => $this->fnDate($args),
            'DATEVALUE' => $this->parseDateSerial($this->asText($this->arg($args, 0))),
            'YEAR' => $this->fnDatePart($args, 'Y'),
            'MONTH' => $this->fnDatePart($args, 'n'),
            'DAY' => $this->fnDatePart($args, 'j'),
            'HOUR' => $this->fnDatePart($args, 'G'),
            'MINUTE' => $this->fnDatePart($args, 'i'),
            'SECOND' => $this->fnDatePart($args, 's'),
            'DAYS' => $this->fnDays($args),
            'WEEKDAY' => $this->fnWeekday($args),
            'EOMONTH' => $this->fnMonthShift($args, true),
            'EDATE' => $this->fnMonthShift($args, false),
            'TODAY' => (float) (int) (gmmktime(0, 0, 0) - gmmktime(0, 0, 0, 1, 1, 1970)) / 86400 + 25569,
            'NOW' => (microtime(true) - gmmktime(0, 0, 0, 1, 1, 1970)) / 86400 + 25569,

            default => $this->callFinancialFunction($name, $args),
        };
    }

    /**
     * SUM：数值求和，忽略区域中的文本、布尔与空值，错误值向上传播。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 求和结果
     */
    private function fnSum(array $args): float
    {
        $sum = 0.0;
        foreach ($this->flatten($args) as $value) {
            if (is_array($value)) {
                continue;
            }
            if (self::isError($value)) {
                self::fail((string) $value);
            }
            if (is_int($value) || is_float($value) || (is_string($value) && $value !== '' && is_numeric($value))) {
                $sum += (float) $value;
            }
        }

        return $sum;
    }

    /**
     * AVERAGE：仅对数值求平均，无数值时 #DIV/0!。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $includeAll  AVERAGEA 把文本按 0、TRUE 按 1 计入
     * @return float 平均值
     */
    private function fnAverage(array $args, bool $includeAll): float
    {
        $values = $this->numericValues($args, $includeAll);
        if ($values === []) {
            self::fail('#DIV/0!');
        }

        return array_sum($values) / count($values);
    }

    /**
     * MIN / MAX
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $isMax  是否取最大值
     * @param  bool  $includeAll  MINA/MAXA 模式
     * @return float 极值
     */
    private function fnMinMax(array $args, bool $isMax, bool $includeAll): float
    {
        $values = $this->numericValues($args, $includeAll);
        if ($values === []) {
            return 0.0;
        }

        return $isMax ? max($values) : min($values);
    }

    /**
     * PRODUCT
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 乘积
     */
    private function fnProduct(array $args): float
    {
        $values = $this->numericValues($args, false);
        if ($values === []) {
            return 0.0;
        }

        return array_product($values);
    }

    /**
     * SUMPRODUCT：同尺寸数组逐元素相乘再求和。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnSumProduct(array $args): float
    {
        if ($args === []) {
            self::fail('#VALUE!');
        }
        $vectors = array_map(fn (mixed $arg): array => $this->flattenVector($arg), $args);
        $count = count($vectors[0]);
        foreach ($vectors as $vector) {
            if (count($vector) !== $count) {
                self::fail('#VALUE!');
            }
        }
        $sum = 0.0;
        for ($i = 0; $i < $count; $i++) {
            $product = 1.0;
            foreach ($vectors as $vector) {
                $cell = $vector[$i];
                if (self::isError($cell)) {
                    self::fail((string) $cell);
                }
                $product *= is_numeric($cell) ? (float) $cell : 0.0;
            }
            $sum += $product;
        }

        return $sum;
    }

    /**
     * SUMIF(range, criteria, [sum_range])
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 条件求和
     */
    private function fnSumIf(array $args): float
    {
        if (count($args) < 2) {
            self::fail('#VALUE!');
        }
        $range = $this->flattenVector($args[0]);
        $criteria = self::scalar($args[1]);
        $sumRange = isset($args[2]) ? $this->flattenVector($args[2]) : $range;
        $sum = 0.0;
        foreach ($range as $index => $cell) {
            if (! $this->matchCriteria($cell, $criteria)) {
                continue;
            }
            $target = $sumRange[$index] ?? null;
            if (is_numeric($target)) {
                $sum += (float) $target;
            }
        }

        return $sum;
    }

    /**
     * SUMIFS(sum_range, criteria_range1, criteria1, ...)
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 多条件求和
     */
    private function fnSumIfs(array $args): float
    {
        if (count($args) < 3) {
            self::fail('#VALUE!');
        }
        $sumRange = $this->flattenVector($args[0]);
        $criteriaPairs = $this->extractCriteriaPairs($args, 1);
        $sum = 0.0;
        foreach ($sumRange as $index => $cell) {
            if (! $this->matchAllPairs($criteriaPairs, $index)) {
                continue;
            }
            if (is_numeric($cell)) {
                $sum += (float) $cell;
            }
        }

        return $sum;
    }

    /**
     * COUNTIF(range, criteria)
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return int 计数
     */
    private function fnCountIf(array $args): int
    {
        if (count($args) < 2) {
            self::fail('#VALUE!');
        }
        $range = $this->flattenVector($args[0]);
        $criteria = self::scalar($args[1]);
        $count = 0;
        foreach ($range as $cell) {
            if ($this->matchCriteria($cell, $criteria)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * COUNTIFS(criteria_range1, criteria1, ...)
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return int 多条件计数
     */
    private function fnCountIfs(array $args): int
    {
        $pairs = $this->extractCriteriaPairs($args, 0);
        $count = 0;
        $firstRange = $pairs === [] ? [] : $pairs[0][0];
        foreach (array_keys($firstRange) as $index) {
            if ($this->matchAllPairs($pairs, $index)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * AVERAGEIF(range, criteria, [average_range])
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 条件平均
     */
    private function fnAverageIf(array $args): float
    {
        if (count($args) < 2) {
            self::fail('#VALUE!');
        }
        $range = $this->flattenVector($args[0]);
        $criteria = self::scalar($args[1]);
        $avgRange = isset($args[2]) ? $this->flattenVector($args[2]) : $range;
        $values = [];
        foreach ($range as $index => $cell) {
            if ($this->matchCriteria($cell, $criteria) && is_numeric($avgRange[$index] ?? null)) {
                $values[] = (float) $avgRange[$index];
            }
        }
        if ($values === []) {
            self::fail('#DIV/0!');
        }

        return array_sum($values) / count($values);
    }

    /**
     * AVERAGEIFS(average_range, criteria_range1, criteria1, ...)
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 多条件平均
     */
    private function fnAverageIfs(array $args): float
    {
        if (count($args) < 3) {
            self::fail('#VALUE!');
        }
        $avgRange = $this->flattenVector($args[0]);
        $pairs = $this->extractCriteriaPairs($args, 1);
        $values = [];
        foreach ($avgRange as $index => $cell) {
            if ($this->matchAllPairs($pairs, $index) && is_numeric($cell)) {
                $values[] = (float) $cell;
            }
        }
        if ($values === []) {
            self::fail('#DIV/0!');
        }

        return array_sum($values) / count($values);
    }

    /**
     * MEDIAN
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 中位数
     */
    private function fnMedian(array $args): float
    {
        $values = $this->numericValues($args, false);
        if ($values === []) {
            self::fail('#NUM!');
        }
        sort($values, SORT_NUMERIC);
        $mid = intdiv(count($values), 2);

        return count($values) % 2 === 1
            ? (float) $values[$mid]
            : ((float) $values[$mid - 1] + (float) $values[$mid]) / 2.0;
    }

    /**
     * ROUND / ROUNDUP / ROUNDDOWN
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  string  $mode  取整模式
     * @return float 结果
     */
    private function fnRound(array $args, string $mode): float
    {
        $number = $this->toNumber($this->arg($args, 0));
        $digits = (int) $this->toNumber($this->arg($args, 1, 0));
        $factor = pow(10, abs($digits));
        $scaled = $number * $factor;
        $scaled = match ($mode) {
            'up' => $scaled >= 0 ? ceil($scaled) : floor($scaled),
            'down' => $scaled >= 0 ? floor($scaled) : ceil($scaled),
            default => round($scaled),
        };

        return $scaled / $factor;
    }

    /**
     * TRUNC
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnTrunc(array $args): float
    {
        $number = $this->toNumber($this->arg($args, 0));
        $digits = (int) $this->toNumber($this->arg($args, 1, 0));
        $factor = pow(10, abs($digits));
        $scaled = $number * $factor;

        return ($scaled >= 0 ? floor($scaled) : ceil($scaled)) / $factor;
    }

    /**
     * MOD（Excel 取模结果符号与除数一致）
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnMod(array $args): float
    {
        $divisor = $this->callDivisor($args, 1);
        $dividend = $this->toNumber($this->arg($args, 0));

        return $dividend - $divisor * floor($dividend / $divisor);
    }

    /**
     * 检查除数非零并返回。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  int  $index  参数下标
     * @return float 非零除数
     */
    private function callDivisor(array $args, int $index = 0): float
    {
        $divisor = $this->toNumber($this->arg($args, $index));
        if ($divisor == 0.0) {
            self::fail('#DIV/0!');
        }

        return $divisor;
    }

    /**
     * POWER
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnPower(array $args): float
    {
        $result = pow($this->toNumber($this->arg($args, 0)), $this->toNumber($this->arg($args, 1)));
        if (! is_finite($result)) {
            self::fail('#NUM!');
        }

        return $result;
    }

    /**
     * SQRT
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnSqrt(array $args): float
    {
        $number = $this->toNumber($this->arg($args, 0));
        if ($number < 0) {
            self::fail('#NUM!');
        }

        return sqrt($number);
    }

    /**
     * EXP
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnExp(array $args): float
    {
        $result = exp($this->toNumber($this->arg($args, 0)));
        if (! is_finite($result)) {
            self::fail('#NUM!');
        }

        return $result;
    }

    /**
     * LN / LOG / LOG10
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  string  $base  对数模式
     * @return float 结果
     */
    private function fnLog(array $args, string $base): float
    {
        $number = $this->toNumber($this->arg($args, 0));
        if ($number <= 0) {
            self::fail('#NUM!');
        }
        if ($base === 'ln') {
            return log($number);
        }
        if ($base === 'log10') {
            return log10($number);
        }
        $radix = $this->toNumber($this->arg($args, 1, 10));
        if ($radix <= 0 || $radix == 1.0) {
            self::fail('#NUM!');
        }

        return log($number, $radix);
    }

    /**
     * FACT
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnFact(array $args): float
    {
        $number = (int) floor($this->toNumber($this->arg($args, 0)));
        if ($number < 0 || $number > 170) {
            self::fail('#NUM!');
        }
        $result = 1.0;
        for ($i = 2; $i <= $number; $i++) {
            $result *= $i;
        }

        return $result;
    }

    /**
     * CEILING
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnCeiling(array $args): float
    {
        $number = $this->toNumber($this->arg($args, 0));
        $significance = $this->toNumber($this->arg($args, 1, 1));
        if ($significance == 0.0) {
            return 0.0;
        }

        return ceil($number / $significance) * $significance;
    }

    /**
     * FLOOR
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnFloor(array $args): float
    {
        $number = $this->toNumber($this->arg($args, 0));
        $significance = $this->toNumber($this->arg($args, 1, 1));
        if ($significance == 0.0) {
            self::fail('#DIV/0!');
        }

        return floor($number / $significance) * $significance;
    }

    /**
     * SUMSQ
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnSumSq(array $args): float
    {
        $sum = 0.0;
        foreach ($this->numericValues($args, false) as $number) {
            $sum += $number * $number;
        }

        return $sum;
    }

    /**
     * GCD
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnGcd(array $args): float
    {
        $numbers = array_map(fn (mixed $v): int => abs((int) $this->toNumber($v)), $this->flatten($args));
        if ($numbers === []) {
            self::fail('#NUM!');
        }
        $result = 0;
        foreach ($numbers as $number) {
            $result = $this->gcdInt($result, $number);
        }

        return (float) $result;
    }

    /**
     * LCM
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 结果
     */
    private function fnLcm(array $args): float
    {
        $numbers = array_map(fn (mixed $v): int => abs((int) $this->toNumber($v)), $this->flatten($args));
        if ($numbers === []) {
            self::fail('#NUM!');
        }
        $result = 1;
        foreach ($numbers as $number) {
            if ($number === 0) {
                return 0.0;
            }
            $gcd = $this->gcdInt($result, $number);
            $result = (int) ($result / max(1, $gcd) * $number);
            if ($result > PHP_INT_MAX / max(1, $number)) {
                self::fail('#NUM!');
            }
        }

        return (float) $result;
    }

    /**
     * 整数最大公约数
     *
     * @param  int  $a  参数 a
     * @param  int  $b  参数 b
     * @return int 最大公约数
     */
    private function gcdInt(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }

    /**
     * IF / IFS 的布尔条件判断
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return mixed 结果
     */
    private function fnIf(array $args): mixed
    {
        $condition = self::scalar($this->evaluateLazy($args[0] ?? null));
        if (self::isError($condition)) {
            self::fail((string) $condition);
        }

        return $this->evaluateLazy($this->toBool($condition) ? ($args[1] ?? true) : ($args[2] ?? false));
    }

    /**
     * IFS(cond1, value1, cond2, value2, ...)
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return mixed 结果
     */
    private function fnIfs(array $args): mixed
    {
        $total = count($args);
        for ($i = 0; $i + 1 < $total; $i += 2) {
            $condition = self::scalar($this->evaluateLazy($args[$i]));
            if (self::isError($condition)) {
                self::fail((string) $condition);
            }
            if ($this->toBool($condition)) {
                return $this->evaluateLazy($args[$i + 1]);
            }
        }

        return '#N/A';
    }

    /**
     * AND / OR（错误值向上传播）
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $isOr  是否 OR
     * @return bool 结果
     */
    private function fnLogical(array $args, bool $isOr): bool
    {
        $values = $this->flatten($args);
        $result = ! $isOr;
        foreach ($values as $value) {
            if (self::isError($value)) {
                self::fail((string) $value);
            }
            if (is_array($value) || $this->isEmptyValue($value)) {
                continue;
            }
            $truth = $this->toBool($value);
            $result = $isOr ? ($result || $truth) : ($result && $truth);
        }

        return $result;
    }

    /**
     * AND
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return bool 结果
     */
    private function fnAnd(array $args): bool
    {
        return $this->fnLogical($args, false);
    }

    /**
     * OR
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return bool 结果
     */
    private function fnOr(array $args): bool
    {
        return $this->fnLogical($args, true);
    }

    /**
     * XOR
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return bool 结果
     */
    private function fnXor(array $args): bool
    {
        $result = false;
        foreach ($this->flatten($args) as $value) {
            if (self::isError($value)) {
                self::fail((string) $value);
            }
            if (is_array($value) || $this->isEmptyValue($value)) {
                continue;
            }
            $result = $result xor $this->toBool($value);
        }

        return $result;
    }

    /**
     * IFERROR / IFNA
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $onlyNa  仅 #N/A 时替换
     * @return mixed 结果
     */
    private function fnIfError(array $args, bool $onlyNa): mixed
    {
        $value = self::scalar($this->evaluateLazy($args[0] ?? null));
        $isHit = $onlyNa ? $value === '#N/A' : self::isError($value);

        return $isHit ? $this->evaluateLazy($args[1] ?? '') : $value;
    }

    /**
     * N(value)
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return mixed 结果
     */
    private function fnN(array $args): mixed
    {
        $value = self::scalar($args[0] ?? null);
        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        if (self::isError($value)) {
            return $value;
        }

        return 0.0;
    }

    /**
     * TYPE(value)：1 数值 / 2 文本 / 4 布尔 / 16 错误
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return int 类型码
     */
    private function fnType(array $args): int
    {
        $value = self::scalar($args[0] ?? null);
        if (self::isError($value)) {
            return 16;
        }
        if (is_bool($value)) {
            return 4;
        }
        if (is_int($value) || is_float($value)) {
            return 1;
        }
        if (is_string($value) && $value !== '' && is_numeric($value)) {
            return 1;
        }

        return 2;
    }

    /**
     * CONCAT / CONCATENATE
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return string 拼接结果
     */
    private function fnConcat(array $args): string
    {
        $parts = [];
        foreach ($this->flatten($args) as $value) {
            if (self::isError($value)) {
                self::fail((string) $value);
            }
            if (! is_array($value)) {
                $parts[] = $this->asText($value);
            }
        }

        return implode('', $parts);
    }

    /**
     * TEXTJOIN(delimiter, ignore_empty, text1, ...)
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return string 拼接结果
     */
    private function fnTextJoin(array $args): string
    {
        $delimiter = $this->asText(self::scalar($args[0] ?? ''));
        $ignoreEmpty = $this->toBool(self::scalar($args[1] ?? false));
        $parts = [];
        foreach ($this->flatten(array_slice($args, 2)) as $value) {
            if (is_array($value)) {
                continue;
            }
            $text = $this->asText($value);
            if ($ignoreEmpty && $text === '') {
                continue;
            }
            $parts[] = $text;
        }

        return implode($delimiter, $parts);
    }

    /**
     * LEFT
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return string 结果
     */
    private function fnLeft(array $args): string
    {
        $text = $this->asText($this->arg($args, 0));
        $count = (int) $this->toNumber($this->arg($args, 1, 1));
        if ($count < 0) {
            self::fail('#VALUE!');
        }

        return $count === 0 ? '' : mb_substr($text, 0, $count, 'UTF-8');
    }

    /**
     * RIGHT
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return string 结果
     */
    private function fnRight(array $args): string
    {
        $text = $this->asText($this->arg($args, 0));
        $count = (int) $this->toNumber($this->arg($args, 1, 1));
        if ($count < 0) {
            self::fail('#VALUE!');
        }

        return $count === 0 ? '' : mb_substr($text, -$count, null, 'UTF-8');
    }

    /**
     * MID
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return string 结果
     */
    private function fnMid(array $args): string
    {
        $text = $this->asText($this->arg($args, 0));
        $start = (int) $this->toNumber($this->arg($args, 1));
        $count = (int) $this->toNumber($this->arg($args, 2));
        if ($start < 1 || $count < 0) {
            self::fail('#VALUE!');
        }

        return mb_substr($text, $start - 1, $count, 'UTF-8');
    }

    /**
     * SUBSTITUTE
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return string 结果
     */
    private function fnSubstitute(array $args): string
    {
        $text = $this->asText($this->arg($args, 0));
        $old = $this->asText($this->arg($args, 1));
        $new = $this->asText($this->arg($args, 2));
        if ($old === '') {
            return $text;
        }
        $which = isset($args[3]) ? (int) $this->toNumber($args[3]) : 0;
        if ($which <= 0) {
            return str_replace($old, $new, $text);
        }
        $position = -1;
        for ($i = 0; $i < $which; $i++) {
            $position = strpos($text, $old, $position + 1);
            if ($position === false) {
                return $text;
            }
        }

        return substr_replace($text, $new, $position, strlen($old));
    }

    /**
     * REPLACE
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return string 结果
     */
    private function fnReplace(array $args): string
    {
        $text = $this->asText($this->arg($args, 0));
        $start = (int) $this->toNumber($this->arg($args, 1));
        $count = (int) $this->toNumber($this->arg($args, 2));
        $new = $this->asText($this->arg($args, 3));
        if ($start < 1 || $count < 0) {
            self::fail('#VALUE!');
        }
        $startByte = strlen(mb_substr($text, 0, $start - 1, 'UTF-8'));
        $lengthByte = strlen(mb_substr($text, $start - 1, $count, 'UTF-8'));

        return substr_replace($text, $new, $startByte, $lengthByte);
    }

    /**
     * FIND / SEARCH：返回 1 起始字符位置。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $ignoreCase  SEARCH 忽略大小写并支持 * ? 通配符
     * @return int|string 位置或 #VALUE!
     */
    private function fnFind(array $args, bool $ignoreCase): int|string
    {
        $needle = $this->asText($this->arg($args, 0));
        $haystack = $this->asText($this->arg($args, 1));
        $start = max(1, (int) $this->toNumber($this->arg($args, 2, 1)));
        $offset = $start - 1;
        $subject = mb_substr($haystack, $offset, null, 'UTF-8');
        if ($ignoreCase) {
            if (strlen($needle) > 4096 || strlen($subject) > 100000) {
                return '#VALUE!';
            }
            // 与 COUNTIF/SUMIF 通配符语义一致：逐字符转义 + ~ 转义 + 惰性量词，防正则注入与回溯攻击
            $pattern = '';
            $needleLength = strlen($needle);
            for ($i = 0; $i < $needleLength; $i++) {
                $char = $needle[$i];
                if ($char === '~' && $i + 1 < $needleLength && in_array($needle[$i + 1], ['*', '?', '~'], true)) {
                    $pattern .= preg_quote($needle[$i + 1], '/');
                    $i++;
                    continue;
                }
                if ($char === '*') {
                    $pattern .= '.*?';
                    continue;
                }
                if ($char === '?') {
                    $pattern .= '.';
                    continue;
                }
                $pattern .= preg_quote($char, '/');
            }
            $found = @preg_match('/'.$pattern.'/iu', $subject, $matches, PREG_OFFSET_CAPTURE);
            if ($found !== 1 || preg_last_error() !== PREG_NO_ERROR) {
                return '#VALUE!';
            }

            return mb_strlen(substr($subject, 0, $matches[0][1]), 'UTF-8') + $start;
        }
        $position = mb_strpos($subject, $needle, 0, 'UTF-8');

        return $position === false ? '#VALUE!' : $position + $start;
    }

    /**
     * CHAR：仅接受 1..255，避免 chr() 越界触发 PHP 8.4+ 弃用警告
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return string 结果
     */
    private function fnChar(array $args): string
    {
        $code = (int) round($this->toNumber($this->arg($args, 0)));
        if ($code < 1 || $code > 255) {
            self::fail('#VALUE!');
        }

        return chr($code);
    }

    /**
     * REPT
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return string 结果
     */
    private function fnRept(array $args): string
    {
        $text = $this->asText($this->arg($args, 0));
        $times = (int) $this->toNumber($this->arg($args, 1));
        if ($times < 0 || $times * max(1, strlen($text)) > 100000) {
            self::fail('#VALUE!');
        }

        return str_repeat($text, $times);
    }

    /**
     * TEXT(value, format)：支持常用数字/百分比/货币/日期占位符。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return string 格式化文本
     */
    private function fnText(array $args): string
    {
        $value = self::scalar($args[0] ?? null);
        $format = $this->asText($this->arg($args, 1));
        if (preg_match('/[ymdhs]/i', preg_replace('/"[^"]*"|\[[^\]]*\]/u', '', $format) ?? '') === 1) {
            $date = $this->serialToDate($this->toNumber($value));

            return $date->format($this->excelDateFormatToPhp($format));
        }
        $number = $this->toNumber($value);
        if (! is_finite($number)) {
            self::fail('#NUM!');
        }
        $decimals = preg_match('/\.([0#]+)/', $format, $matches) === 1 ? min(30, strlen($matches[1])) : 0;
        $thousands = str_contains($format, ',') ? ',' : '';
        $percent = str_contains($format, '%');
        if ($percent) {
            $number *= 100;
        }
        $formatted = number_format($number, $decimals, '.', $thousands);

        return $percent ? $formatted.'%' : $formatted;
    }

    /**
     * VLOOKUP(lookup, table, col_index, [range_lookup])
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return mixed 结果
     */
    private function fnVLookup(array $args): mixed
    {
        $lookup = self::scalar($args[0] ?? null);
        $table = $args[1] ?? [];
        if (! is_array($table) || $table === []) {
            return '#REF!';
        }
        $colIndex = (int) $this->toNumber($this->arg($args, 2));
        $approximate = isset($args[3]) ? $this->toBool($args[3]) : true;
        if ($colIndex < 1) {
            return '#VALUE!';
        }
        $rows = array_is_list($table) && is_array($table[0] ?? null) ? $table : [$table];
        $best = null;
        $bestKey = null;
        foreach ($rows as $row) {
            $key = self::scalar($row[0] ?? null);
            if (! $approximate) {
                if ($this->criteriaEqual($key, $lookup)) {
                    return self::scalar($row[$colIndex - 1] ?? '#REF!');
                }
                continue;
            }
            if (is_numeric($key) && is_numeric($lookup) && (float) $key <= (float) $lookup) {
                if ($best === null || (float) $key > (float) $bestKey) {
                    $best = $row;
                    $bestKey = (float) $key;
                }
            }
        }

        return $best === null ? '#N/A' : self::scalar($best[$colIndex - 1] ?? '#REF!');
    }

    /**
     * HLOOKUP(lookup, table, row_index, [range_lookup])
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return mixed 结果
     */
    private function fnHLookup(array $args): mixed
    {
        $lookup = self::scalar($args[0] ?? null);
        $table = $args[1] ?? [];
        if (! is_array($table) || $table === []) {
            return '#REF!';
        }
        $rowIndex = (int) $this->toNumber($this->arg($args, 2));
        $approximate = isset($args[3]) ? $this->toBool($args[3]) : true;
        if ($rowIndex < 1) {
            return '#VALUE!';
        }
        $header = is_array($table[0] ?? null) ? $table[0] : $table;
        $bestCol = null;
        $bestKey = null;
        foreach ($header as $col => $key) {
            if (! $approximate) {
                if ($this->criteriaEqual($key, $lookup)) {
                    return self::scalar($table[$rowIndex - 1][$col] ?? '#REF!');
                }
                continue;
            }
            if (is_numeric($key) && is_numeric($lookup) && (float) $key <= (float) $lookup) {
                if ($bestCol === null || (float) $key > (float) $bestKey) {
                    $bestCol = $col;
                    $bestKey = (float) $key;
                }
            }
        }

        return $bestCol === null ? '#N/A' : self::scalar($table[$rowIndex - 1][$bestCol] ?? '#REF!');
    }

    /**
     * INDEX(array, row_num, [col_num])
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return mixed 结果
     */
    private function fnIndex(array $args): mixed
    {
        $array = $args[0] ?? null;
        if (! is_array($array)) {
            return '#REF!';
        }
        $rowNum = (int) $this->toNumber($this->arg($args, 1, 1));
        $colNum = (int) $this->toNumber($this->arg($args, 2, 1));
        if ($rowNum === 0) {
            return array_values($array[0] ?? []);
        }
        if ($colNum === 0) {
            return array_column($array, 0);
        }
        if ($rowNum < 1 || $colNum < 1) {
            return '#VALUE!';
        }

        return self::scalar($array[$rowNum - 1][$colNum - 1] ?? '#REF!');
    }

    /**
     * MATCH(lookup, array, [match_type])
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return int|string 1 起始位置或 #N/A
     */
    private function fnMatch(array $args): int|string
    {
        $lookup = self::scalar($args[0] ?? null);
        $vector = $this->flattenVector($args[1] ?? []);
        $type = (int) $this->toNumber($this->arg($args, 2, 1));
        if ($type === 0) {
            foreach ($vector as $index => $cell) {
                if ($this->criteriaEqual($cell, $lookup)) {
                    return $index + 1;
                }
            }

            return '#N/A';
        }
        $bestIndex = null;
        $bestKey = null;
        foreach ($vector as $index => $cell) {
            if (! is_numeric($cell) || ! is_numeric($lookup)) {
                continue;
            }
            $ok = $type > 0 ? (float) $cell <= (float) $lookup : (float) $cell >= (float) $lookup;
            if (! $ok) {
                continue;
            }
            if ($bestIndex === null || ($type > 0 ? (float) $cell > (float) $bestKey : (float) $cell < (float) $bestKey)) {
                $bestIndex = $index;
                $bestKey = (float) $cell;
            }
        }

        return $bestIndex === null ? '#N/A' : $bestIndex + 1;
    }

    /**
     * CHOOSE(index, value1, ...)
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return mixed 结果
     */
    private function fnChoose(array $args): mixed
    {
        $index = (int) $this->toNumber($this->arg($args, 0));
        if ($index < 1 || ! array_key_exists($index, $args)) {
            return '#VALUE!';
        }

        return self::scalar($args[$index]);
    }

    /**
     * ROW / COLUMN：返回当前单元格或引用首格的行/列号。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $isRow  是否行号
     * @return int 行号或列号
     */
    private function fnRowCol(array $args, bool $isRow): int
    {
        if ($args === []) {
            return $isRow ? ($this->lastRef['row'] ?? 1) : ($this->lastRef['col'] ?? 1);
        }
        $value = self::scalar($args[0]);
        if (is_string($value) && preg_match('/^\$?([A-Za-z]{1,3})\$?([1-9]\d*)$/', trim($value), $m) === 1) {
            return $isRow ? (int) $m[2] : Cell::columnToIndex($m[1]) + 1;
        }
        if (is_array($args[0])) {
            return $isRow ? 1 : 1;
        }

        return 1;
    }

    /** @var array{row:int,col:int} 最近一次解析的单元格引用位置 */
    private array $lastRef = ['row' => 1, 'col' => 1];

    /**
     * ROWS / COLUMNS：返回区域行数/列数。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $isRows  是否行数
     * @return int 尺寸
     */
    private function fnRowsCols(array $args, bool $isRows): int
    {
        $matrix = $args[0] ?? [];
        if (! is_array($matrix)) {
            return 1;
        }
        if ($isRows) {
            return count($matrix);
        }

        return is_array($matrix[0] ?? null) ? count($matrix[0]) : 1;
    }

    /**
     * DATE(year, month, day) → Excel 日期序列号
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 序列号
     */
    private function fnDate(array $args): float
    {
        $year = (int) $this->toNumber($this->arg($args, 0));
        $month = (int) $this->toNumber($this->arg($args, 1));
        $day = (int) $this->toNumber($this->arg($args, 2));
        if ($year < 1900 || $year > 9999) {
            self::fail('#NUM!');
        }
        try {
            // Excel 的 DATE 支持月份/日期为 0 或负数时向前回退（如 DATE(2026,0,1)=2025-12-01）
            $date = (new \DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year), new \DateTimeZone('UTC')))
                ->modify(($month - 1).' months')
                ->modify(($day - 1).' days');
        } catch (\Throwable) {
            self::fail('#NUM!');
        }
        if ((int) $date->format('Y') < 1900 || (int) $date->format('Y') > 9999) {
            self::fail('#NUM!');
        }
        $days = (int) floor(($date->getTimestamp() - gmmktime(0, 0, 0, 1, 1, 1970)) / 86400) + 25569;

        return (float) ($days <= 59 ? $days + 1 : $days);
    }

    /**
     * YEAR / MONTH / DAY / HOUR / MINUTE / SECOND
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  string  $format  PHP date 格式字符
     * @return int 日期部分
     */
    private function fnDatePart(array $args, string $format): int
    {
        return (int) $this->serialToDate($this->toNumber($this->arg($args, 0)))->format($format);
    }

    /**
     * DAYS(end, start)
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 天数差
     */
    private function fnDays(array $args): float
    {
        return $this->toNumber($this->arg($args, 0)) - $this->toNumber($this->arg($args, 1));
    }

    /**
     * WEEKDAY(serial, [return_type])
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return int 星期序号
     */
    private function fnWeekday(array $args): int
    {
        $serial = $this->toNumber($this->arg($args, 0));
        $type = (int) $this->toNumber($this->arg($args, 1, 1));
        $date = $this->serialToDate($serial);
        $w = (int) $date->format('w');

        return match ($type) {
            1 => $w + 1,
            2 => ($w + 6) % 7 + 1,
            3 => ($w + 5) % 7,
            default => $w + 1,
        };
    }

    /**
     * EDATE / EOMONTH：月份平移并可选对齐到月末。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $endOfMonth  是否取月末
     * @return float 序列号
     */
    private function fnMonthShift(array $args, bool $endOfMonth): float
    {
        $serial = $this->toNumber($this->arg($args, 0));
        $months = (int) $this->toNumber($this->arg($args, 1));
        $date = $this->serialToDate($serial);
        try {
            $target = $date->modify(($months >= 0 ? '+' : '').$months.' months');
            if ($endOfMonth) {
                $target = $target->modify('last day of this month');
            }
        } catch (\Throwable) {
            self::fail('#NUM!');
        }
        if ((int) $target->format('Y') > 9999 || (int) $target->format('Y') < 1900) {
            self::fail('#NUM!');
        }
        $days = (int) floor(($target->getTimestamp() - gmmktime(0, 0, 0, 1, 1, 1970)) / 86400) + 25569;

        return (float) ($days <= 59 ? $days + 1 : $days);
    }

    /* ------------------------------------------------------------------------
     * 辅助工具
     * ---------------------------------------------------------------------- */

    /**
     * Excel 1900 日期序列号转 UTC 日期对象，统一边界校验与闰日补偿
     *
     * 序列号超出 Excel 合法区间（0 ~ 2958465，即 1900-01-00 ~ 9999-12-31）
     * 或非有限数时返回 #NUM!，避免 float→int 溢出 Warning 与荒谬年份。
     *
     * @param  float  $serial  Excel 日期序列号
     * @return \DateTimeImmutable UTC 日期对象
     */
    private function serialToDate(float $serial): \DateTimeImmutable
    {
        if (! is_finite($serial) || $serial < 0 || $serial > 2958465) {
            self::fail('#NUM!');
        }
        $unix = ($serial - 25569) * 86400;
        // 1900 系统存在虚构的 1900-02-29（序列号 60），与 Import::serialToDateTime 对齐
        if ($serial < 60) {
            $unix += 86400;
        }
        try {
            return (new \DateTimeImmutable('@'.(int) round($unix)))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            self::fail('#NUM!');
        }
    }

    /**
     * 把 Excel 日期数字格式转换为 PHP date() 格式
     *
     * 关键差异：Excel 的 mm 在 h/hh 之后表示分钟而非月份，必须按上下文区分；
     * 同时支持 mmmm/mmm、dddd/ddd、AM/PM 与引号/反斜杠字面量。
     *
     * @param  string  $format  Excel 日期格式串
     * @return string PHP date() 格式串
     */
    private function excelDateFormatToPhp(string $format): string
    {
        $out = '';
        $length = strlen($format);
        $inQuote = false;
        $hourSeen = false;
        for ($i = 0; $i < $length; $i++) {
            $char = $format[$i];
            if ($char === '"') {
                $inQuote = ! $inQuote;

                continue;
            }
            if ($char === '\\' && $i + 1 < $length) {
                $out .= '\\'.$format[++$i];

                continue;
            }
            if ($inQuote) {
                $out .= $char;

                continue;
            }
            $lower5 = strtolower(substr($format, $i, 5));
            if ($lower5 === 'am/pm') {
                $out .= 'A';
                $i += 4;

                continue;
            }
            if (strtolower(substr($format, $i, 3)) === 'a/p') {
                $out .= 'a';
                $i += 2;

                continue;
            }
            if (preg_match('/[A-Za-z]/', $char) !== 1) {
                $out .= $char;

                continue;
            }
            $run = $char;
            while ($i + 1 < $length && strtolower($format[$i + 1]) === strtolower($char)) {
                $run .= $format[++$i];
            }
            $lower = strtolower($run);
            $out .= match ($lower) {
                'yyyy' => 'Y',
                'yy' => 'y',
                'mmmm' => 'F',
                'mmm' => 'M',
                'mm' => $hourSeen ? 'i' : 'm',
                'm' => $hourSeen ? 'n' : 'm',
                'dddd' => 'l',
                'ddd' => 'D',
                'dd' => 'd',
                'd' => 'j',
                'hh' => 'H',
                'h' => 'G',
                'ss', 's' => 's',
                default => '',
            };
            if ($lower === 'hh' || $lower === 'h') {
                $hourSeen = true;
            }
        }

        return $out;
    }

    /**
     * 递增并检查求值步数上限。
     */
    private function tick(): void
    {
        if (++$this->steps > self::MAX_STEPS) {
            self::fail('#VALUE!');
        }
    }

    /**
     * 查看当前词法单元类型。
     *
     * @return string 类型
     */
    private function peekType(): string
    {
        return $this->tokens[$this->pos]['type'] ?? '';
    }

    /**
     * 查看当前词法单元值。
     *
     * @return mixed 值
     */
    private function peekValue(): mixed
    {
        return $this->tokens[$this->pos]['value'] ?? null;
    }

    /**
     * 消费并返回当前词法单元值。
     *
     * @return mixed 值
     */
    private function consumeValue(): mixed
    {
        $value = $this->peekValue();
        $this->pos++;

        return $value;
    }

    /**
     * 取函数参数（不存在时返回默认值）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  int  $index  下标
     * @param  mixed  $default  默认值
     * @return mixed 参数值
     */
    private function arg(array $args, int $index, mixed $default = null): mixed
    {
        return $args[$index] ?? $default;
    }

    /**
     * 取数组首个标量（隐式交集语义）。
     *
     * @param  mixed  $value  原始值
     * @return mixed 标量值
     */
    private static function firstScalar(mixed $value): mixed
    {
        while (is_array($value)) {
            $value = $value[0] ?? null;
        }

        return $value;
    }

    /**
     * 取标量值（区域取左上角）。
     *
     * @param  mixed  $value  原始值
     * @return mixed 标量
     */
    private static function scalar(mixed $value): mixed
    {
        return self::firstScalar($value);
    }

    /**
     * 递归扁平化参数为标量列表（保留空值，剔除数组结构）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return array<int,mixed> 标量列表
     */
    private function flatten(array $args): array
    {
        $result = [];
        foreach ($args as $arg) {
            if (is_array($arg)) {
                foreach ($arg as $item) {
                    if (is_array($item)) {
                        foreach ($item as $cell) {
                            $result[] = $cell;
                        }
                    } else {
                        $result[] = $item;
                    }
                }
            } else {
                $result[] = $arg;
            }
        }

        return $result;
    }

    /**
     * 把参数展开为一维向量（用于条件判断与查找表）。
     *
     * @param  mixed  $arg  参数值
     * @return array<int,mixed> 一维向量
     */
    private function flattenVector(mixed $arg): array
    {
        $result = [];
        if (! is_array($arg)) {
            return [$arg];
        }
        foreach ($arg as $row) {
            if (is_array($row)) {
                foreach ($row as $cell) {
                    $result[] = $cell;
                }
            } else {
                $result[] = $row;
            }
        }

        return $result;
    }

    /**
     * 提取数值列表（供聚合函数复用）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $includeAll  AVERAGEA / MINA / MAXA 模式
     * @return array<int,float> 数值列表
     */
    private function numericValues(array $args, bool $includeAll): array
    {
        $numbers = [];
        foreach ($this->flatten($args) as $value) {
            if (self::isError($value)) {
                self::fail((string) $value);
            }
            if (is_int($value) || is_float($value) || (is_string($value) && $value !== '' && is_numeric($value))) {
                $numbers[] = (float) $value;
            } elseif ($includeAll && is_bool($value)) {
                $numbers[] = $value ? 1.0 : 0.0;
            } elseif ($includeAll && is_string($value) && $value !== '') {
                $numbers[] = 0.0;
            }
        }

        return $numbers;
    }

    /**
     * 统计数值个数
     *
     * @param  array<int,mixed>  $values  标量列表
     * @return int 个数
     */
    private function countNumeric(array $values): int
    {
        $count = 0;
        foreach ($values as $value) {
            if (self::isError($value)) {
                self::fail((string) $value);
            }
            if (is_int($value) || is_float($value) || (is_string($value) && $value !== '' && is_numeric($value))) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 统计非空个数
     *
     * @param  array<int,mixed>  $values  标量列表
     * @return int 个数
     */
    private function countNonEmpty(array $values): int
    {
        $count = 0;
        foreach ($values as $value) {
            if ($value !== null && $value !== '') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 统计空白个数
     *
     * @param  array<int,mixed>  $values  标量列表
     * @return int 个数
     */
    private function countBlank(array $values): int
    {
        $count = 0;
        foreach ($values as $value) {
            if ($this->isEmptyValue($value)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 判断值是否为空白
     *
     * @param  mixed  $value  单元格值
     * @return bool 判断结果
     */
    private function isEmptyValue(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    /**
     * 从参数列表提取 (条件区域, 条件) 成对结构。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  int  $offset  起始下标
     * @return array<int,array{0:array<int,mixed>,1:mixed}> 条件对
     */
    private function extractCriteriaPairs(array $args, int $offset): array
    {
        $pairs = [];
        $total = count($args);
        for ($i = $offset; $i + 1 < $total; $i += 2) {
            $pairs[] = [$this->flattenVector($args[$i]), self::scalar($args[$i + 1])];
        }

        return $pairs;
    }

    /**
     * 判断某行下标是否满足全部条件对。
     *
     * @param  array<int,array{0:array<int,mixed>,1:mixed}>  $pairs  条件对
     * @param  int  $index  行下标
     * @return bool 是否全部命中
     */
    private function matchAllPairs(array $pairs, int $index): bool
    {
        foreach ($pairs as [$range, $criteria]) {
            if (! array_key_exists($index, $range) || ! $this->matchCriteria($range[$index], $criteria)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 条件匹配：支持 > < >= <= <> = 前缀、通配符 * ? 与精确值比较。
     *
     * @param  mixed  $cell  单元格值
     * @param  mixed  $criteria  条件
     * @return bool 是否命中
     */
    private function matchCriteria(mixed $cell, mixed $criteria): bool
    {
        if (is_string($criteria) && preg_match('/^(>=|<=|<>|>|<|=)(.*)$/s', $criteria, $m) === 1) {
            $operator = $m[1];
            $target = $m[2];
            if (is_numeric($target) && (is_numeric($cell) || $this->isEmptyValue($cell))) {
                $left = $this->isEmptyValue($cell) ? 0.0 : (float) $cell;
                $right = (float) $target;

                return match ($operator) {
                    '>' => $left > $right,
                    '<' => $left < $right,
                    '>=' => $left >= $right,
                    '<=' => $left <= $right,
                    '<>' => $left != $right,
                    default => $left == $right,
                };
            }
            $left = $this->asText($cell);
            $matched = $this->wildcardMatch($left, $target);

            return match ($operator) {
                '=' => $matched,
                '<>' => ! $matched,
                '>' => strcasecmp($left, $target) > 0,
                '<' => strcasecmp($left, $target) < 0,
                '>=' => strcasecmp($left, $target) >= 0,
                '<=' => strcasecmp($left, $target) <= 0,
                default => $matched,
            };
        }

        return $this->criteriaEqual($cell, $criteria);
    }

    /**
     * 通配符匹配（* 任意字符，? 单字符，~ 转义）。
     *
     * @param  string  $text  文本
     * @param  string  $pattern  模式
     * @return bool 是否命中
     */
    private function wildcardMatch(string $text, string $pattern): bool
    {
        // 限制模式与文本长度，避免超长通配符组合造成正则回溯耗尽
        if (strlen($pattern) > 4096 || strlen($text) > 100000) {
            return false;
        }
        // 逐字符转义全部正则元字符，仅把 Excel 通配符 * / ? 转为惰性量词；
        // 支持 ~* / ~? / ~~ 转义字面量，避免 "a/b*" 触发 Unknown modifier 或 "[a-z]*" 误匹配
        $regex = '';
        $length = strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];
            if ($char === '~' && $i + 1 < $length && in_array($pattern[$i + 1], ['*', '?', '~'], true)) {
                $regex .= preg_quote($pattern[$i + 1], '/');
                $i++;
                continue;
            }
            if ($char === '*') {
                $regex .= '.*?';
                continue;
            }
            if ($char === '?') {
                $regex .= '.';
                continue;
            }
            $regex .= preg_quote($char, '/');
        }
        $found = @preg_match('/^'.$regex.'$/su', $text);

        return $found === 1 && preg_last_error() === PREG_NO_ERROR;
    }

    /**
     * 精确相等（忽略数值与数字字符串的类型差异）。
     *
     * @param  mixed  $left  左值
     * @param  mixed  $right  右值
     * @return bool 是否相等
     */
    private function criteriaEqual(mixed $left, mixed $right): bool
    {
        if (is_string($right) && (str_contains($right, '*') || str_contains($right, '?'))) {
            return $this->wildcardMatch($this->asText($left), $right);
        }
        if (is_numeric($left) && is_numeric($right)) {
            return (float) $left == (float) $right;
        }
        if (is_bool($left) || is_bool($right)) {
            return $this->toBool($left) === $this->toBool($right);
        }

        return $this->asText($left) === $this->asText($right);
    }

    /**
     * 比较运算实现。
     *
     * @param  mixed  $a  左值
     * @param  mixed  $b  右值
     * @param  string  $operator  运算符
     * @return bool|string 布尔结果或错误码
     */
    private function compare(mixed $a, mixed $b, string $operator): bool|string
    {
        if (self::isError($a)) {
            return (string) $a;
        }
        if (self::isError($b)) {
            return (string) $b;
        }
        if ((is_int($a) || is_float($a) || is_bool($a) || $this->isEmptyValue($a) || is_numeric($a))
            && (is_int($b) || is_float($b) || is_bool($b) || $this->isEmptyValue($b) || is_numeric($b))) {
            $left = $this->isEmptyValue($a) ? 0.0 : (float) $this->toNumber($a);
            $right = $this->isEmptyValue($b) ? 0.0 : (float) $this->toNumber($b);
        } else {
            $left = mb_strtolower($this->asText($a), 'UTF-8');
            $right = mb_strtolower($this->asText($b), 'UTF-8');
        }

        return match ($operator) {
            '=' => $left == $right,
            '<>' => $left != $right,
            '<' => $left < $right,
            '<=' => $left <= $right,
            '>' => $left > $right,
            '>=' => $left >= $right,
            default => '#VALUE!',
        };
    }

    /**
     * 展开已注册的工作簿定义名称（支持跨表引用、区域、算术与常量）。
     *
     * @param  string  $name  原始标识符
     * @return mixed 展开后的值或 #NAME? 错误
     */
    private function resolveDefinedName(string $name): mixed
    {
        $key = mb_strtoupper($name, 'UTF-8');
        $expression = $this->definedNames[$key] ?? null;
        if ($expression === null || $this->nameDepth >= 8) {
            self::fail('#NAME?');
        }
        if ($expression === '') {
            return '';
        }
        if (is_numeric($expression)) {
            return (float) $expression;
        }
        $this->nameDepth++;
        $previousTokens = $this->tokens;
        $previousPos = $this->pos;
        $previousSteps = $this->steps;
        try {
            $this->tokens = [];
            $this->pos = 0;
            $this->steps = 0;
            $this->tokenize($expression);
            $result = $this->parseComparison();
            if ($this->pos < count($this->tokens)) {
                self::fail('#NAME?');
            }

            return $result;
        } finally {
            $this->tokens = $previousTokens;
            $this->pos = $previousPos;
            $this->steps = $previousSteps;
            $this->nameDepth--;
        }
    }

    /**
     * 将 DateTimeInterface 或 ISO 日期文本转为 Excel 1900 系统序列号。
     *
     * @param  string  $text  日期文本
     * @return float 日期序列号
     */
    private function parseDateSerial(string $text): float
    {
        if (preg_match('/^(\d{4})[-.\/](\d{1,2})[-.\/](\d{1,2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', $text, $m) !== 1) {
            self::fail('#VALUE!');
        }
        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        $hour = isset($m[4]) ? (int) $m[4] : 0;
        $minute = isset($m[5]) ? (int) $m[5] : 0;
        $second = isset($m[6]) ? (int) $m[6] : 0;
        try {
            $date = new \DateTimeImmutable(
                sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second),
                new \DateTimeZone('UTC')
            );
        } catch (\Throwable) {
            self::fail('#VALUE!');
        }
        if ($date->format('Y-m-d') !== sprintf('%04d-%02d-%02d', $year, $month, $day)) {
            self::fail('#VALUE!');
        }

        return $this->dateToSerial($date);
    }

    /**
     * 将 DateTimeInterface 转为 Excel 日期序列号（与 Export::toExcelSerialNumber 一致）。
     *
     * @param  \DateTimeInterface  $date  日期对象
     * @return float Excel 序列号
     */
    private function dateToSerial(\DateTimeInterface $date): float
    {
        $wallSeconds = gmmktime(
            (int) $date->format('H'),
            (int) $date->format('i'),
            (int) $date->format('s'),
            (int) $date->format('m'),
            (int) $date->format('d'),
            (int) $date->format('Y')
        );
        $serial = $wallSeconds / 86400 + 25569;
        if ($date->format('Ymd') < '19000301') {
            $serial -= 1;
        }

        return (float) $serial;
    }

    /**
     * 将任意标量转为数值，空值按 0，错误传播。
     *
     * @param  mixed  $value  值
     * @return float 数值
     */
    private function toNumber(mixed $value): float
    {
        if (self::isError($value)) {
            self::fail((string) $value);
        }
        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }
        if ($this->isEmptyValue($value)) {
            return 0.0;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $this->dateToSerial($value);
        }
        if (is_string($value)) {
            $text = trim($value);
            if (is_numeric($text)) {
                return (float) $text;
            }
            if (preg_match('/^\d{4}[-.\/]\d{1,2}[-.\/]\d{1,2}(?:[ T]\d{1,2}:\d{2}(?::\d{2})?)?$/', $text) === 1) {
                return $this->parseDateSerial($text);
            }
        }
        self::fail('#VALUE!');
    }

    /**
     * 将任意标量转为布尔（数值 0 / 空串 / false 为假）。
     *
     * @param  mixed  $value  值
     * @return bool 布尔结果
     */
    private function toBool(mixed $value): bool
    {
        if (self::isError($value)) {
            self::fail((string) $value);
        }
        if (is_bool($value)) {
            return $value;
        }
        if ($this->isEmptyValue($value)) {
            return false;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0.0;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value != 0.0;
        }
        if (is_string($value)) {
            return strtoupper($value) !== 'FALSE';
        }

        return (bool) $value;
    }

    /**
     * 将标量转为文本（布尔 TRUE/FALSE，空值为空串）。
     *
     * @param  mixed  $value  值
     * @return string 文本
     */
    private function asText(mixed $value): string
    {
        if (self::isError($value)) {
            self::fail((string) $value);
        }
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }
        if ($value === null) {
            return '';
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format($value->format('His') === '000000' ? 'Y-m-d' : 'Y-m-d H:i:s');
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }

        return (string) $value;
    }

    /**
     * 抛出内部 Excel 错误信号。
     *
     * @param  string  $code  错误码
     */
    private static function fail(string $code): never
    {
        throw new FormulaError($code);
    }
}
