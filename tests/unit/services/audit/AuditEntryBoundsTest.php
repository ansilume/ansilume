<?php

declare(strict_types=1);

namespace app\tests\unit\services\audit;

use app\services\audit\AuditEntryBounds;
use PHPUnit\Framework\TestCase;

/**
 * regression (AD campaign AUDIT-UA-LEN, AUDIT-USERNAME-LEN): every field of
 * an audit entry that a request controls stays within what audit_log stores,
 * so that the database target never drops the entry.
 */
final class AuditEntryBoundsTest extends TestCase
{
    public function testAShortContextIsItsJson(): void
    {
        $this->assertSame('{"username":"jürgen"}', AuditEntryBounds::metadata(['username' => 'jürgen']));
        $this->assertNull(AuditEntryBounds::metadata([]));
    }

    public function testRegressionAContextOverTheColumnHasItsStringsCut(): void
    {
        $json = AuditEntryBounds::metadata(['username' => 'admin' . str_repeat(' ', 66000), 'reason' => 'User bind failed (invalid credentials).']);

        $this->assertNotNull($json);
        $this->assertLessThanOrEqual(AuditEntryBounds::MAX_METADATA_BYTES, strlen($json));
        $decoded = json_decode($json, true);
        $this->assertSame('admin' . str_repeat(' ', AuditEntryBounds::MAX_CONTEXT_STRING - 5), $decoded['username']);
        $this->assertSame('User bind failed (invalid credentials).', $decoded['reason']);
        $this->assertTrue($decoded[AuditEntryBounds::TRUNCATED]);
    }

    public function testMultiByteCharactersCountByTheirBytes(): void
    {
        // 30000 characters of three bytes each: 90000 bytes, past the TEXT column.
        $json = AuditEntryBounds::metadata(['name' => str_repeat('€', 30000)]);

        $this->assertNotNull($json);
        $this->assertLessThanOrEqual(AuditEntryBounds::MAX_METADATA_BYTES, strlen($json));
        $this->assertSame(AuditEntryBounds::MAX_CONTEXT_STRING, mb_strlen((string)json_decode($json, true)['name']));
    }

    public function testAContextTooLongEvenWithItsStringsCutKeepsANote(): void
    {
        $json = AuditEntryBounds::metadata(['ids' => range(1, 20000)]);

        $this->assertSame([AuditEntryBounds::TRUNCATED => true, AuditEntryBounds::DROPPED => AuditEntryBounds::METADATA_DROPPED], json_decode((string)$json, true));
    }

    public function testNestedStringsAreCutToo(): void
    {
        $json = AuditEntryBounds::metadata(['changes' => ['email' => ['from' => str_repeat('a', 70000), 'to' => 'b']]]);

        $this->assertSame(AuditEntryBounds::MAX_CONTEXT_STRING, strlen((string)json_decode((string)$json, true)['changes']['email']['from']));
    }

    public function testRegressionBytesThatAreNoUtf8DoNotLoseTheContext(): void
    {
        $this->assertSame('{"username":"ad' . "\u{FFFD}" . 'min"}', AuditEntryBounds::metadata(['username' => "ad\xFFmin"]));
    }

    public function testRegressionATextIsCutToItsColumnAndMadeUtf8(): void
    {
        $this->assertSame(str_repeat('B', 512), AuditEntryBounds::text(str_repeat('B', 600), AuditEntryBounds::MAX_USER_AGENT));
        $this->assertSame(512, mb_strlen((string)AuditEntryBounds::text(str_repeat('ü', 600), AuditEntryBounds::MAX_USER_AGENT)), 'Characters, as the rule counts them.');
        $this->assertSame('Mozilla?', AuditEntryBounds::text("Mozilla\xC3", 512));
        $this->assertNull(AuditEntryBounds::text(null, 512));
    }
}
