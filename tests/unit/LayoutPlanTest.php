<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests;

use InSpace\Component\NovaPosting\Administrator\Core\Delivery\Snapshot;
use InSpace\Component\NovaPosting\Administrator\Core\Layout\LayoutPlan;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\ConfirmedFailure;
use PHPUnit\Framework\TestCase;

final class LayoutPlanTest extends TestCase
{
    private const TEMPLATE_ID = '11111111-2345-4345-8345-23456789abcd';

    /** @return array<string, mixed> */
    private function authority(): array
    {
        return [
            'template' => [
                'name' => 'Blog', 'page_type' => 'informative', 'enabled' => true,
                'definition' => ['version' => 3, 'instructions' => ['mode' => 'inherit', 'text' => ''], 'groups' => [], 'fields' => [
                    ['id' => 'f_title', 'label' => 'Title', 'purpose' => 'Page heading', 'value_type' => 'text', 'required' => true, 'instructions' => ''],
                    ['id' => 'f_cta', 'label' => 'CTA', 'purpose' => 'Call to action', 'value_type' => 'text', 'required' => false, 'instructions' => '', 'constraints' => ['max_length' => 10]],
                    ['id' => 'f_link', 'label' => 'Link', 'purpose' => 'Booking', 'value_type' => 'url', 'required' => false, 'instructions' => ''],
                    ['id' => 'f_mail', 'label' => 'Mail', 'purpose' => 'Contact', 'value_type' => 'email', 'required' => false, 'instructions' => ''],
                ]],
                'mapping' => ['version' => 3, 'source_hints' => []],
            ],
            'targets' => ['f_title' => 'article.title', 'f_cta' => 'field.1', 'f_link' => 'field.2', 'f_mail' => 'field.3'],
            'omissions' => ['field.4'],
            'example' => ['article_id' => 7, 'catid' => 2, 'values' => ['article.title' => 'Example']],
            'native' => [],
            'layout_id' => 3,
        ];
    }

    /** @param array<string, string> $content */
    private function snapshot(array $content, ?array $configuration = null): Snapshot
    {
        $fields = array_map(
            static fn (array $f): array => array_intersect_key($f, array_flip(['id', 'label', 'value_type', 'required', 'constraints'])),
            $this->authority()['template']['definition']['fields']
        );
        $configuration ??= ['id' => self::TEMPLATE_ID, 'name' => 'Blog', 'page_type' => 'informative', 'revision' => 2, 'fields' => $fields, 'groups' => []];

        return new Snapshot(
            '34567890-3456-4456-8456-34567890abcd', '23456789-2345-4345-8345-23456789abcd', '1001', null, null, 'en-GB',
            '10042', 1, str_repeat('a', 64), null, json_decode((string) json_encode($configuration)), $content, '"etag"'
        );
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (ConfirmedFailure $failure) {
            return explode(':', $failure->reason)[0];
        }

        self::fail('expected a refusal');
    }

    public function testAMatchingDeliveryResolvesToItsDestinations(): void
    {
        $plan = LayoutPlan::resolve($this->authority(), $this->snapshot(['f_title' => 'Post', 'f_link' => 'https://example.test/x']));

        self::assertSame(['article.title' => 'Post', 'field.2' => 'https://example.test/x'], $plan['values']);
        self::assertSame(['field.4'], $plan['omissions']);
        self::assertSame(2, $plan['example']['catid']);
    }

    public function testATemplateRevisionNeverSyncedHereIsRefused(): void
    {
        self::assertSame('template_revision_unknown', $this->refusal(fn () => LayoutPlan::resolve(null, $this->snapshot(['f_title' => 'x']))));
    }

    public function testADescriptorThatDiffersFromTheFrozenTemplateIsRefused(): void
    {
        $authority = $this->authority();
        $authority['template']['definition']['fields'][0]['label'] = 'Heading';

        self::assertSame('template_drift', $this->refusal(fn () => LayoutPlan::resolve($authority, $this->snapshot(['f_title' => 'x']))));
    }

    public function testAnUnknownContentKeyIsRefused(): void
    {
        self::assertSame('template_drift', $this->refusal(fn () => LayoutPlan::resolve($this->authority(), $this->snapshot(['f_title' => 'x', 'f_other' => 'y']))));
    }

    public function testAMissingRequiredValueIsRefused(): void
    {
        self::assertSame('required_value_missing', $this->refusal(fn () => LayoutPlan::resolve($this->authority(), $this->snapshot(['f_cta' => 'x']))));
    }

    public function testValuesAreCheckedByTypeAndLength(): void
    {
        self::assertSame('invalid_value', $this->refusal(fn () => LayoutPlan::resolve($this->authority(), $this->snapshot(['f_title' => 'x', 'f_link' => 'javascript:alert(1)']))));
        self::assertSame('invalid_value', $this->refusal(fn () => LayoutPlan::resolve($this->authority(), $this->snapshot(['f_title' => 'x', 'f_mail' => 'not-an-address']))));
        self::assertSame('invalid_value', $this->refusal(fn () => LayoutPlan::resolve($this->authority(), $this->snapshot(['f_title' => 'x', 'f_cta' => 'eleven chars']))));
    }

    public function testAV1TemplateIsRefused(): void
    {
        $authority = $this->authority();
        $authority['template']['definition']['version'] = 1;

        self::assertSame('template_version_unsupported', $this->refusal(fn () => LayoutPlan::resolve($authority, $this->snapshot(['f_title' => 'x']))));
    }
}
