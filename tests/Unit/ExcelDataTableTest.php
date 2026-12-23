<?php

/**
 * Excel 复杂表格数据识别、清洗、筛选、排序、聚合、透视、关联与比对测试。
 */

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use InvalidArgumentException;
use zxf\Utils\Office\Excel\DataTable;
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Structured;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

final class ExcelDataTableTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/zxf_datatable_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    private function sample(): array
    {
        return [
            ['订单号', '客户', '地区', '金额', '数量', '下单日期', '邮箱'],
            ['O001', '甲公司', '华东', 1200, 2, '2026-01-05', 'a@example.com'],
            ['O002', '乙公司', '华南', 800, 1, '2026-01-08', 'b@example.com'],
            ['O003', '甲公司', '华东', 1500, 3, '2026-02-11', 'a@example.com'],
            ['O004', '丙公司', '华北', 300, 1, '2026-02-15', 'c@example.com'],
        ];
    }

    public function testHeaderDetectionAndTypeInference(): void
    {
        $rows = [
            ['2026 年度销售明细'],
            ['订单号', '客户', '金额', '下单日期', '邮箱', '身份证号'],
            ['O001', '甲公司', 1200, '2026-01-05', 'a@example.com', '110101199001011234'],
            ['O002', '乙公司', 800.5, '2026-01-08', 'b@example.com', '11010119900101123X'],
        ];
        $info = DataTable::detectHeader($rows);
        Assert::same(1, $info['row']);
        Assert::same('订单号', $info['headers'][0]);
        Assert::true($info['confidence'] > 0.5);

        $analysis = DataTable::analyze($rows, ['clean' => true]);
        Assert::same(1, $analysis['header_row']);
        Assert::same(2, $analysis['row_count']);
        Assert::same('email', $analysis['types']['邮箱']['type']);
        Assert::same('idcard', $analysis['types']['身份证号']['type']);
        Assert::same('date', $analysis['types']['下单日期']['type']);
        Assert::equals(2000.5, $analysis['stats']['金额']['sum']);
        Assert::same(2, $analysis['stats']['客户']['unique']);
    }

    public function testMergedHeaderAndExplicitHeader(): void
    {
        $rows = [
            ['分组', '2026 年', '2026 年'],
            ['客户', '收入', '成本'],
            ['甲公司', 100, 60],
        ];
        $info = DataTable::detectHeader($rows, ['header' => 1]);
        Assert::same(1, $info['row']);
        Assert::same(['客户', '收入', '成本'], $info['headers']);

        $explicit = DataTable::analyze($rows, ['header' => 1]);
        Assert::same('甲公司', $explicit['rows'][0]['客户']);
    }

    public function testCleanTrimDedupeAndWidth(): void
    {
        $rows = [
            [' 姓名 ', ' 电话 ', '备注'],
            [' 张三 ', '13800138000', 'ＡＢＣ'],
            ['', '', ''],
            ['张三', '13800138000', 'ＡＢＣ'],
            ['　李四　', '13900139000', ''],
        ];
        $clean = DataTable::clean($rows, [
            'trim' => true,
            'normalize_width' => true,
            'dedupe' => true,
            'skip_empty_rows' => true,
        ]);
        Assert::count(3, $clean);
        Assert::same('姓名', $clean[0][0]);
        Assert::same('张三', $clean[1][0]);
        Assert::same('ABC', $clean[1][2]);
        Assert::same('李四', $clean[2][0]);
    }

    public function testFilterAndSort(): void
    {
        $parsed = DataTable::parseTable($this->sample());
        $filtered = DataTable::filter($parsed['data'], [
            ['column' => '金额', 'op' => 'gte', 'value' => 800],
            ['column' => '客户', 'op' => 'eq', 'value' => '甲公司'],
        ]);
        Assert::count(2, $filtered);
        Assert::same('O001', $filtered[0]['订单号']);

        $regex = DataTable::filter($parsed['data'], [['column' => '邮箱', 'op' => 'regex', 'value' => '/^a@/']]);
        Assert::count(2, $regex);

        $or = DataTable::filter($parsed['data'], [
            ['column' => '地区', 'op' => 'eq', 'value' => '华北'],
            ['column' => '金额', 'op' => 'gt', 'value' => 1400],
        ], 'or');
        Assert::count(2, $or);

        $sorted = DataTable::sort($parsed['data'], ['金额' => 'desc', '订单号' => 'asc']);
        Assert::same('O003', $sorted[0]['订单号']);
        Assert::same('O004', $sorted[3]['订单号']);

        Assert::throws(InvalidArgumentException::class, static function () use ($parsed): void {
            DataTable::filter($parsed['data'], [['column' => '金额', 'op' => 'bad_op']]);
        });
        Assert::throws(InvalidArgumentException::class, static function () use ($parsed): void {
            DataTable::filter($parsed['data'], [['column' => '金额', 'op' => 'regex', 'value' => '/'.str_repeat('a+', 300).'/']]);
        });
    }

    public function testGroupByPivotAndUnpivot(): void
    {
        $grouped = DataTable::groupBy($this->sample(), ['客户'], [
            '总金额' => ['column' => '金额', 'func' => 'sum'],
            '订单数' => ['column' => '订单号', 'func' => 'count'],
            '平均金额' => ['column' => '金额', 'func' => 'avg'],
            '最大金额' => ['column' => '金额', 'func' => 'max'],
        ]);
        Assert::same(['客户', '总金额', '订单数', '平均金额', '最大金额'], $grouped[0]);
        Assert::same('甲公司', $grouped[1][0]);
        Assert::equals(2700.0, $grouped[1][1]);
        Assert::same(2, $grouped[1][2]);
        Assert::count(4, $grouped);

        $pivot = DataTable::pivot($this->sample(), '客户', '地区', '金额', 'sum');
        Assert::same(['客户', '华东', '华南', '华北'], $pivot[0]);
        Assert::equals(2700.0, $pivot[1][1]);

        $unpivot = DataTable::unpivot([['客户', '华东', '华南'], ['甲公司', 100, 200]], ['客户']);
        Assert::same(['客户', '字段', '值'], $unpivot[0]);
        Assert::count(2, array_slice($unpivot, 1));
        Assert::same('华东', $unpivot[1][1]);
        Assert::same(100, $unpivot[1][2]);
    }

    public function testMergeAndCompare(): void
    {
        $left = [
            ['id', 'name', 'amount'],
            [1, '甲', 100],
            [2, '乙', 200],
            [3, '丙', 300],
        ];
        $right = [
            ['user_id', 'dept', 'amount'],
            [2, '技术部', 250],
            [3, '财务部', 300],
            [4, '市场部', 400],
        ];
        $inner = DataTable::merge($left, $right, ['keys' => ['id' => 'user_id'], 'type' => 'inner']);
        Assert::count(3, $inner);
        Assert::same(['id', 'name', 'amount', 'user_id', '右_dept', '右_amount'], $inner[0]);

        $full = DataTable::merge($left, $right, ['keys' => ['id' => 'user_id'], 'type' => 'full']);
        Assert::count(5, $full);

        $diff = DataTable::compare($left, $right, ['keys' => ['id' => 'user_id'], 'ignore' => ['dept']]);
        Assert::same(1, $diff['summary']['added']);
        Assert::same(1, $diff['summary']['removed']);
        Assert::same(1, $diff['summary']['changed']);
        Assert::same(1, $diff['summary']['unchanged']);
        Assert::equals(200.0, $diff['changed'][0]['diff']['amount']['old']);
        Assert::equals(250.0, $diff['changed'][0]['diff']['amount']['new']);
    }

    public function testTransposeSplitStructuredAndCsv(): void
    {
        $transposed = DataTable::transpose([['A', 'B'], [1, 2], [3, 4]]);
        Assert::same([['A', 1, 3], ['B', 2, 4]], $transposed);

        $split = DataTable::split($this->sample(), ['group_by' => '地区']);
        Assert::count(3, $split);
        Assert::count(3, $split['华东']);
        Assert::same(['订单号', '客户', '地区', '金额', '数量', '下单日期', '邮箱'], $split['华东'][0]);

        $chunked = DataTable::split($this->sample(), ['chunk_size' => 2]);
        Assert::count(2, $chunked);
        Assert::count(3, $chunked['part_1']);

        $structured = DataTable::toStructured($this->sample(), ['columns' => [1 => 'order_no', 2 => 'customer', 4 => 'amount']]);
        Assert::same('O001', $structured['sheet1']['rows']['row_2']['order_no']);
        Assert::equals(1200.0, $structured['sheet1']['rows']['row_2']['amount']);
        Assert::same('华东', $structured['sheet1']['rows']['row_2']['C2']);
        Assert::count(5, DataTable::fromStructured($structured));

        $csv = DataTable::toCsv([['名称', '公式'], ['测试', '=1+1']], ['bom' => true]);
        Assert::true(str_starts_with($csv, "\xEF\xBB\xBF"));
        Assert::true(str_contains($csv, "'=1+1"));
        Assert::same(';', DataTable::detectDelimiter("a;b;c\n1;2;3\n4;5;6"));
        Assert::same(',', DataTable::detectDelimiter("a,b,c\n\"1,2\",3,4\n5,6,7"));
    }

    public function testEmptyAndMalformedInputHardening(): void
    {
        Assert::same([], DataTable::pivot([], 'a', 'b', 'c'));
        Assert::same([], DataTable::unpivot([], ['a']));
        Assert::same([], DataTable::merge([], [], ['keys' => ['a' => 'a']]));
        Assert::same([], DataTable::groupBy([], ['a'], ['c' => ['column' => 'a', 'func' => 'count']]));
        $diff = DataTable::compare([], [], ['keys' => ['a' => 'a']]);
        Assert::same(0, $diff['summary']['added']);

        // 严格错误处理器下非法正则不产生 PHP Warning
        set_error_handler(static function (int $no, string $str): never {
            throw new \ErrorException($str, 0, $no);
        });
        try {
            Assert::throws(InvalidArgumentException::class, static function (): void {
                DataTable::filter([['a' => 'x']], [['column' => 'a', 'op' => 'regex', 'value' => '/[/']]);
            });
        } finally {
            restore_error_handler();
        }

        // 超长数字字符串不因浮点比较丢失精度
        $big = '62220212345678901234';
        $rows = [['id' => $big, 'amount' => 10]];
        Assert::count(1, DataTable::filter($rows, [['column' => 'id', 'op' => 'eq', 'value' => $big]]));
        Assert::same($big, DataTable::sort($rows, ['id' => 'asc'])[0]['id']);
        Assert::same('bigint', DataTable::inferTypes($rows)['id']['type']);
    }

    public function testFromFileAndGuards(): void
    {
        $path = $this->tmpDir.'/sales.csv';
        file_put_contents($path, DataTable::toCsv($this->sample()));
        $info = Excel::dataTable($path, ['clean' => true]);
        Assert::same(4, $info['row_count']);
        Assert::same('订单号', $info['headers'][0]);
        Assert::same('O001', $info['rows'][0]['订单号']);
        Assert::same('sheet1', array_key_first(Structured::fromFile($path)));

        // 超大表内存守卫
        Assert::throws(InvalidArgumentException::class, static function (): void {
            DataTable::clean(array_fill(0, DataTable::MAX_ROWS + 1, ['x']));
        });
    }
}
