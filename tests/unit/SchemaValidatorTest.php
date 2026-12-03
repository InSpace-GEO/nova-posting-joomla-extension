<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests;

use InSpace\Component\NovaPosting\Administrator\Core\Contract\SchemaValidator;
use PHPUnit\Framework\TestCase;

final class SchemaValidatorTest extends TestCase
{
    private SchemaValidator $validator;

    protected function setUp(): void
    {
        $this->validator = SchemaValidator::fromFile(__DIR__ . '/../../src/com_novaposting/administrator/contract.json');
    }

    private function delivery(array $overrides = []): \stdClass
    {
        $body = $overrides + [
            'id' => '34567890-3456-4456-8456-34567890abcd', 'site_id' => '23456789-2345-4345-8345-23456789abcd',
            'client_id' => '1', 'domain_id' => '1', 'url_id' => '1', 'url' => null, 'page_type_frontend' => null,
            'language' => null, 'content_item_id' => '9', 'content_item_version_id' => '10042', 'version_number' => 1,
            'source_sha256' => str_repeat('a', 64), 'configuration' => null, 'content' => ['title' => 'x', 'image_urls' => []],
        ];

        return json_decode(json_encode($body));
    }

    public function testValidDeliveryWithNullablesAndEmptyArray(): void
    {
        self::assertSame([], $this->validator->validate('Delivery', $this->delivery()));
    }

    public function testRejectsUnknownPropertyAndBadPatterns(): void
    {
        $errors = $this->validator->validate('Delivery', $this->delivery(['extra' => 1, 'source_sha256' => 'ABC', 'version_number' => 0]));

        self::assertContains('$: unexpected property extra', $errors);
        self::assertContains('$.source_sha256: does not match pattern', $errors);
        self::assertContains('$.version_number: below minimum', $errors);
    }

    public function testContentKeysAndValuesAreChecked(): void
    {
        $errors = $this->validator->validate('Delivery', $this->delivery(['content' => ['Bad-Key' => 'x', 'n' => 5]]));

        self::assertContains('$.content{Bad-Key}: does not match pattern', $errors);
        self::assertContains('$.content.n: must match exactly one schema in oneOf (matched 0)', $errors);
    }

    public function testConfigurationRefIsNullableButValidatedWhenPresent(): void
    {
        $errors = $this->validator->validate('Delivery', $this->delivery(['configuration' => ['id' => 'x']]));

        self::assertContains('$.configuration.id: must be a uuid', $errors);
        self::assertContains('$.configuration: missing required property name', $errors);
    }

    public function testDateTimeFormat(): void
    {
        self::assertTrue(SchemaValidator::isDateTime('2026-12-03T10:00:00.000Z'));
        self::assertTrue(SchemaValidator::isDateTime('2026-12-03T10:00:00+01:00'));
        self::assertFalse(SchemaValidator::isDateTime('2026-02-30T10:00:00Z'));
        self::assertFalse(SchemaValidator::isDateTime('2026-12-03 10:00:00'));
    }

    public function testUnknownKeywordFailsClosed(): void
    {
        $validator = new SchemaValidator(['X' => ['type' => 'string', 'contentEncoding' => 'base64']]);

        self::assertSame(['$: unsupported schema keyword contentEncoding'], $validator->validate('X', 'abc'));
    }

    public function testPatternWithTrailingNewlineDoesNotMatch(): void
    {
        self::assertFalse(SchemaValidator::matches('^[0-9a-f]{64}$', str_repeat('a', 64) . "\n"));
    }

    public function testItemCountBounds(): void
    {
        $validator = new SchemaValidator(['List' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 2]]);

        self::assertNotSame([], $validator->validate('List', []));
        self::assertSame([], $validator->validate('List', ['a']));
        self::assertSame([], $validator->validate('List', ['a', 'b']));
        self::assertNotSame([], $validator->validate('List', ['a', 'b', 'c']));
    }

    public function testATemplateWithoutFieldsIsRejected(): void
    {
        $template = json_decode('{"name":"Blog","page_type":"informative","enabled":true,"definition":{"version":3,"instructions":{"mode":"inherit","text":""},"fields":[],"groups":[]},"mapping":{"version":3}}');

        self::assertNotSame([], $this->validator->validate('PublishingTemplateInputV3', $template));
        $template->definition->fields = [json_decode('{"id":"f_title","label":"Title","purpose":"Article title","value_type":"text","required":true,"instructions":""}')];
        self::assertSame([], $this->validator->validate('PublishingTemplateInputV3', $template));
    }
}
