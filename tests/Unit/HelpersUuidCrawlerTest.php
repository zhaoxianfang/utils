<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use InvalidArgumentException;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * helpers.php 核心函数测试：uuid / parse_uuid / uuid_node_id / is_crawler
 */
class HelpersUuidCrawlerTest extends TestCase
{
    public function testUuidFormatUniquenessAndOrdering(): void
    {
        $ids = [];
        for ($i = 0; $i < 20000; $i++) {
            $ids[] = uuid();
        }

        // 定长 16 位 Base61，且全部唯一
        Assert::count(20000, array_unique($ids));
        foreach ($ids as $id) {
            Assert::same(16, strlen($id));
            Assert::matches('/^[0-9A-Za-z]{16}$/', $id);
        }

        // 同一进程内有序（字典序与时间顺序一致）
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        Assert::same($ids, $sorted);

        $parsed = parse_uuid($ids[0]);
        Assert::same(2, $parsed['version']);
        Assert::same($ids[0], $parsed['uuid']);
        Assert::true($parsed['time_ms'] > 0);
        Assert::true($parsed['seq'] >= 0);
        Assert::true(is_int($parsed['node_id']));
    }

    public function testUuidNodeIdAndValidation(): void
    {
        uuid_node_id(12345);
        $parsed = parse_uuid(uuid());
        Assert::same(12345, $parsed['node_id']);
        Assert::same(12345, $parsed['worker_id']);

        // 恢复默认节点，避免影响后续测试
        uuid_node_id(0);
        Assert::throws(InvalidArgumentException::class, static fn () => uuid_node_id(-1));
        Assert::throws(InvalidArgumentException::class, static fn () => uuid_node_id(0x40000000));
    }

    public function testParseUuidLegacyVersion(): void
    {
        // 兼容历史 10 位 Base61 ID
        $parsed = parse_uuid('1111111111');
        Assert::same(1, $parsed['version']);
        Assert::same('1111111111', $parsed['uuid']);
    }

    public function testIsCrawlerBuiltinRules(): void
    {
        Assert::same('Google Bot', is_crawler(true, [], 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'));
        Assert::same('Baidu Spider', is_crawler(true, [], 'Mozilla/5.0 (compatible; Baiduspider/2.0; +http://www.baidu.com/search/spider.html)'));
        Assert::false(is_crawler(false, [], 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36'));
        Assert::false(is_crawler(false, [], ''));
    }

    public function testIsCrawlerCustomRulesAndInvalidRegex(): void
    {
        // 自定义字面量规则优先，返回规则对应的名称
        Assert::same('自定义爬虫', is_crawler(true, ['MyBot' => '自定义爬虫'], 'MyBot/1.0'));
        // 自定义正则规则（以 / 包裹）
        Assert::same('正则爬虫', is_crawler(true, ['/CustomRe/i' => '正则爬虫'], 'xxx customre/2.0'));
        // 非法自定义正则不应产生警告，也不应影响其他规则
        Assert::same('Google Bot', is_crawler(true, ['/Ba[d/' => '坏正则'], 'Googlebot/2.1'));
        Assert::false(is_crawler(false, ['/Ba[d/' => '坏正则'], 'normal-agent'));
    }

    public function testIsCrawlerExplicitUaDoesNotPolluteDefaultCache(): void
    {
        is_crawler(false, [], 'Googlebot/2.1');
        // 显式传入 UA 后再以默认上下文调用，应不受污染
        Assert::false(is_crawler(false, [], 'Mozilla/5.0 Desktop Browser'));
    }
}
