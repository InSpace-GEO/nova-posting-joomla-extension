<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests;

use InSpace\Component\NovaPosting\Administrator\Core\Contract\SchemaValidator;
use InSpace\Component\NovaPosting\Administrator\Core\Event\EventBuilder;
use PHPUnit\Framework\TestCase;

final class EventBuilderTest extends TestCase
{
    private function builder(): EventBuilder
    {
        return new EventBuilder(SchemaValidator::fromFile(__DIR__ . '/../../src/com_novaposting/administrator/contract.json'));
    }

    private function identity(): array
    {
        return [
            'site_id' => '23456789-2345-4345-8345-23456789abcd', 'delivery_id' => '34567890-3456-4456-8456-34567890abcd',
            'content_item_version_id' => '10042', 'version_number' => 1, 'source_sha256' => str_repeat('a', 64),
            'attempt_id' => 'a0000000-0000-4000-8000-000000000001', 'delivery_etag' => '"' . str_repeat('b', 64) . '"',
        ];
    }

    public function testAnInvalidUrlReportIsDroppedButTheEventKept(): void
    {
        $built = $this->builder()->build(EventBuilder::SUCCEEDED, $this->identity(), [
            'published_at' => '2026-12-03T12:00:05.000Z', 'publication_ref' => 'simpleblog_post:12',
            'publication' => ['url' => '/relative/path', 'url_status' => 'final'],
        ]);
        $event = json_decode($built['body'], true);

        self::assertArrayNotHasKey('publication', $event);
        self::assertSame('simpleblog_post:12', $event['publication_ref']);
    }

    public function testFailureReasonIsSingleLineAndBounded(): void
    {
        $built = $this->builder()->build(EventBuilder::FAILED, $this->identity(), ['reason' => "category_not_found:\n  " . str_repeat('x', 2000)]);
        $event = json_decode($built['body'], true);

        self::assertStringStartsWith('category_not_found: xxx', $event['reason']);
        self::assertSame(1024, mb_strlen($event['reason']));
        self::assertArrayNotHasKey('published_at', $event);
    }

    public function testReceiptCarriesOnlyIdentity(): void
    {
        $built = $this->builder()->build(EventBuilder::RECEIVED, $this->identity(), ['reason' => 'ignored']);

        self::assertSame(['event_id', 'kind', 'site_id', 'delivery_id', 'content_item_version_id', 'version_number', 'source_sha256', 'attempt_id', 'delivery_etag'], array_keys(json_decode($built['body'], true)));
    }
}
