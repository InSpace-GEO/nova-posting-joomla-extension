<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests;

use InSpace\Component\NovaPosting\Administrator\Core\Contract\SchemaValidator;
use InSpace\Component\NovaPosting\Administrator\Joomla\ArticlePublication;
use PHPUnit\Framework\TestCase;

final class ArticlePublicationTest extends TestCase
{
    private const AT = '2026-12-04T14:15:13.000Z';

    /** @param array<string, mixed> $report */
    private static function assertContractValid(array $report): void
    {
        $validator = SchemaValidator::fromFile(__DIR__ . '/../../src/com_novaposting/administrator/contract.json');
        self::assertSame([], $validator->validate('ConnectorPublication', json_decode((string) json_encode($report))));
    }

    public function testAPathDeliveryUrlBecomesAnAbsoluteIntendedUrlOnTheSitesOrigin(): void
    {
        // NOVA sends url.url as stored, a bare path; echoing it raw made the whole report invalid.
        $report = ArticlePublication::report('https://www.example.be/blog/artikels/my-page', 1, 19, '/my-page', 'nl-BE', self::AT);

        self::assertSame('https://www.example.be/my-page', $report['intended_url']);
        self::assertSame('https://www.example.be/blog/artikels/my-page', $report['url']);
        self::assertSame('final', $report['url_status']);
        self::assertSame(['system' => 'joomla', 'type' => 'article', 'id' => '19'], $report['native']);
        self::assertContractValid($report);
    }

    public function testAnAbsoluteDeliveryUrlIsEchoedAsIs(): void
    {
        $report = ArticlePublication::report('https://site.example/blog/x', 1, 1, 'https://site.example/x', 'en-GB', self::AT);

        self::assertSame('https://site.example/x', $report['intended_url']);
        self::assertContractValid($report);
    }

    public function testAnUnusableDeliveryUrlIsLeftOutAndTheReportStaysValid(): void
    {
        foreach ([null, '', 'my-page', '//evil.example/x', 'ftp://site.example/x'] as $deliveryUrl) {
            $report = ArticlePublication::report('https://site.example/blog/x', 1, 1, $deliveryUrl, 'en-GB', self::AT);

            self::assertArrayNotHasKey('intended_url', $report, var_export($deliveryUrl, true));
            self::assertContractValid($report);
        }
    }

    public function testAnUnpublishedArticleIsProvisional(): void
    {
        $report = ArticlePublication::report('https://site.example/blog/x', 0, 1, '/x', null, self::AT);

        self::assertSame(['provisional', 'unpublished'], [$report['url_status'], $report['cms_status']]);
        self::assertArrayNotHasKey('language', $report);
        self::assertContractValid($report);
    }

    public function testAUrlOnlyAQueryStringIdentifiesIsNotReported(): void
    {
        self::assertNull(ArticlePublication::report('https://site.example/index.php?option=com_content&view=article&id=1', 1, 1, '/x', null, self::AT));
        self::assertNull(ArticlePublication::report('https://site.example/component/content/article/x?catid=2&Itemid=101', 1, 1, '/x', null, self::AT));
        self::assertNull(ArticlePublication::report('/blog/x', 1, 1, '/x', null, self::AT));
    }
}
