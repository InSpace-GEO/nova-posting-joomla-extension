<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla\Layout;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Turns a saved layout (its rules per destination) into the V3 template sent to posting-service and
 * the native side that is frozen with each synced revision: which destination each template field
 * writes to, which optional destinations new articles leave empty, and the example article's content
 * captured at sync time, so editing the example later does not silently change new articles.
 *
 * Rule per destination: {purpose, label (custom purposes), instructions, required}. A destination
 * without a rule keeps the example's content on new articles and is never written on updates.
 */
final class LayoutProjector
{
    public const PAGE_TYPES = ['informative' => 'Blog and knowledge articles', 'category' => 'Category pages', 'service' => 'Service pages'];
    private const MAX_INSTRUCTIONS = 1000;

    /**
     * @param array<string, mixed> $rules
     * @param array<string, array<string, mixed>> $destinations
     *
     * @return array<string, string> problems by destination key ('_layout' for the layout as a whole); empty when the rules can be saved
     */
    public static function problems(array $rules, array $destinations): array
    {
        $problems = [];
        $mapped = 0;

        foreach ($rules as $key => $rule) {
            $destination = $destinations[$key] ?? null;

            if ($destination === null) {
                $problems[$key] = \sprintf('"%s" is no longer available in this category; remove its rule.', $key);

                continue;
            }

            $purpose = (string) ($rule['purpose'] ?? '');

            if ($purpose === 'omit') {
                if (!$destination['optional']) {
                    $problems[$key] = \sprintf('"%s" is required and cannot be left empty.', $destination['label']);
                }

                continue;
            }

            if (!isset(Destinations::purposes($destination['value_type'])[$purpose])) {
                $problems[$key] = \sprintf('Choose a purpose that fits "%s".', $destination['label']);

                continue;
            }

            if ($purpose === 'custom' && trim((string) ($rule['label'] ?? '')) === '') {
                $problems[$key] = \sprintf('Name the custom purpose for "%s".', $destination['label']);
            }

            if (mb_strlen((string) ($rule['instructions'] ?? ''), 'UTF-8') > self::MAX_INSTRUCTIONS) {
                $problems[$key] = \sprintf('The instructions for "%s" are too long.', $destination['label']);
            }

            ++$mapped;
        }

        $titlePurpose = (string) ($rules[Destinations::TITLE]['purpose'] ?? '');

        if ($titlePurpose === '' || $titlePurpose === 'omit') {
            $problems[Destinations::TITLE] = 'Map the article title, so new articles never repeat the example\'s title.';
        }

        if ($mapped === 0) {
            $problems['_layout'] = 'Map at least one field.';
        }

        return $problems;
    }

    /**
     * @param array<string, mixed> $layout row with name, page_type, rules (array), instructions, revision
     * @param array<string, array<string, mixed>> $destinations
     * @param array<string, mixed> $example captured example (see capture())
     *
     * @return array{revision: int, template: array<string, mixed>, targets: array<string, string>, omissions: list<string>, example: array<string, mixed>, native: array<string, array<string, mixed>>}
     */
    public static function project(array $layout, array $destinations, array $example): array
    {
        $fields = $hints = $targets = $omissions = [];

        foreach ($destinations as $key => $destination) {
            $rule = $layout['rules'][$key] ?? null;

            if (!\is_array($rule)) {
                continue;
            }

            if ($rule['purpose'] === 'omit') {
                $omissions[] = $key;

                continue;
            }

            $id = self::fieldId($key);
            $purposes = Destinations::purposes($destination['value_type']);
            $field = [
                'id' => $id,
                'label' => $destination['label'],
                'purpose' => $rule['purpose'] === 'custom' ? mb_substr(trim((string) $rule['label']), 0, 2000, 'UTF-8') : $purposes[$rule['purpose']],
                'value_type' => $destination['value_type'],
                'required' => !$destination['optional'] || !empty($rule['required']),
                'instructions' => trim((string) ($rule['instructions'] ?? '')),
            ];

            if (isset($destination['max_length'])) {
                $field['constraints'] = ['max_length' => $destination['max_length']];
            }

            $fields[] = $field;
            $targets[$id] = $key;

            if ($rule['purpose'] !== 'custom') {
                $hints[] = ['field_id' => $id, 'source_fields' => [$rule['purpose']]];
            }
        }

        $instructions = trim((string) ($layout['instructions'] ?? ''));

        return [
            'revision' => (int) $layout['revision'],
            'template' => [
                'name' => trim((string) $layout['name']),
                'page_type' => (string) $layout['page_type'],
                'enabled' => true,
                'definition' => [
                    'version' => 3,
                    'instructions' => ['mode' => $instructions === '' ? 'inherit' : 'set', 'text' => $instructions],
                    'fields' => $fields,
                    'groups' => [],
                ],
                'mapping' => ['version' => 3, 'source_hints' => $hints],
            ],
            'targets' => $targets,
            'omissions' => $omissions,
            'example' => $example,
            // What the writer needs per destination, frozen with the revision.
            'native' => array_map(
                static fn (array $d): array => ['value_type' => $d['value_type'], 'field_name' => $d['field_name']],
                array_intersect_key($destinations, $example['values'] + array_flip($omissions) + array_flip(array_values($targets)))
            ),
        ];
    }

    /** A stable template field id per destination (posting-service requires ^[a-z][a-z0-9_]*$). */
    public static function fieldId(string $key): string
    {
        return 'f_' . substr(hash('sha256', $key), 0, 40);
    }

    /**
     * The example article's current content for every destination, captured when a layout is synced.
     *
     * @param array<string, array<string, mixed>> $destinations
     *
     * @return array{article_id: int, catid: int, values: array<string, string>}|null null when the example is gone
     */
    public static function capture(DatabaseInterface $db, int $articleId, array $destinations): ?array
    {
        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'catid', 'title', 'introtext', 'fulltext', 'metadesc', 'attribs', 'created_by_alias']))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')
            ->where($db->quoteName('state') . ' IN (0, 1)')
            ->bind(':id', $articleId, ParameterType::INTEGER);
        $article = $db->setQuery($query)->loadAssoc();

        if (!\is_array($article)) {
            return null;
        }

        $attribs = json_decode((string) $article['attribs'], true) ?: [];
        $text = (string) $article['introtext'];

        if (trim((string) $article['fulltext']) !== '') {
            $text .= '<hr id="system-readmore">' . $article['fulltext'];
        }

        $values = [
            Destinations::TITLE => (string) $article['title'],
            Destinations::TEXT => $text,
            Destinations::METADESC => (string) $article['metadesc'],
            Destinations::PAGE_TITLE => (string) ($attribs['article_page_title'] ?? ''),
            Destinations::AUTHOR_ALIAS => (string) $article['created_by_alias'],
        ];
        $fieldIds = [];

        foreach ($destinations as $key => $destination) {
            if ($destination['field_id'] !== null) {
                $fieldIds[(int) $destination['field_id']] = $key;
                $values[$key] = '';
            }
        }

        if ($fieldIds !== []) {
            $itemId = (string) $articleId;
            $query = $db->createQuery()
                ->select($db->quoteName(['field_id', 'value']))
                ->from($db->quoteName('#__fields_values'))
                ->whereIn($db->quoteName('field_id'), array_keys($fieldIds))
                ->where($db->quoteName('item_id') . ' = :item')
                ->bind(':item', $itemId);

            foreach ($db->setQuery($query)->loadAssocList() as $row) {
                $values[$fieldIds[(int) $row['field_id']]] = (string) $row['value'];
            }
        }

        return ['article_id' => (int) $article['id'], 'catid' => (int) $article['catid'], 'values' => array_intersect_key($values, $destinations)];
    }
}
