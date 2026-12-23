<?php

/**
 * ============================================================================
 * Excel 财务、统计、计息日期与查找函数扩展
 * ============================================================================
 *
 * 作为 Formula 的内部 trait 提供财务建模所需的复杂函数，全部为纯 PHP 确定性实现：
 *  - 资金时间价值与现金流：PV / FV / PMT / IPMT / PPMT / NPER / RATE / NPV /
 *    XNPV / IRR / XIRR / MIRR / CUMIPMT / CUMPRINC / FVSCHEDULE / RRI / PDURATION /
 *    EFFECT / NOMINAL
 *  - 固定资产折旧：SLN / SYD / DDB / DB / VDB
 *  - 债券与证券计息：ACCRINT / ACCRINTM / INTRATE / RECEIVED / DISC / PRICE /
 *    YIELD / DURATION / MDURATION / PRICEDISC / YIELDDISC / PRICEMAT / YIELDMAT /
 *    COUPDAYBS / COUPDAYS / COUPDAYSNC / COUPNCD / COUPNUM / COUPPCD / TBILLEQ /
 *    TBILLPRICE / TBILLYIELD / DOLLARDE / DOLLARFR
 *  - 财务统计与风险分析：STDEV / VAR / LARGE / SMALL / RANK / PERCENTILE /
 *    QUARTILE / CORREL / COVARIANCE / SLOPE / INTERCEPT / FORECAST / GEOMEAN 等
 *  - 计息与工作日：DAYS360 / YEARFRAC / NETWORKDAYS / WORKDAY / WEEKNUM / ISOWEEKNUM
 *  - 查找与财务舍入：XLOOKUP / LOOKUP / SWITCH / MROUND / FIXED / DOLLAR / NUMBERVALUE
 *
 * 所有迭代求解均受 Formula::MAX_STEPS 步数预算约束，不收敛时返回 #NUM!，不调用 eval。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

/**
 * Formula 财务函数扩展 trait
 */
trait FormulaFinancial
{
    /**
     * 财务与扩展函数白名单调度；未知函数统一返回 #NAME?。
     *
     * @param  string  $name  函数大写名（已剥离 _xlfn. 前缀）
     * @param  array<int,mixed>  $args  已求值参数
     * @return mixed 函数结果
     */
    private function callFinancialFunction(string $name, array $args): mixed
    {
        return match ($name) {
            // 资金时间价值与现金流
            'PV' => $this->fnPV($args),
            'FV' => $this->fnFV($args),
            'PMT' => $this->fnPMT($args),
            'IPMT' => $this->fnIPMT($args),
            'PPMT' => $this->fnPPMT($args),
            'CUMIPMT' => $this->fnCUMIPMT($args),
            'CUMPRINC' => $this->fnCUMPRINC($args),
            'NPER' => $this->fnNPER($args),
            'RATE' => $this->fnRATE($args),
            'NPV' => $this->fnNPV($args),
            'XNPV' => $this->fnXNPV($args),
            'IRR' => $this->fnIRR($args),
            'XIRR' => $this->fnXIRR($args),
            'MIRR' => $this->fnMIRR($args),
            'FVSCHEDULE' => $this->fnFVSchedule($args),
            'RRI' => $this->fnRRI($args),
            'PDURATION' => $this->fnPDuration($args),
            'EFFECT' => $this->fnEffect($args),
            'NOMINAL' => $this->fnNominal($args),

            // 固定资产折旧
            'SLN' => $this->fnSLN($args),
            'SYD' => $this->fnSYD($args),
            'DDB' => $this->fnDDB($args),
            'DB' => $this->fnDB($args),
            'VDB' => $this->fnVDB($args),

            // 债券与证券计息
            'ACCRINT' => $this->fnAccrint($args),
            'ACCRINTM' => $this->fnAccrintm($args),
            'INTRATE' => $this->fnIntrate($args),
            'RECEIVED' => $this->fnReceived($args),
            'DISC' => $this->fnDisc($args),
            'PRICE' => $this->fnBondPrice($args),
            'YIELD' => $this->fnBondYield($args),
            'DURATION' => $this->fnBondDuration($args),
            'MDURATION' => $this->fnBondDuration($args, true),
            'PRICEDISC' => $this->fnPriceDisc($args),
            'YIELDDISC' => $this->fnYieldDisc($args),
            'PRICEMAT' => $this->fnPriceMat($args),
            'YIELDMAT' => $this->fnYieldMat($args),
            'COUPDAYBS' => $this->fnCouponPart($args, 'bs'),
            'COUPDAYS' => $this->fnCouponPart($args, 'days'),
            'COUPDAYSNC' => $this->fnCouponPart($args, 'ncs'),
            'COUPNCD' => $this->fnCouponPart($args, 'ncd'),
            'COUPNUM' => $this->fnCouponPart($args, 'num'),
            'COUPPCD' => $this->fnCouponPart($args, 'pcd'),
            'TBILLEQ' => $this->fnTBillEq($args),
            'TBILLPRICE' => $this->fnTBillPrice($args),
            'TBILLYIELD' => $this->fnTBillYield($args),
            'DOLLARDE' => $this->fnDollarDe($args),
            'DOLLARFR' => $this->fnDollarFr($args),

            // 财务统计与风险分析
            'STDEV', 'STDEV.S', 'STDEVP', 'STDEV.P' => $this->fnVariance($args, $name === 'STDEV' || $name === 'STDEV.S', true),
            'VAR', 'VAR.S', 'VARP', 'VAR.P' => $this->fnVariance($args, $name === 'VAR' || $name === 'VAR.S', false),
            'AVEDEV' => $this->fnAveDev($args),
            'DEVSQ' => $this->fnDevSq($args),
            'GEOMEAN' => $this->fnGeoMean($args),
            'HARMEAN' => $this->fnHarmMean($args),
            'LARGE' => $this->fnLargeSmall($args, true),
            'SMALL' => $this->fnLargeSmall($args, false),
            'RANK', 'RANK.EQ', 'RANK.AVG' => $this->fnRank($args, $name === 'RANK.AVG'),
            'PERCENTILE', 'PERCENTILE.INC', 'PERCENTILE.EXC' => $this->fnPercentile($args, $name === 'PERCENTILE.EXC'),
            'QUARTILE', 'QUARTILE.INC', 'QUARTILE.EXC' => $this->fnPercentile($args, $name === 'QUARTILE.EXC', true),
            'MODE', 'MODE.SNGL' => $this->fnMode($args),
            'CORREL' => $this->fnCorrel($args),
            'RSQ' => $this->fnRSq($args),
            'COVARIANCE.P', 'COVARIANCE.S' => $this->fnCovariance($args, $name === 'COVARIANCE.S'),
            'SLOPE' => $this->fnSlope($args),
            'INTERCEPT' => $this->fnIntercept($args),
            'FORECAST', 'FORECAST.LINEAR' => $this->fnForecast($args),
            'MAXIFS' => $this->fnMinMaxIfs($args, true),
            'MINIFS' => $this->fnMinMaxIfs($args, false),

            // 计息天数与工作日
            'DAYS360' => $this->fnDays360($args),
            'YEARFRAC' => $this->fnYearFrac($args),
            'NETWORKDAYS' => $this->fnNetworkDays($args, false),
            'NETWORKDAYS.INTL' => $this->fnNetworkDays($args, true),
            'WORKDAY' => $this->fnWorkday($args, false),
            'WORKDAY.INTL' => $this->fnWorkday($args, true),
            'WEEKNUM' => $this->fnWeekNum($args),
            'ISOWEEKNUM' => (int) $this->serialToDate($this->toNumber($this->arg($args, 0)))->format('W'),

            // 查找、条件分支与财务舍入
            'XLOOKUP' => $this->fnXLookup($args),
            'LOOKUP' => $this->fnLookup($args),
            'SWITCH' => $this->fnSwitch($args),
            'MROUND' => $this->fnMRound($args),
            'FLOOR.MATH' => $this->fnFloorMath($args, false),
            'CEILING.MATH' => $this->fnFloorMath($args, true),
            'FIXED' => $this->fnFixed($args, false),
            'DOLLAR' => $this->fnFixed($args, true),
            'NUMBERVALUE' => $this->fnNumberValue($args),

            default => self::fail('#NAME?'),
        };
    }

    /**
     * 从参数中提取数值序列：区域内忽略文本/空值/布尔，标量参数按数值转换，错误值向上传播。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return array<int,float> 数值序列
     */
    private function finSeries(array $args): array
    {
        $values = [];
        foreach ($args as $arg) {
            if (is_array($arg)) {
                foreach ($this->flatten([$arg]) as $cell) {
                    if (self::isError($cell)) {
                        self::fail((string) $cell);
                    }
                    if (is_int($cell) || is_float($cell) || (is_string($cell) && $cell !== '' && is_numeric($cell))) {
                        $values[] = (float) $cell;
                    }
                }
            } else {
                $values[] = $this->toNumber($arg);
            }
        }

        return $values;
    }

    /**
     * 提取等长成对的数值序列（如 XNPV 的金额与日期、CORREL 的 X/Y 数组）。
     *
     * @param  array<int,mixed>  $xArgs  X 参数列表
     * @param  array<int,mixed>  $yArgs  Y 参数列表
     * @return array<int,array{0:float,1:float}> 成对数值
     */
    private function finPairs(array $xArgs, array $yArgs): array
    {
        $xs = $this->flatten($xArgs);
        $ys = $this->flatten($yArgs);
        if (count($xs) !== count($ys)) {
            self::fail('#NUM!');
        }
        $pairs = [];
        foreach ($xs as $i => $x) {
            $y = $ys[$i];
            if (self::isError($x)) {
                self::fail((string) $x);
            }
            if (self::isError($y)) {
                self::fail((string) $y);
            }
            if (! is_numeric($x) || ! is_numeric($y)) {
                continue;
            }
            $pairs[] = [(float) $x, (float) $y];
        }

        return $pairs;
    }

    /**
     * 校验有限数值，溢出时返回 #NUM!。
     *
     * @param  float  $value  待校验数值
     * @return float 有限数值
     */
    private function finFinite(float $value): float
    {
        if (! is_finite($value)) {
            self::fail('#NUM!');
        }

        return $value;
    }

    /**
     * 有界迭代求根：先割线法快速收敛，失败后使用区间二分，两者均受步数预算约束。
     *
     * @param  callable(float):float  $fn  关于利率的函数
     * @param  float  $guess  初始猜测利率
     * @param  float  $scale  现金流规模，用于设定相对收敛阈值
     * @return float 收敛利率
     */
    private function finSolve(callable $fn, float $guess, float $scale): float
    {
        $tolerance = max(1e-9, 1e-11 * max(1.0, $scale));
        $rate = max(-0.999999, min(100.0, $guess));
        $prev = $rate - 0.01;
        $fRate = $fn($rate);
        $fPrev = $fn($prev);
        for ($i = 0; $i < 80; $i++) {
            $this->tick();
            if (! is_finite($fRate)) {
                break;
            }
            if (abs($fRate) <= $tolerance) {
                return $rate;
            }
            if (is_finite($fPrev) && abs($fRate - $fPrev) > PHP_FLOAT_EPSILON) {
                $next = $rate - $fRate * ($rate - $prev) / ($fRate - $fPrev);
            } else {
                $next = $rate * 1.5 + 0.01;
            }
            if (! is_finite($next)) {
                break;
            }
            $next = max(-0.999999, min(1e6, $next));
            $prev = $rate;
            $fPrev = $fRate;
            $rate = $next;
            $fRate = $fn($rate);
        }
        $lo = -0.999999;
        $hi = max(1.0, $guess * 2);
        $fLo = $fn($lo);
        for ($i = 0; $i < 20; $i++) {
            $this->tick();
            if (is_finite($fLo)) {
                break;
            }
            $lo = -1.0 + (1.0 + $lo) / 2;
            $fLo = $fn($lo);
        }
        $fHi = $fn($hi);
        for ($i = 0; $i < 24; $i++) {
            $this->tick();
            if (is_finite($fLo) && is_finite($fHi) && $fLo * $fHi <= 0) {
                break;
            }
            $hi *= 2;
            $fHi = $fn($hi);
        }
        if (! is_finite($fLo) || ! is_finite($fHi) || $fLo * $fHi > 0) {
            self::fail('#NUM!');
        }
        for ($i = 0; $i < 120; $i++) {
            $this->tick();
            $mid = ($lo + $hi) / 2;
            $fMid = $fn($mid);
            if (! is_finite($fMid)) {
                $hi = $mid;
                continue;
            }
            if (abs($fMid) <= $tolerance) {
                return $mid;
            }
            if ($fLo * $fMid <= 0) {
                $hi = $mid;
            } else {
                $lo = $mid;
                $fLo = $fMid;
            }
        }

        return ($lo + $hi) / 2;
    }

    /**
     * 按复利终值方程求解 FV(rate, nper, pmt, pv, type) 的资金终值。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 终值
     */
    private function fnFV(array $args): float
    {
        $r = $this->toNumber($this->arg($args, 0));
        $n = $this->toNumber($this->arg($args, 1));
        $pmt = $this->toNumber($this->arg($args, 2));
        $pv = $this->toNumber($this->arg($args, 3, 0));
        $type = $this->toBool($this->arg($args, 4, false)) ? 1 : 0;
        if ($n < 0 || $r <= -1) {
            self::fail('#NUM!');
        }
        if (abs($r) < 1e-12) {
            return $this->finFinite(-($pv + $pmt * $n));
        }
        $growth = pow(1 + $r, $n);
        if (! is_finite($growth)) {
            self::fail('#NUM!');
        }

        return $this->finFinite(-($pv * $growth + $pmt * (1 + $r * $type) * ($growth - 1) / $r));
    }

    /**
     * PV(rate, nper, pmt, [fv], [type])：计算年金与终值的现值。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 现值
     */
    private function fnPV(array $args): float
    {
        $r = $this->toNumber($this->arg($args, 0));
        $n = $this->toNumber($this->arg($args, 1));
        $pmt = $this->toNumber($this->arg($args, 2));
        $fv = $this->toNumber($this->arg($args, 3, 0));
        $type = $this->toBool($this->arg($args, 4, false)) ? 1 : 0;
        if ($n < 0 || $r <= -1) {
            self::fail('#NUM!');
        }
        if (abs($r) < 1e-12) {
            return $this->finFinite(-($fv + $pmt * $n));
        }
        $growth = pow(1 + $r, $n);
        if (! is_finite($growth)) {
            self::fail('#NUM!');
        }

        return $this->finFinite(-($fv + $pmt * (1 + $r * $type) * ($growth - 1) / $r) / $growth);
    }

    /**
     * PMT(rate, nper, pv, [fv], [type])：等额本息每期还款额。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 每期付款额
     */
    private function fnPMT(array $args): float
    {
        $r = $this->toNumber($this->arg($args, 0));
        $n = $this->toNumber($this->arg($args, 1));
        $pv = $this->toNumber($this->arg($args, 2));
        $fv = $this->toNumber($this->arg($args, 3, 0));
        $type = $this->toBool($this->arg($args, 4, false)) ? 1 : 0;
        if ($n <= 0 || $r <= -1) {
            self::fail('#NUM!');
        }
        if (abs($r) < 1e-12) {
            return $this->finFinite(-($pv + $fv) / $n);
        }
        $growth = pow(1 + $r, $n);
        if (! is_finite($growth)) {
            self::fail('#NUM!');
        }

        return $this->finFinite(-($pv * $growth + $fv) / ((1 + $r * $type) * ($growth - 1) / $r));
    }

    /**
     * NPER(rate, pmt, pv, [fv], [type])：达到指定终值所需期数。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 期数
     */
    private function fnNPER(array $args): float
    {
        $r = $this->toNumber($this->arg($args, 0));
        $pmt = $this->toNumber($this->arg($args, 1));
        $pv = $this->toNumber($this->arg($args, 2));
        $fv = $this->toNumber($this->arg($args, 3, 0));
        $type = $this->toBool($this->arg($args, 4, false)) ? 1 : 0;
        if ($r <= -1) {
            self::fail('#NUM!');
        }
        if (abs($r) < 1e-12) {
            if (abs($pmt) < PHP_FLOAT_EPSILON) {
                self::fail('#DIV/0!');
            }

            return $this->finFinite(-($pv + $fv) / $pmt);
        }
        $factor = $pmt * (1 + $r * $type);
        $ratio = ($factor - $fv * $r) / ($pv * $r + $factor);
        if ($ratio <= 0) {
            self::fail('#NUM!');
        }

        return $this->finFinite(log($ratio) / log(1 + $r));
    }

    /**
     * 计算指定期次期初的本金余额（供 IPMT / PPMT 复用）。
     *
     * @param  float  $r  每期利率
     * @param  int  $per  期次（1 起始）
     * @param  float  $n  总期数
     * @param  float  $pv  现值
     * @param  float  $fv  终值
     * @param  int  $type  付款时点（0 期末 / 1 期初）
     * @return float 期初余额
     */
    private function finPeriodBalance(float $r, int $per, float $n, float $pv, float $fv, int $type): float
    {
        $pmt = $this->fnPMT([$r, $n, $pv, $fv, (bool) $type]);
        if (abs($r) < 1e-12) {
            $balance = $pv + $pmt * ($per - 1 + $type);
        } else {
            $growth = pow(1 + $r, $per - 1);
            $balance = $pv * $growth + $pmt * (1 + $r * $type) * ($growth - 1) / $r + ($type === 1 ? $pmt : 0.0);
        }

        return $this->finFinite($balance);
    }

    /**
     * IPMT(rate, per, nper, pv, [fv], [type])：指定期次利息。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 利息金额
     */
    private function fnIPMT(array $args): float
    {
        $r = $this->toNumber($this->arg($args, 0));
        $per = (int) $this->toNumber($this->arg($args, 1));
        $n = $this->toNumber($this->arg($args, 2));
        $pv = $this->toNumber($this->arg($args, 3));
        $fv = $this->toNumber($this->arg($args, 4, 0));
        $type = $this->toBool($this->arg($args, 5, false)) ? 1 : 0;
        if ($n <= 0 || $per < 1 || $per > $n || $r <= -1) {
            self::fail('#NUM!');
        }

        return $this->finFinite(-$this->finPeriodBalance($r, $per, $n, $pv, $fv, $type) * $r);
    }

    /**
     * PPMT(rate, per, nper, pv, [fv], [type])：指定期次本金。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 本金金额
     */
    private function fnPPMT(array $args): float
    {
        $r = $this->toNumber($this->arg($args, 0));
        $pmt = $this->fnPMT([$r, $this->arg($args, 2), $this->arg($args, 3), $this->arg($args, 4, 0), $this->arg($args, 5, false)]);
        $ipmt = $this->fnIPMT($args);

        return $this->finFinite($pmt - $ipmt);
    }

    /**
     * CUMIPMT / CUMPRINC：累计利息或累计本金。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $principal  true 计算累计本金，false 计算累计利息
     * @return float 累计金额
     */
    private function fnCumulative(array $args, bool $principal): float
    {
        $r = $this->toNumber($this->arg($args, 0));
        $n = $this->toNumber($this->arg($args, 1));
        $pv = $this->toNumber($this->arg($args, 2));
        $start = (int) $this->toNumber($this->arg($args, 3));
        $end = (int) $this->toNumber($this->arg($args, 4));
        $type = $this->toBool($this->arg($args, 5, false)) ? 1 : 0;
        if ($n <= 0 || $start < 1 || $end < $start || $end > $n || $r <= -1) {
            self::fail('#NUM!');
        }
        if ($end - $start + 1 > 20000) {
            self::fail('#NUM!');
        }
        $pmt = $this->fnPMT([$r, $n, $pv, 0, (bool) $type]);
        $total = 0.0;
        for ($per = $start; $per <= $end; $per++) {
            $this->tick();
            $interest = -$this->finPeriodBalance($r, $per, $n, $pv, 0.0, $type) * $r;
            $total += $principal ? ($pmt - $interest) : $interest;
        }

        return $this->finFinite($total);
    }

    /**
     * CUMIPMT(rate, nper, pv, start, end, type)。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 累计利息
     */
    private function fnCUMIPMT(array $args): float
    {
        return $this->fnCumulative($args, false);
    }

    /**
     * CUMPRINC(rate, nper, pv, start, end, type)。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 累计本金
     */
    private function fnCUMPRINC(array $args): float
    {
        return $this->fnCumulative($args, true);
    }

    /**
     * RATE(nper, pmt, pv, [fv], [type], [guess])：反求每期利率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 每期利率
     */
    private function fnRATE(array $args): float
    {
        $n = $this->toNumber($this->arg($args, 0));
        $pmt = $this->toNumber($this->arg($args, 1));
        $pv = $this->toNumber($this->arg($args, 2));
        $fv = $this->toNumber($this->arg($args, 3, 0));
        $type = $this->toBool($this->arg($args, 4, false)) ? 1 : 0;
        $guess = $this->toNumber($this->arg($args, 5, 0.1));
        if ($n <= 0) {
            self::fail('#NUM!');
        }
        $factor = $pmt * (1 + $type * 0.001);
        $equation = static function (float $r) use ($n, $pmt, $pv, $fv, $type): float {
            if (abs($r) < 1e-12) {
                return $pv + $pmt * $n + $fv;
            }
            $growth = pow(1 + $r, $n);
            if (! is_finite($growth)) {
                return NAN;
            }

            return $pv * $growth + $pmt * (1 + $r * $type) * ($growth - 1) / $r + $fv;
        };
        if (abs($equation(0.0)) <= max(1e-9, 1e-10 * (abs($pv) + abs($fv) + abs($pmt) * $n))) {
            return 0.0;
        }

        return $this->finFinite($this->finSolve($equation, $guess, abs($pv) + abs($fv) + abs($pmt) * $n));
    }

    /**
     * NPV(rate, value1, ...)：首笔现金流折现一期。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 净现值
     */
    private function fnNPV(array $args): float
    {
        $r = $this->toNumber($this->arg($args, 0));
        if ($r <= -1) {
            self::fail('#NUM!');
        }
        $values = $this->finSeries(array_slice($args, 1));
        $sum = 0.0;
        foreach ($values as $i => $value) {
            $this->tick();
            $sum += $value / pow(1 + $r, $i + 1);
        }

        return $this->finFinite($sum);
    }

    /**
     * XNPV(rate, values, dates)：按实际天数/365 折现的非周期净现值。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 净现值
     */
    private function fnXNPV(array $args): float
    {
        $r = $this->toNumber($this->arg($args, 0));
        if ($r <= -1) {
            self::fail('#NUM!');
        }
        $pairs = $this->finPairs([$this->arg($args, 1)], [$this->arg($args, 2)]);
        if ($pairs === []) {
            self::fail('#NUM!');
        }
        $base = $pairs[0][1];
        $sum = 0.0;
        foreach ($pairs as [$value, $date]) {
            $this->tick();
            if ($date < $base) {
                self::fail('#NUM!');
            }
            $sum += $value / pow(1 + $r, ($date - $base) / 365);
        }

        return $this->finFinite($sum);
    }

    /**
     * IRR(values, [guess])：周期现金流内部收益率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 内部收益率
     */
    private function fnIRR(array $args): float
    {
        $values = $this->finSeries([$this->arg($args, 0)]);
        $guess = $this->toNumber($this->arg($args, 1, 0.1));
        if ($this->finHasMixedSigns($values) === false) {
            self::fail('#NUM!');
        }
        $scale = $this->finScale($values);
        $equation = static function (float $r) use ($values): float {
            $sum = 0.0;
            foreach ($values as $i => $value) {
                $sum += $value / pow(1 + $r, $i);
            }

            return is_finite($sum) ? $sum : NAN;
        };

        return $this->finFinite($this->finSolve($equation, $guess, $scale));
    }

    /**
     * XIRR(values, dates, [guess])：非周期现金流内部收益率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 年化内部收益率
     */
    private function fnXIRR(array $args): float
    {
        $pairs = $this->finPairs([$this->arg($args, 0)], [$this->arg($args, 1)]);
        $guess = $this->toNumber($this->arg($args, 2, 0.1));
        $values = array_column($pairs, 0);
        if (count($pairs) < 2 || $this->finHasMixedSigns($values) === false) {
            self::fail('#NUM!');
        }
        $base = $pairs[0][1];
        foreach ($pairs as [, $date]) {
            if ($date < $base) {
                self::fail('#NUM!');
            }
        }
        $scale = $this->finScale($values);
        $equation = static function (float $r) use ($pairs, $base): float {
            $sum = 0.0;
            foreach ($pairs as [$value, $date]) {
                $sum += $value / pow(1 + $r, ($date - $base) / 365);
            }

            return is_finite($sum) ? $sum : NAN;
        };

        return $this->finFinite($this->finSolve($equation, $guess, $scale));
    }

    /**
     * MIRR(values, finance_rate, reinvest_rate)：修正内部收益率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 修正内部收益率
     */
    private function fnMIRR(array $args): float
    {
        $values = $this->finSeries([$this->arg($args, 0)]);
        $finance = $this->toNumber($this->arg($args, 1));
        $reinvest = $this->toNumber($this->arg($args, 2));
        $n = count($values);
        if ($n < 2 || $finance <= -1 || $reinvest <= -1 || $this->finHasMixedSigns($values) === false) {
            self::fail('#DIV/0!');
        }
        $positive = [];
        $negative = [];
        foreach ($values as $value) {
            $positive[] = $value > 0 ? $value : 0.0;
            $negative[] = $value < 0 ? $value : 0.0;
        }
        $futurePositive = $this->fnNPV([$reinvest, $positive]) * pow(1 + $reinvest, $n);
        $presentNegative = $this->fnNPV([$finance, $negative]) * (1 + $finance);
        if ($futurePositive <= 0 || $presentNegative >= 0) {
            self::fail('#DIV/0!');
        }

        return $this->finFinite(pow($futurePositive / -$presentNegative, 1 / ($n - 1)) - 1);
    }

    /**
     * 判断现金流是否同时包含正负值。
     *
     * @param  array<int,float>  $values  现金流
     * @return bool 是否同时包含正负值
     */
    private function finHasMixedSigns(array $values): bool
    {
        $hasPos = false;
        $hasNeg = false;
        foreach ($values as $value) {
            if ($value > 0) {
                $hasPos = true;
            } elseif ($value < 0) {
                $hasNeg = true;
            }
        }

        return $hasPos && $hasNeg;
    }

    /**
     * 计算现金流绝对规模（用于迭代收敛阈值）。
     *
     * @param  array<int,float>  $values  数值列表
     * @return float 绝对规模
     */
    private function finScale(array $values): float
    {
        $scale = 0.0;
        foreach ($values as $value) {
            $scale += abs($value);
        }

        return $scale;
    }

    /**
     * FVSCHEDULE(principal, schedule)：按各期变动利率复利。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 终值
     */
    private function fnFVSchedule(array $args): float
    {
        $principal = $this->toNumber($this->arg($args, 0));
        $rates = $this->finSeries([$this->arg($args, 1)]);
        $value = $principal;
        foreach ($rates as $rate) {
            $this->tick();
            if ($rate <= -1) {
                self::fail('#NUM!');
            }
            $value *= 1 + $rate;
        }

        return $this->finFinite($value);
    }

    /**
     * RRI(nper, pv, fv)：等效复利增长率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 每期增长率
     */
    private function fnRRI(array $args): float
    {
        $n = $this->toNumber($this->arg($args, 0));
        $pv = $this->toNumber($this->arg($args, 1));
        $fv = $this->toNumber($this->arg($args, 2));
        if ($n <= 0 || $pv <= 0 || $fv <= 0) {
            self::fail('#NUM!');
        }

        return $this->finFinite(pow($fv / $pv, 1 / $n) - 1);
    }

    /**
     * PDURATION(rate, pv, fv)：达到目标金额所需期数。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 期数
     */
    private function fnPDuration(array $args): float
    {
        $r = $this->toNumber($this->arg($args, 0));
        $pv = $this->toNumber($this->arg($args, 1));
        $fv = $this->toNumber($this->arg($args, 2));
        if ($r <= 0 || $pv <= 0 || $fv <= 0) {
            self::fail('#NUM!');
        }

        return $this->finFinite(log($fv / $pv) / log(1 + $r));
    }

    /**
     * EFFECT(nominal_rate, npery)：名义年利率转实际年利率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 实际年利率
     */
    private function fnEffect(array $args): float
    {
        $nominal = $this->toNumber($this->arg($args, 0));
        $periods = (int) $this->toNumber($this->arg($args, 1));
        if ($nominal <= 0 || $periods < 1) {
            self::fail('#NUM!');
        }

        return $this->finFinite(pow(1 + $nominal / $periods, $periods) - 1);
    }

    /**
     * NOMINAL(effect_rate, npery)：实际年利率转名义年利率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 名义年利率
     */
    private function fnNominal(array $args): float
    {
        $effect = $this->toNumber($this->arg($args, 0));
        $periods = (int) $this->toNumber($this->arg($args, 1));
        if ($effect <= 0 || $periods < 1) {
            self::fail('#NUM!');
        }

        return $this->finFinite($periods * (pow(1 + $effect, 1 / $periods) - 1));
    }

    /**
     * SLN(cost, salvage, life)：直线法每期折旧。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 每期折旧额
     */
    private function fnSLN(array $args): float
    {
        $cost = $this->toNumber($this->arg($args, 0));
        $salvage = $this->toNumber($this->arg($args, 1));
        $life = $this->toNumber($this->arg($args, 2));
        if ($life <= 0) {
            self::fail('#NUM!');
        }

        return $this->finFinite(($cost - $salvage) / $life);
    }

    /**
     * SYD(cost, salvage, life, per)：年数总和法指定期折旧。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 折旧额
     */
    private function fnSYD(array $args): float
    {
        $cost = $this->toNumber($this->arg($args, 0));
        $salvage = $this->toNumber($this->arg($args, 1));
        $life = $this->toNumber($this->arg($args, 2));
        $per = $this->toNumber($this->arg($args, 3));
        if ($life <= 0 || $per < 1 || $per > $life) {
            self::fail('#NUM!');
        }

        return $this->finFinite(($cost - $salvage) * ($life - $per + 1) * 2 / ($life * ($life + 1)));
    }

    /**
     * DDB(cost, salvage, life, period, [factor])：双倍余额递减法（不强制截断至残值）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 折旧额
     */
    private function fnDDB(array $args): float
    {
        $cost = $this->toNumber($this->arg($args, 0));
        $life = $this->toNumber($this->arg($args, 2));
        $period = (int) $this->toNumber($this->arg($args, 3));
        $factor = $this->toNumber($this->arg($args, 4, 2));
        if ($cost < 0 || $life <= 0 || $period < 1 || $factor <= 0) {
            self::fail('#NUM!');
        }
        $book = $cost;
        $dep = 0.0;
        for ($p = 1; $p <= $period; $p++) {
            $this->tick();
            $dep = min($book * $factor / $life, $book);
            $book -= $dep;
        }

        return $this->finFinite($dep);
    }

    /**
     * DB(cost, salvage, life, period, [month])：固定余额递减法，折旧率保留三位小数。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 折旧额
     */
    private function fnDB(array $args): float
    {
        $cost = $this->toNumber($this->arg($args, 0));
        $salvage = $this->toNumber($this->arg($args, 1));
        $life = $this->toNumber($this->arg($args, 2));
        $period = (int) $this->toNumber($this->arg($args, 3));
        $month = (int) $this->toNumber($this->arg($args, 4, 12));
        if ($cost <= 0 || $salvage < 0 || $salvage >= $cost || $life <= 0 || $period < 1 || $month < 1 || $month > 12) {
            self::fail('#NUM!');
        }
        $rate = round(1 - pow($salvage / $cost, 1 / $life), 3);
        $accumulated = 0.0;
        $dep = 0.0;
        for ($p = 1; $p <= $period; $p++) {
            $this->tick();
            if ($p === 1) {
                $dep = $cost * $rate * $month / 12;
            } elseif ($p === (int) $life + 1) {
                $dep = ($cost - $accumulated) * $rate * (12 - $month) / 12;
            } else {
                $dep = ($cost - $accumulated) * $rate;
            }
            $accumulated += $dep;
        }

        return $this->finFinite($dep);
    }

    /**
     * VDB(cost, salvage, life, start, end, [factor], [no_switch])：可变余额递减法，支持切换直线法。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 区间折旧合计
     */
    private function fnVDB(array $args): float
    {
        $cost = $this->toNumber($this->arg($args, 0));
        $salvage = $this->toNumber($this->arg($args, 1));
        $life = $this->toNumber($this->arg($args, 2));
        $start = $this->toNumber($this->arg($args, 3));
        $end = $this->toNumber($this->arg($args, 4));
        $factor = $this->toNumber($this->arg($args, 5, 2));
        $noSwitch = $this->toBool($this->arg($args, 6, false));
        if ($cost <= 0 || $salvage < 0 || $salvage >= $cost || $life <= 0 || $start < 0 || $end < $start || $factor <= 0) {
            self::fail('#NUM!');
        }
        $end = min($end, $life);
        $book = $cost;
        $total = 0.0;
        $maxPeriod = (int) ceil($end);
        for ($p = 1; $p <= $maxPeriod; $p++) {
            $this->tick();
            $from = $p - 1;
            $to = min((float) $p, $end);
            $fraction = $to - $from;
            if ($fraction <= 0) {
                break;
            }
            $ddb = min($book * $factor / $life, $book - $salvage) * $fraction;
            $sln = ($book - $salvage) / ($life - $from) * $fraction;
            $dep = min((! $noSwitch && $sln > $ddb) ? $sln : $ddb, $book - $salvage);
            $overlap = min($to, $end) - max($from, $start);
            if ($overlap > 0) {
                $total += $dep * ($overlap / $fraction);
            }
            $book -= $dep;
        }

        return $this->finFinite($total);
    }

    /**
     * 把日期序列号按月平移（超出目标月天数时截断到月末）。
     *
     * @param  float  $serial  Excel 日期序列号
     * @param  int  $months  平移月数（可为负）
     * @return float 平移后的日期序列号
     */
    private function finMonthIncrement(float $serial, int $months): float
    {
        $date = $this->serialToDate($serial);
        $index = (int) $date->format('Y') * 12 + (int) $date->format('n') - 1 + $months;
        $year = intdiv($index, 12);
        $month = $index % 12 + 1;
        if ($year < 1900 || $year > 9999) {
            self::fail('#NUM!');
        }
        $firstDay = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), new \DateTimeZone('UTC'));
        $day = min((int) $date->format('j'), (int) $firstDay->format('t'));

        return $this->dateToSerial($date->setDate($year, $month, $day));
    }

    /**
     * 按日计数基准计算两个日期之间的天数（0/4 为 30/360，1/2/3 为实际天数）。
     *
     * @param  float  $start  起始日期序列号
     * @param  float  $end  结束日期序列号
     * @param  int  $basis  日计数基准 0~4
     * @return float 计息天数
     */
    private function finDayCount(float $start, float $end, int $basis): float
    {
        $a = $this->serialToDate($start);
        $b = $this->serialToDate($end);
        $y1 = (int) $a->format('Y');
        $m1 = (int) $a->format('n');
        $d1 = (int) $a->format('j');
        $y2 = (int) $b->format('Y');
        $m2 = (int) $b->format('n');
        $d2 = (int) $b->format('j');
        if ($basis === 0) {
            if ($d1 === 31) {
                $d1 = 30;
            }
            if ($d1 === 30 && $d2 === 31) {
                $d2 = 30;
            }
        } elseif ($basis === 4) {
            $d1 = min($d1, 30);
            $d2 = min($d2, 30);
        }

        if ($basis === 0 || $basis === 4) {
            return (float) (360 * ($y2 - $y1) + 30 * ($m2 - $m1) + ($d2 - $d1));
        }

        return (float) round($end - $start);
    }

    /**
     * 获取日计数基准对应的年天数分母。
     *
     * @param  int  $basis  日计数基准 0~4
     * @return float 年天数
     */
    private function finBasisDenominator(int $basis): float
    {
        return match ($basis) {
            3 => 365.0,
            1 => 365.25,
            default => 360.0,
        };
    }

    /**
     * 计算当前票息周期的关键日期与天数信息。
     *
     * @param  float  $settlement  结算日序列号
     * @param  float  $maturity  到期日序列号
     * @param  int  $frequency  年付息次数（1/2/4）
     * @param  int  $basis  日计数基准
     * @return array<string,float> 票息信息
     */
    private function finCouponInfo(float $settlement, float $maturity, int $frequency, int $basis): array
    {
        if ($settlement >= $maturity || ! in_array($frequency, [1, 2, 4], true)) {
            self::fail('#NUM!');
        }
        $step = intdiv(12, $frequency);
        $next = $maturity;
        $prev = $this->finMonthIncrement($next, -$step);
        $iterations = 0;
        while ($prev > $settlement) {
            $this->tick();
            if (++$iterations > 200) {
                self::fail('#NUM!');
            }
            $next = $prev;
            $prev = $this->finMonthIncrement($next, -$step);
        }
        $count = 0;
        $cursor = $next;
        while ($cursor <= $maturity + 0.000001 && $count < 1000) {
            $this->tick();
            $count++;
            $cursor = $this->finMonthIncrement($cursor, $step);
        }

        return [
            'num' => (float) $count,
            'prev' => $prev,
            'next' => $next,
            'dsb' => $this->finDayCount($prev, $settlement, $basis),
            'dsc' => $this->finDayCount($settlement, $next, $basis),
            'period' => $this->finDayCount($prev, $next, $basis),
            'dsm' => $this->finDayCount($settlement, $maturity, $basis),
            'dse' => $this->finDayCount($settlement, $this->finMonthIncrement($settlement, $step), $basis),
            'dim' => $this->finDayCount($this->finMonthIncrement($maturity, -$step), $maturity, $basis),
        ];
    }

    /**
     * 解析债券函数公共参数（结算日、到期日、频率、基准）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  int  $frequencyIndex  频率参数下标
     * @param  int  $basisIndex  基准参数下标
     * @return array{0:float,1:float,2:int,3:int} 解析结果
     */
    private function finBondArgs(array $args, int $frequencyIndex, int $basisIndex): array
    {
        $settlement = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $frequency = (int) $this->toNumber($this->arg($args, $frequencyIndex, 2));
        $basis = (int) $this->toNumber($this->arg($args, $basisIndex, 0));
        if (! in_array($frequency, [1, 2, 4], true) || $basis < 0 || $basis > 4) {
            self::fail('#NUM!');
        }

        return [$settlement, $maturity, $frequency, $basis];
    }

    /**
     * COUPDAYBS / COUPDAYS / COUPDAYSNC / COUPNCD / COUPNUM / COUPPCD。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  string  $part  返回字段标识
     * @return float 计算结果
     */
    private function fnCouponPart(array $args, string $part): float
    {
        [$settlement, $maturity, $frequency, $basis] = $this->finBondArgs($args, 2, 3);
        $info = $this->finCouponInfo($settlement, $maturity, $frequency, $basis);

        $key = match ($part) {
            'bs' => 'dsb',
            'ncs' => 'dsc',
            'days' => 'period',
            'ncd' => 'next',
            'pcd' => 'prev',
            default => $part,
        };

        return $info[$key];
    }

    /**
     * 计算附息债券的干净价格（PRICE 核心公式，供 YIELD / DURATION 复用）。
     *
     * @param  float  $settlement  结算日
     * @param  float  $maturity  到期日
     * @param  float  $rate  票面利率
     * @param  float  $yield  到期收益率
     * @param  float  $redemption  赎回价
     * @param  int  $frequency  年付息次数
     * @param  int  $basis  日计数基准
     * @return float 干净价格
     */
    private function finBondPrice(float $settlement, float $maturity, float $rate, float $yield, float $redemption, int $frequency, int $basis): float
    {
        if ($yield <= -1 || $rate < 0 || $redemption <= 0) {
            self::fail('#NUM!');
        }
        $info = $this->finCouponInfo($settlement, $maturity, $frequency, $basis);
        $coupon = 100 * $rate / $frequency;
        $dsc = $info['period'] > 0 ? $info['dsc'] / $info['period'] : 0.0;
        $accruedFraction = $info['period'] > 0 ? $info['dsb'] / $info['period'] : 0.0;
        $discount = 1 + $yield / $frequency;
        $sum = 0.0;
        $n = (int) $info['num'];
        for ($k = 1; $k <= $n; $k++) {
            $this->tick();
            $sum += $coupon / pow($discount, $k - 1 + $dsc);
        }
        $sum += $redemption / pow($discount, $n - 1 + $dsc);

        return $this->finFinite($sum - $coupon * $accruedFraction);
    }

    /**
     * PRICE(settlement, maturity, rate, yld, redemption, frequency, basis)。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 债券干净价格
     */
    private function fnBondPrice(array $args): float
    {
        [$settlement, $maturity, $frequency, $basis] = $this->finBondArgs($args, 5, 6);
        $rate = $this->toNumber($this->arg($args, 2));
        $yield = $this->toNumber($this->arg($args, 3));
        $redemption = $this->toNumber($this->arg($args, 4, 100));

        return $this->finBondPrice($settlement, $maturity, $rate, $yield, $redemption, $frequency, $basis);
    }

    /**
     * YIELD(settlement, maturity, rate, pr, redemption, frequency, basis)：反求到期收益率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 到期收益率
     */
    private function fnBondYield(array $args): float
    {
        [$settlement, $maturity, $frequency, $basis] = $this->finBondArgs($args, 5, 6);
        $rate = $this->toNumber($this->arg($args, 2));
        $price = $this->toNumber($this->arg($args, 3));
        $redemption = $this->toNumber($this->arg($args, 4, 100));
        if ($price <= 0) {
            self::fail('#NUM!');
        }
        $lo = -0.999999;
        $hi = 1.0;
        for ($i = 0; $i < 30; $i++) {
            $this->tick();
            try {
                if ($this->finBondPrice($settlement, $maturity, $rate, $hi, $redemption, $frequency, $basis) <= $price) {
                    break;
                }
            } catch (FormulaError) {
                break;
            }
            $hi *= 2;
        }
        for ($i = 0; $i < 120; $i++) {
            $this->tick();
            $mid = ($lo + $hi) / 2;
            try {
                $candidate = $this->finBondPrice($settlement, $maturity, $rate, $mid, $redemption, $frequency, $basis);
            } catch (FormulaError) {
                $hi = $mid;
                continue;
            }
            if (abs($candidate - $price) <= 1e-9) {
                return $mid;
            }
            if ($candidate > $price) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return ($lo + $hi) / 2;
    }

    /**
     * DURATION / MDURATION：麦考利久期与修正久期。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $modified  true 返回修正久期
     * @return float 久期（年）
     */
    private function fnBondDuration(array $args, bool $modified = false): float
    {
        [$settlement, $maturity, $frequency, $basis] = $this->finBondArgs($args, 5, 6);
        $rate = $this->toNumber($this->arg($args, 2));
        $yield = $this->toNumber($this->arg($args, 3));
        $redemption = $this->toNumber($this->arg($args, 4, 100));
        if ($yield <= -1 || $yield / $frequency <= -1) {
            self::fail('#NUM!');
        }
        $info = $this->finCouponInfo($settlement, $maturity, $frequency, $basis);
        $coupon = 100 * $rate / $frequency;
        $dsc = $info['period'] > 0 ? $info['dsc'] / $info['period'] : 0.0;
        $discount = 1 + $yield / $frequency;
        $weighted = 0.0;
        $present = 0.0;
        $n = (int) $info['num'];
        for ($k = 1; $k <= $n; $k++) {
            $this->tick();
            $t = ($k - 1 + $dsc) / $frequency;
            $pv = $coupon / pow($discount, $k - 1 + $dsc);
            $weighted += $t * $pv;
            $present += $pv;
        }
        $tRedemption = ($n - 1 + $dsc) / $frequency;
        $pvRedemption = $redemption / pow($discount, $n - 1 + $dsc);
        $weighted += $tRedemption * $pvRedemption;
        $present += $pvRedemption;
        if ($present <= 0) {
            self::fail('#NUM!');
        }
        $duration = $weighted / $present;

        return $this->finFinite($modified ? $duration / (1 + $yield / $frequency) : $duration);
    }

    /**
     * ACCRINT(issue, first_interest, settlement, rate, [par], [frequency], [basis], [calc_method])。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 应计利息
     */
    private function fnAccrint(array $args): float
    {
        $issue = $this->toNumber($this->arg($args, 0));
        $first = $this->toNumber($this->arg($args, 1));
        $settlement = $this->toNumber($this->arg($args, 2));
        $rate = $this->toNumber($this->arg($args, 3));
        $par = $this->toNumber($this->arg($args, 4, 1000));
        $frequency = (int) $this->toNumber($this->arg($args, 5, 1));
        $basis = (int) $this->toNumber($this->arg($args, 6, 0));
        $fromIssue = $this->toBool($this->arg($args, 7, true));
        if ($settlement <= $issue || $rate <= 0 || $par <= 0 || ! in_array($frequency, [1, 2, 4], true) || $basis < 0 || $basis > 4) {
            self::fail('#NUM!');
        }
        $start = (! $fromIssue && $settlement > $first) ? $first : $issue;
        if ($settlement <= $start) {
            self::fail('#NUM!');
        }

        return $this->finFinite($par * $rate * $this->finDayCount($start, $settlement, $basis) / $this->finBasisDenominator($basis));
    }

    /**
     * ACCRINTM(issue, maturity, rate, [par], [basis])：到期一次还本付息的应计利息。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 应计利息
     */
    private function fnAccrintm(array $args): float
    {
        $issue = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $rate = $this->toNumber($this->arg($args, 2));
        $par = $this->toNumber($this->arg($args, 3, 1000));
        $basis = (int) $this->toNumber($this->arg($args, 4, 0));
        if ($maturity <= $issue || $rate <= 0 || $par <= 0 || $basis < 0 || $basis > 4) {
            self::fail('#NUM!');
        }
        $days = $this->finDayCount($issue, $maturity, $basis);

        return $this->finFinite($par * $rate * $days / $this->finBasisDenominator($basis));
    }

    /**
     * INTRATE / RECEIVED / DISC / PRICEDISC / YIELDDISC 共用的贴现天数计算。
     *
     * @param  float  $settlement  结算日
     * @param  float  $maturity  到期日
     * @param  int  $basis  日计数基准
     * @return float 计息分母天数
     */
    private function finDiscountDays(float $settlement, float $maturity, int $basis): float
    {
        if ($maturity <= $settlement || $basis < 0 || $basis > 4) {
            self::fail('#NUM!');
        }

        return $this->finDayCount($settlement, $maturity, $basis);
    }

    /**
     * INTRATE(settlement, maturity, investment, redemption, [basis])：单利年化利率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 年化利率
     */
    private function fnIntrate(array $args): float
    {
        $settlement = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $investment = $this->toNumber($this->arg($args, 2));
        $redemption = $this->toNumber($this->arg($args, 3));
        $basis = (int) $this->toNumber($this->arg($args, 4, 0));
        if ($investment <= 0 || $redemption <= 0) {
            self::fail('#NUM!');
        }
        $days = $this->finDiscountDays($settlement, $maturity, $basis);

        return $this->finFinite(($redemption - $investment) / $investment * $this->finBasisDenominator($basis) / $days);
    }

    /**
     * RECEIVED(settlement, maturity, investment, discount, [basis])：贴现证券到期实收金额。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 到期实收金额
     */
    private function fnReceived(array $args): float
    {
        $settlement = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $investment = $this->toNumber($this->arg($args, 2));
        $discount = $this->toNumber($this->arg($args, 3));
        $basis = (int) $this->toNumber($this->arg($args, 4, 0));
        if ($investment <= 0 || $discount <= 0) {
            self::fail('#NUM!');
        }
        $days = $this->finDiscountDays($settlement, $maturity, $basis);
        $denominator = 1 - $discount * $days / $this->finBasisDenominator($basis);
        if ($denominator <= 0) {
            self::fail('#NUM!');
        }

        return $this->finFinite($investment / $denominator);
    }

    /**
     * DISC(settlement, maturity, pr, redemption, [basis])：贴现率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 贴现率
     */
    private function fnDisc(array $args): float
    {
        $settlement = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $price = $this->toNumber($this->arg($args, 2));
        $redemption = $this->toNumber($this->arg($args, 3));
        $basis = (int) $this->toNumber($this->arg($args, 4, 0));
        if ($price <= 0 || $redemption <= 0) {
            self::fail('#NUM!');
        }
        $days = $this->finDiscountDays($settlement, $maturity, $basis);

        return $this->finFinite(($redemption - $price) / $redemption * $this->finBasisDenominator($basis) / $days);
    }

    /**
     * PRICEDISC(settlement, maturity, discount, redemption, [basis])：贴现债券价格。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 价格
     */
    private function fnPriceDisc(array $args): float
    {
        $settlement = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $discount = $this->toNumber($this->arg($args, 2));
        $redemption = $this->toNumber($this->arg($args, 3));
        $basis = (int) $this->toNumber($this->arg($args, 4, 0));
        if ($discount <= 0 || $redemption <= 0) {
            self::fail('#NUM!');
        }
        $days = $this->finDiscountDays($settlement, $maturity, $basis);

        return $this->finFinite($redemption * (1 - $discount * $days / $this->finBasisDenominator($basis)));
    }

    /**
     * YIELDDISC(settlement, maturity, pr, redemption, [basis])：贴现债券年化收益率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 年化收益率
     */
    private function fnYieldDisc(array $args): float
    {
        $settlement = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $price = $this->toNumber($this->arg($args, 2));
        $redemption = $this->toNumber($this->arg($args, 3));
        $basis = (int) $this->toNumber($this->arg($args, 4, 0));
        if ($price <= 0 || $redemption <= 0) {
            self::fail('#NUM!');
        }
        $days = $this->finDiscountDays($settlement, $maturity, $basis);

        return $this->finFinite(($redemption - $price) / $price * $this->finBasisDenominator($basis) / $days);
    }

    /**
     * PRICEMAT(settlement, maturity, issue, rate, yld, [basis])：到期付息债券价格。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 价格
     */
    private function fnPriceMat(array $args): float
    {
        $settlement = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $issue = $this->toNumber($this->arg($args, 2));
        $rate = $this->toNumber($this->arg($args, 3));
        $yield = $this->toNumber($this->arg($args, 4));
        $basis = (int) $this->toNumber($this->arg($args, 5, 0));
        if ($settlement < $issue || $rate < 0 || $yield <= -1 || $basis < 0 || $basis > 4) {
            self::fail('#NUM!');
        }
        $dsm = $this->finDiscountDays($settlement, $maturity, $basis);
        $dse = $this->finDayCount($settlement, $maturity, $basis);
        $dim = $this->finDayCount($issue, $maturity, $basis);
        $denom = $this->finBasisDenominator($basis);

        return $this->finFinite((100 + $rate * 100 * $dim / $denom) / (1 + $yield * $dsm / $denom) - $rate * 100 * $dse / $denom);
    }

    /**
     * YIELDMAT(settlement, maturity, issue, rate, pr, [basis])：到期付息债券收益率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 年化收益率
     */
    private function fnYieldMat(array $args): float
    {
        $settlement = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $issue = $this->toNumber($this->arg($args, 2));
        $rate = $this->toNumber($this->arg($args, 3));
        $price = $this->toNumber($this->arg($args, 4));
        $basis = (int) $this->toNumber($this->arg($args, 5, 0));
        if ($settlement < $issue || $rate < 0 || $price <= 0 || $basis < 0 || $basis > 4) {
            self::fail('#NUM!');
        }
        $dsm = $this->finDiscountDays($settlement, $maturity, $basis);
        $dse = $this->finDayCount($settlement, $maturity, $basis);
        $dim = $this->finDayCount($issue, $maturity, $basis);
        $denom = $this->finBasisDenominator($basis);
        $accrued = $rate * 100 * $dse / $denom;
        if ($price + $accrued <= 0) {
            self::fail('#NUM!');
        }

        return $this->finFinite(((100 + $rate * 100 * $dim / $denom) / ($price + $accrued) - 1) * $denom / $dsm);
    }

    /**
     * TBILLEQ / TBILLPRICE / TBILLYIELD 共用的国库券剩余天数（不超过 182 天）。
     *
     * @param  float  $settlement  结算日
     * @param  float  $maturity  到期日
     * @return float 剩余天数
     */
    private function finTBillDays(float $settlement, float $maturity): float
    {
        if ($maturity <= $settlement) {
            self::fail('#NUM!');
        }
        $days = (float) round($maturity - $settlement);
        if ($days > 182) {
            self::fail('#NUM!');
        }

        return $days;
    }

    /**
     * TBILLEQ(settlement, maturity, discount)：国库券等效债券收益率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 等效收益率
     */
    private function fnTBillEq(array $args): float
    {
        $settlement = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $discount = $this->toNumber($this->arg($args, 2));
        $days = $this->finTBillDays($settlement, $maturity);
        $denominator = 360 - $discount * $days;
        if ($discount <= 0 || $denominator <= 0) {
            self::fail('#NUM!');
        }

        return $this->finFinite(365 * $discount / $denominator);
    }

    /**
     * TBILLPRICE(settlement, maturity, discount)：国库券价格。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 价格
     */
    private function fnTBillPrice(array $args): float
    {
        $settlement = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $discount = $this->toNumber($this->arg($args, 2));
        $days = $this->finTBillDays($settlement, $maturity);
        if ($discount <= 0) {
            self::fail('#NUM!');
        }

        return $this->finFinite(100 * (1 - $discount * $days / 360));
    }

    /**
     * TBILLYIELD(settlement, maturity, pr)：国库券收益率。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 收益率
     */
    private function fnTBillYield(array $args): float
    {
        $settlement = $this->toNumber($this->arg($args, 0));
        $maturity = $this->toNumber($this->arg($args, 1));
        $price = $this->toNumber($this->arg($args, 2));
        $days = $this->finTBillDays($settlement, $maturity);
        if ($price <= 0) {
            self::fail('#NUM!');
        }

        return $this->finFinite((100 - $price) / $price * 360 / $days);
    }

    /**
     * 分数报价的缩放位数：10^ceil(log10(fraction))。
     *
     * @param  int  $fraction  分母
     * @return float 缩放因子
     */
    private function finFractionScale(int $fraction): float
    {
        return pow(10, (int) ceil(log10($fraction)));
    }

    /**
     * DOLLARDE(fractional_dollar, fraction)：分数报价转十进制价格。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 十进制价格
     */
    private function fnDollarDe(array $args): float
    {
        $value = $this->toNumber($this->arg($args, 0));
        $fraction = (int) $this->toNumber($this->arg($args, 1));
        if ($fraction < 0) {
            self::fail('#NUM!');
        }
        if ($fraction < 1) {
            self::fail('#DIV/0!');
        }
        $sign = $value < 0 ? -1.0 : 1.0;
        $abs = abs($value);
        $whole = floor($abs);
        $numerator = round(($abs - $whole) * $this->finFractionScale($fraction));

        return $this->finFinite($sign * ($whole + $numerator / $fraction));
    }

    /**
     * DOLLARFR(decimal_dollar, fraction)：十进制价格转分数报价。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 分数报价
     */
    private function fnDollarFr(array $args): float
    {
        $value = $this->toNumber($this->arg($args, 0));
        $fraction = (int) $this->toNumber($this->arg($args, 1));
        if ($fraction < 0) {
            self::fail('#NUM!');
        }
        if ($fraction < 1) {
            self::fail('#DIV/0!');
        }
        $sign = $value < 0 ? -1.0 : 1.0;
        $abs = abs($value);
        $whole = floor($abs);
        $numerator = round(($abs - $whole) * $fraction);

        return $this->finFinite($sign * ($whole + $numerator / $this->finFractionScale($fraction)));
    }

    /**
     * STDEV / VAR 系列统计（样本与总体）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $isStdev  true 返回标准差，false 返回方差
     * @param  bool  $sample  true 样本（n-1），false 总体（n）
     * @return float 方差或标准差
     */
    private function fnVariance(array $args, bool $isStdev, bool $sample): float
    {
        $values = $this->finSeries($args);
        $count = count($values);
        $divisor = $sample ? $count - 1 : $count;
        if ($divisor <= 0) {
            self::fail('#DIV/0!');
        }
        $mean = array_sum($values) / $count;
        $sum = 0.0;
        foreach ($values as $value) {
            $sum += ($value - $mean) ** 2;
        }
        $variance = $sum / $divisor;

        return $this->finFinite($isStdev ? sqrt($variance) : $variance);
    }

    /**
     * AVEDEV(values)：平均绝对偏差。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 平均绝对偏差
     */
    private function fnAveDev(array $args): float
    {
        $values = $this->finSeries($args);
        if ($values === []) {
            self::fail('#DIV/0!');
        }
        $mean = array_sum($values) / count($values);
        $sum = 0.0;
        foreach ($values as $value) {
            $sum += abs($value - $mean);
        }

        return $this->finFinite($sum / count($values));
    }

    /**
     * DEVSQ(values)：偏差平方和。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 偏差平方和
     */
    private function fnDevSq(array $args): float
    {
        $values = $this->finSeries($args);
        if ($values === []) {
            self::fail('#DIV/0!');
        }
        $mean = array_sum($values) / count($values);
        $sum = 0.0;
        foreach ($values as $value) {
            $sum += ($value - $mean) ** 2;
        }

        return $this->finFinite($sum);
    }

    /**
     * GEOMEAN(values)：几何平均收益率/倍数。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 几何平均值
     */
    private function fnGeoMean(array $args): float
    {
        $values = $this->finSeries($args);
        if ($values === []) {
            self::fail('#NUM!');
        }
        $logSum = 0.0;
        foreach ($values as $value) {
            if ($value <= 0) {
                self::fail('#NUM!');
            }
            $logSum += log($value);
        }

        return $this->finFinite(exp($logSum / count($values)));
    }

    /**
     * HARMEAN(values)：调和平均值。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 调和平均值
     */
    private function fnHarmMean(array $args): float
    {
        $values = $this->finSeries($args);
        if ($values === []) {
            self::fail('#NUM!');
        }
        $sum = 0.0;
        foreach ($values as $value) {
            if ($value <= 0) {
                self::fail('#NUM!');
            }
            $sum += 1 / $value;
        }

        return $this->finFinite(count($values) / $sum);
    }

    /**
     * LARGE / SMALL：第 k 大/小值。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $isLarge  true 取第 k 大，false 取第 k 小
     * @return float 结果
     */
    private function fnLargeSmall(array $args, bool $isLarge): float
    {
        $values = $this->finSeries([$this->arg($args, 0)]);
        $k = (int) $this->toNumber($this->arg($args, 1));
        if ($k < 1 || $k > count($values)) {
            self::fail('#NUM!');
        }
        sort($values, SORT_NUMERIC);

        return $isLarge ? $values[count($values) - $k] : $values[$k - 1];
    }

    /**
     * RANK / RANK.EQ / RANK.AVG：排名（支持升序/降序与并列平均名次）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $average  并列时是否取平均名次
     * @return float 名次
     */
    private function fnRank(array $args, bool $average): float
    {
        $number = $this->toNumber($this->arg($args, 0));
        $values = $this->finSeries([$this->arg($args, 1)]);
        $ascending = ! $this->toBool($this->arg($args, 2, false));
        $matched = [];
        foreach ($values as $value) {
            if ($ascending ? $value < $number : $value > $number) {
                $matched[] = $value;
            }
        }
        $ties = 0;
        foreach ($values as $value) {
            if (abs($value - $number) < 1e-12) {
                $ties++;
            }
        }
        if ($ties === 0) {
            self::fail('#N/A');
        }

        return $average ? count($matched) + ($ties + 1) / 2 : (float) (count($matched) + 1);
    }

    /**
     * PERCENTILE / QUARTILE 系列：包含与排除端点的线性插值分位数。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $exclusive  true 为 EXC（排除端点），false 为 INC
     * @param  bool  $quartile  true 由 0~4 四分位换算为比例
     * @return float 分位数
     */
    private function fnPercentile(array $args, bool $exclusive, bool $quartile = false): float
    {
        $values = $this->finSeries([$this->arg($args, 0)]);
        $k = $this->toNumber($this->arg($args, 1));
        $n = count($values);
        if ($n < 1) {
            self::fail('#NUM!');
        }
        if ($quartile) {
            if ($k < 0 || $k > 4) {
                self::fail('#NUM!');
            }
            $p = $k / 4;
        } else {
            if ($k < 0 || $k > 1) {
                self::fail('#NUM!');
            }
            $p = $k;
        }
        sort($values, SORT_NUMERIC);
        if ($exclusive) {
            $position = ($n + 1) * $p - 1;
            if ($position < 0 || $position > $n - 1) {
                self::fail('#NUM!');
            }
        } else {
            $position = ($n - 1) * $p;
        }
        $lower = (int) floor($position);
        $upper = (int) ceil($position);
        $fraction = $position - $lower;

        return $this->finFinite($values[$lower] + ($values[$upper] - $values[$lower]) * $fraction);
    }

    /**
     * MODE.SNGL / MODE：众数。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 众数
     */
    private function fnMode(array $args): float
    {
        $values = $this->finSeries($args);
        $frequency = [];
        foreach ($values as $value) {
            $key = (string) round($value, 10);
            $frequency[$key] = ($frequency[$key] ?? 0) + 1;
        }
        if ($frequency === []) {
            self::fail('#N/A');
        }
        arsort($frequency, SORT_NUMERIC);
        $best = array_key_first($frequency);
        $top = reset($frequency);

        return count(array_filter($frequency, static fn (int $count): bool => $count === $top)) === 1
            ? (float) $best
            : self::fail('#N/A');
    }

    /**
     * 提取成对数值数组，供相关/回归分析复用。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $strict  true 要求至少 2 对且容量一致
     * @return array<int,array{0:float,1:float}> 成对数组
     */
    private function finRegressionPairs(array $args, bool $strict = true): array
    {
        $pairs = $this->finPairs([$this->arg($args, 0)], [$this->arg($args, 1)]);
        if ($strict && count($pairs) < 2) {
            self::fail('#DIV/0!');
        }
        $xs = $this->flatten([$this->arg($args, 1) ?? []]);
        $ys = $this->flatten([$this->arg($args, 0) ?? []]);
        if (count($xs) !== count($ys)) {
            self::fail('#N/A');
        }

        return $pairs;
    }

    /**
     * CORREL(known_y, known_x)：皮尔逊相关系数。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 相关系数
     */
    private function fnCorrel(array $args): float
    {
        $pairs = $this->finRegressionPairs($args);
        $n = count($pairs);
        $sumX = 0.0;
        $sumY = 0.0;
        foreach ($pairs as [$y, $x]) {
            $sumX += $x;
            $sumY += $y;
        }
        $meanX = $sumX / $n;
        $meanY = $sumY / $n;
        $cov = 0.0;
        $varX = 0.0;
        $varY = 0.0;
        foreach ($pairs as [$y, $x]) {
            $cov += ($x - $meanX) * ($y - $meanY);
            $varX += ($x - $meanX) ** 2;
            $varY += ($y - $meanY) ** 2;
        }
        if ($varX <= 0 || $varY <= 0) {
            self::fail('#DIV/0!');
        }

        return $this->finFinite($cov / sqrt($varX * $varY));
    }

    /**
     * RSQ(known_y, known_x)：决定系数（相关系数的平方）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float R 平方
     */
    private function fnRSq(array $args): float
    {
        return $this->finFinite($this->fnCorrel($args) ** 2);
    }

    /**
     * COVARIANCE.P / COVARIANCE.S：协方差。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $sample  true 为样本协方差
     * @return float 协方差
     */
    private function fnCovariance(array $args, bool $sample): float
    {
        $pairs = $this->finRegressionPairs($args);
        $n = count($pairs);
        $divisor = $sample ? $n - 1 : $n;
        if ($divisor <= 0) {
            self::fail('#DIV/0!');
        }
        $sumX = 0.0;
        $sumY = 0.0;
        foreach ($pairs as [$y, $x]) {
            $sumX += $x;
            $sumY += $y;
        }
        $meanX = $sumX / $n;
        $meanY = $sumY / $n;
        $cov = 0.0;
        foreach ($pairs as [$y, $x]) {
            $cov += ($x - $meanX) * ($y - $meanY);
        }

        return $this->finFinite($cov / $divisor);
    }

    /**
     * SLOPE(known_y, known_x)：线性回归斜率（Beta）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 斜率
     */
    private function fnSlope(array $args): float
    {
        $pairs = $this->finRegressionPairs($args);
        $n = count($pairs);
        $sumX = 0.0;
        $sumY = 0.0;
        foreach ($pairs as [$y, $x]) {
            $sumX += $x;
            $sumY += $y;
        }
        $meanX = $sumX / $n;
        $meanY = $sumY / $n;
        $cov = 0.0;
        $varX = 0.0;
        foreach ($pairs as [$y, $x]) {
            $cov += ($x - $meanX) * ($y - $meanY);
            $varX += ($x - $meanX) ** 2;
        }
        if ($varX <= 0) {
            self::fail('#DIV/0!');
        }

        return $this->finFinite($cov / $varX);
    }

    /**
     * INTERCEPT(known_y, known_x)：线性回归截距（Alpha）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 截距
     */
    private function fnIntercept(array $args): float
    {
        $pairs = $this->finRegressionPairs($args);
        $sumX = 0.0;
        $sumY = 0.0;
        foreach ($pairs as [$y, $x]) {
            $sumX += $x;
            $sumY += $y;
        }
        $meanX = $sumX / count($pairs);
        $meanY = $sumY / count($pairs);

        return $this->finFinite($meanY - $this->fnSlope($args) * $meanX);
    }

    /**
     * FORECAST.LINEAR(x, known_y, known_x)：一元线性回归预测。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 预测值
     */
    private function fnForecast(array $args): float
    {
        $x = $this->toNumber($this->arg($args, 0));
        $yArgs = [$this->arg($args, 1)];
        $xArgs = [$this->arg($args, 2)];
        $slope = $this->fnSlope([$yArgs[0], $xArgs[0]]);
        $intercept = $this->fnIntercept([$yArgs[0], $xArgs[0]]);

        return $this->finFinite($slope * $x + $intercept);
    }

    /**
     * MAXIFS / MINIFS：多条件极值。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $isMax  true 取最大值
     * @return float 极值（无匹配返回 0）
     */
    private function fnMinMaxIfs(array $args, bool $isMax): float
    {
        $target = $this->flattenVector($this->arg($args, 0));
        $pairs = $this->extractCriteriaPairs($args, 1);
        $best = null;
        foreach ($target as $index => $value) {
            $this->tick();
            if (! $this->matchAllPairs($pairs, $index) || ! is_numeric($value)) {
                continue;
            }
            $num = (float) $value;
            if ($best === null || ($isMax ? $num > $best : $num < $best)) {
                $best = $num;
            }
        }

        return $best ?? 0.0;
    }

    /**
     * DAYS360(start, end, [us])：30/360 计息天数（用于债券与利息结算）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 天数
     */
    private function fnDays360(array $args): float
    {
        $start = $this->toNumber($this->arg($args, 0));
        $end = $this->toNumber($this->arg($args, 1));
        $european = $this->toBool($this->arg($args, 2, false));

        return $this->finDayCount($start, $end, $european ? 4 : 0);
    }

    /**
     * YEARFRAC(start, end, [basis])：两个日期之间占全年的比例。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 年数占比
     */
    private function fnYearFrac(array $args): float
    {
        $start = $this->toNumber($this->arg($args, 0));
        $end = $this->toNumber($this->arg($args, 1));
        $basis = (int) $this->toNumber($this->arg($args, 2, 0));
        if ($end < $start || $basis < 0 || $basis > 4) {
            self::fail('#NUM!');
        }
        $days = $this->finDayCount($start, $end, $basis);
        if ($basis === 1) {
            $a = $this->serialToDate($start);
            $b = $this->serialToDate($end);
            $years = (int) $b->format('Y') - (int) $a->format('Y');
            if (abs($end - $start) <= 366) {
                $leap = $this->finLeapBetween($start, $end);

                return $this->finFinite(($end - $start) / ($leap ? 366.0 : 365.0));
            }

            return $this->finFinite(($end - $start) / max(1.0, $years * 365.25));
        }

        return $this->finFinite($days / $this->finBasisDenominator($basis));
    }

    /**
     * 判断日期区间是否包含 2 月 29 日。
     *
     * @param  float  $start  起始序列号
     * @param  float  $end  结束序列号
     * @return bool 是否包含闰日
     */
    private function finLeapBetween(float $start, float $end): bool
    {
        $year = (int) $this->serialToDate($start)->format('Y');
        $lastYear = (int) $this->serialToDate($end)->format('Y');
        for ($y = $year; $y <= $lastYear; $y++) {
            if (($y % 4 === 0 && $y % 100 !== 0) || $y % 400 === 0) {
                $feb29 = $this->dateToSerial(new \DateTimeImmutable(sprintf('%04d-02-29', $y), new \DateTimeZone('UTC')));
                if ($feb29 >= $start && $feb29 <= $end) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 解析周末掩码：整数 1~7 / 11~17 或 7 位 0/1 字符串（1 表示休息日）。
     *
     * @param  mixed  $spec  周末代码
     * @return array<int,bool> 周一(0)到周日(6)是否为休息日
     */
    private function finWeekendMask(mixed $spec): array
    {
        if (is_string($spec) && preg_match('/^[01]{7}$/', $spec) === 1) {
            $mask = [];
            for ($i = 0; $i < 7; $i++) {
                $mask[] = $spec[$i] === '1';
            }

            return $mask;
        }
        $code = (int) $this->toNumber($spec);
        if ($code >= 1 && $code <= 7) {
            $start = $code - 1;

            return array_map(static fn (int $i): bool => ($i - $start + 7) % 7 < 2, range(0, 6));
        }
        if ($code >= 11 && $code <= 17) {
            $only = $code - 11;

            return array_map(static fn (int $i): bool => $i === $only, range(0, 6));
        }
        self::fail('#NUM!');
    }

    /**
     * 解析节假日日期序列。
     *
     * @param  mixed  $holidays  节假日参数（区域或标量）
     * @return array<int,true> 以日期序列号为键的节假日集合
     */
    private function finHolidays(mixed $holidays): array
    {
        if ($holidays === null) {
            return [];
        }
        $set = [];
        foreach ($this->flatten([$holidays]) as $day) {
            if (self::isError($day)) {
                self::fail((string) $day);
            }
            if ($day === null || $day === '' || ! is_numeric($day)) {
                continue;
            }
            $set[(int) round((float) $day)] = true;
        }

        return $set;
    }

    /**
     * NETWORKDAYS / NETWORKDAYS.INTL：两个日期之间的工作日天数（含首尾）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $international  true 支持自定义周末与节假日
     * @return int 工作日天数
     */
    private function fnNetworkDays(array $args, bool $international): int
    {
        $start = (int) round($this->toNumber($this->arg($args, 0)));
        $end = (int) round($this->toNumber($this->arg($args, 1)));
        $mask = $international ? $this->finWeekendMask($this->arg($args, 2, 1)) : $this->finWeekendMask(1);
        $holidays = $this->finHolidays($international ? $this->arg($args, 3) : $this->arg($args, 2));
        $sign = $end >= $start ? 1 : -1;
        $from = min($start, $end);
        $to = max($start, $end);
        if ($to - $from > 100000) {
            self::fail('#NUM!');
        }
        $count = 0;
        for ($day = $from; $day <= $to; $day++) {
            $this->tick();
            $weekday = (int) $this->serialToDate((float) $day)->format('N') - 1;
            if (! $mask[$weekday] && ! isset($holidays[$day])) {
                $count++;
            }
        }

        return $count * $sign;
    }

    /**
     * WORKDAY / WORKDAY.INTL：推算 N 个工作日后的日期。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $international  true 支持自定义周末与节假日
     * @return float 目标日期序列号
     */
    private function fnWorkday(array $args, bool $international): float
    {
        $start = (int) round($this->toNumber($this->arg($args, 0)));
        $days = (int) $this->toNumber($this->arg($args, 1));
        $mask = $international ? $this->finWeekendMask($this->arg($args, 2, 1)) : $this->finWeekendMask(1);
        $holidays = $this->finHolidays($international ? $this->arg($args, 3) : $this->arg($args, 2));
        $step = $days >= 0 ? 1 : -1;
        $remaining = abs($days);
        $cursor = $start;
        $guard = 0;
        while ($remaining > 0) {
            $this->tick();
            if (++$guard > 100000) {
                self::fail('#NUM!');
            }
            $cursor += $step;
            $weekday = (int) $this->serialToDate((float) $cursor)->format('N') - 1;
            if (! $mask[$weekday] && ! isset($holidays[$cursor])) {
                $remaining--;
            }
        }

        return (float) $cursor;
    }

    /**
     * WEEKNUM(serial, [return_type])：按指定规则计算一年中的第几周。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return int 周序号
     */
    private function fnWeekNum(array $args): int
    {
        $serial = $this->toNumber($this->arg($args, 0));
        $type = (int) $this->toNumber($this->arg($args, 1, 1));
        $date = $this->serialToDate($serial);
        if ($type === 21) {
            return (int) $date->format('W');
        }
        $startDay = match ($type) {
            1, 17 => 1,
            2, 11 => 2,
            12 => 3,
            13 => 4,
            14 => 5,
            15 => 6,
            16 => 0,
            default => self::fail('#NUM!'),
        };
        $jan1 = new \DateTimeImmutable($date->format('Y').'-01-01', new \DateTimeZone('UTC'));
        $offset = ((int) $jan1->format('w') - $startDay + 7) % 7;
        $dayOfYear = (int) $date->format('z') + 1;

        return (int) ceil(($dayOfYear + $offset) / 7);
    }

    /**
     * XLOOKUP(lookup, lookup_array, return_array, [if_not_found], [match_mode], [search_mode])。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return mixed 匹配结果或 #N/A
     */
    private function fnXLookup(array $args): mixed
    {
        if (count($args) < 3) {
            return '#VALUE!';
        }
        $lookup = self::scalar($args[0]);
        $keys = $this->flattenVector($args[1]);
        $returns = $this->flattenVector($args[2]);
        if (count($keys) !== count($returns)) {
            return '#N/A';
        }
        $notFound = $args[3] ?? '#N/A';
        $mode = (int) $this->toNumber($this->arg($args, 4, 0));
        $search = (int) $this->toNumber($this->arg($args, 5, 1));
        if (! in_array($mode, [-1, 0, 1, 2], true) || ! in_array($search, [-2, -1, 1, 2], true)) {
            self::fail('#VALUE!');
        }
        $indices = $search < 0 ? array_reverse(array_keys($keys)) : array_keys($keys);
        if ($search === 2 || $search === -2) {
            usort($indices, static function (int $a, int $b) use ($keys, $search): int {
                $cmp = $keys[$a] <=> $keys[$b];

                return $search === 2 ? $cmp : -$cmp;
            });
        }
        $bestIndex = null;
        $bestDistance = INF;
        foreach ($indices as $index) {
            $this->tick();
            $key = $keys[$index];
            if ($mode === 2 && is_string($key) && is_string($lookup)) {
                if ($this->wildcardMatch($lookup, $key)) {
                    return self::scalar($returns[$index]);
                }
                continue;
            }
            if ($mode === 0) {
                if ($this->criteriaEqual($key, $lookup)) {
                    return self::scalar($returns[$index]);
                }
                continue;
            }
            if (! is_numeric($key) || ! is_numeric($lookup)) {
                continue;
            }
            $diff = (float) $key - (float) $lookup;
            $valid = ($mode === 1 && $diff >= 0) || ($mode === -1 && $diff <= 0);
            if (! $valid || abs($diff) >= $bestDistance) {
                continue;
            }
            $bestDistance = abs($diff);
            $bestIndex = $index;
        }

        return $bestIndex === null ? self::scalar($notFound) : self::scalar($returns[$bestIndex]);
    }

    /**
     * LOOKUP(lookup, lookup_vector, [result_vector])：近似升序查找。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return mixed 匹配结果或 #N/A
     */
    private function fnLookup(array $args): mixed
    {
        $lookup = self::scalar($args[0] ?? null);
        $keys = $this->flattenVector($args[1] ?? []);
        $result = isset($args[2]) ? $this->flattenVector($args[2]) : $keys;
        if (count($keys) !== count($result)) {
            self::fail('#N/A');
        }
        $best = null;
        foreach ($keys as $index => $key) {
            if ($this->criteriaEqual($key, $lookup)) {
                return self::scalar($result[$index]);
            }
            if (is_numeric($key) && is_numeric($lookup) && (float) $key <= (float) $lookup) {
                if ($best === null || (float) $key > (float) $keys[$best]) {
                    $best = $index;
                }
            }
        }

        return $best === null ? '#N/A' : self::scalar($result[$best]);
    }

    /**
     * SWITCH(expr, value1, result1, ..., [default])：多分支匹配。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return mixed 命中的结果
     */
    private function fnSwitch(array $args): mixed
    {
        if (count($args) < 3) {
            return '#VALUE!';
        }
        $expression = self::scalar($args[0]);
        $count = count($args);
        for ($i = 1; $i < $count - 1; $i += 2) {
            if ($this->criteriaEqual(self::scalar($args[$i]), $expression)) {
                return self::scalar($args[$i + 1]);
            }
        }

        return $count % 2 === 0 ? self::scalar($args[$count - 1]) : '#N/A';
    }

    /**
     * MROUND(number, multiple)：按指定倍数四舍五入（符号与数值一致）。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 舍入结果
     */
    private function fnMRound(array $args): float
    {
        $number = $this->toNumber($this->arg($args, 0));
        $multiple = $this->toNumber($this->arg($args, 1));
        if ($multiple === 0.0 || ($number < 0) !== ($multiple < 0)) {
            self::fail('#NUM!');
        }

        return $this->finFinite(round($number / $multiple) * $multiple);
    }

    /**
     * FLOOR.MATH / CEILING.MATH：按倍数向下/向上取整，支持负数模式。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $ceiling  true 为向上取整
     * @return float 取整结果
     */
    private function fnFloorMath(array $args, bool $ceiling): float
    {
        $number = $this->toNumber($this->arg($args, 0));
        $significance = $this->toNumber($this->arg($args, 1, 1));
        $mode = (int) $this->toNumber($this->arg($args, 2, 0));
        if ($significance === 0.0) {
            return 0.0;
        }
        $significance = abs($significance);
        $negativeMode = $number < 0 && $mode !== 0;
        if ($ceiling) {
            $result = ($negativeMode ? floor($number / $significance) : ceil($number / $significance)) * $significance;
        } else {
            $result = ($negativeMode ? ceil($number / $significance) : floor($number / $significance)) * $significance;
        }

        return $this->finFinite($result);
    }

    /**
     * FIXED / DOLLAR：千分位金额格式化文本。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @param  bool  $currency  true 加货币符号 $
     * @return string 格式化文本
     */
    private function fnFixed(array $args, bool $currency): string
    {
        $number = $this->toNumber($this->arg($args, 0));
        $decimals = (int) $this->toNumber($this->arg($args, 1, 2));
        $noCommas = $this->toBool($this->arg($args, 2, false));
        $decimals = max(0, min(30, $decimals));
        $formatted = number_format($number, $decimals, '.', $noCommas ? '' : ',');

        return $currency ? '$'.$formatted : $formatted;
    }

    /**
     * NUMBERVALUE(text, [decimal_sep], [group_sep])：本地化金额/数字文本转数值。
     *
     * @param  array<int,mixed>  $args  参数列表
     * @return float 数值
     */
    private function fnNumberValue(array $args): float
    {
        $text = trim($this->asText($this->arg($args, 0)));
        if ($text === '') {
            return 0.0;
        }
        $decimalSep = $this->asText($this->arg($args, 1, '.'));
        $groupSep = $this->asText($this->arg($args, 2, ','));
        $normalized = str_replace([$groupSep, "\xC2\xA0", ' '], '', $text);
        if ($decimalSep !== '.') {
            $normalized = str_replace($decimalSep, '.', $normalized);
        }
        if (preg_match('/^-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?$/', $normalized) !== 1) {
            self::fail('#VALUE!');
        }

        return $this->finFinite((float) $normalized);
    }
}
