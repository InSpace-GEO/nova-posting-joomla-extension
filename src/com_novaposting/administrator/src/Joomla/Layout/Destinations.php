<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla\Layout;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * The native destinations a V3 layout can map for articles in one category: the article's own
 * fields, and the published, public custom fields of a supported type that apply to that category.
 *
 * Custom fields are limited to public access, so every visitor sees what NOVA writes, the same as the
 * article itself.
 */
final class Destinations
{
    public const TITLE = 'article.title';
    public const TEXT = 'article.text';
    public const METADESC = 'article.metadesc';
    public const PAGE_TITLE = 'article.page_title';
    public const AUTHOR_ALIAS = 'article.author_alias';

    /** Joomla custom field type => V3 value type. */
    private const FIELD_TYPES = ['text' => 'text', 'textarea' => 'text', 'editor' => 'rich_text', 'url' => 'url'];

    /** Purposes NOVA knows as source fields, per value type; 'custom' lets the admin describe one. */
    private const PURPOSES = [
        'text' => ['h1' => 'Page heading', 'title' => 'SEO title', 'meta_description' => 'Meta description', 'image_alt' => 'Image description', 'custom' => 'Custom content'],
        'rich_text' => ['content' => 'Complete article body', 'top_content' => 'Introduction', 'bottom_content' => 'Body after the introduction', 'custom' => 'Custom content'],
        'url' => ['custom' => 'Custom link'],
    ];

    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    /**
     * @return array<string, array{key: string, label: string, value_type: string, optional: bool, field_id: int|null, field_name: string|null}>
     */
    public function forCategory(int $catid): array
    {
        $list = [
            self::TITLE => ['key' => self::TITLE, 'label' => 'Title', 'value_type' => 'text', 'optional' => false, 'field_id' => null, 'field_name' => null],
            self::TEXT => ['key' => self::TEXT, 'label' => 'Article text', 'value_type' => 'rich_text', 'optional' => true, 'field_id' => null, 'field_name' => null],
            self::METADESC => ['key' => self::METADESC, 'label' => 'Meta description', 'value_type' => 'text', 'optional' => true, 'field_id' => null, 'field_name' => null],
            self::PAGE_TITLE => ['key' => self::PAGE_TITLE, 'label' => 'Browser page title', 'value_type' => 'text', 'optional' => true, 'field_id' => null, 'field_name' => null],
            self::AUTHOR_ALIAS => ['key' => self::AUTHOR_ALIAS, 'label' => 'Author alias', 'value_type' => 'text', 'optional' => true, 'field_id' => null, 'field_name' => null],
        ];

        foreach ($this->customFields($catid) as $field) {
            $key = 'field.' . (int) $field['id'];
            $params = json_decode((string) $field['fieldparams'], true) ?: [];
            $list[$key] = [
                'key' => $key,
                'label' => mb_substr((string) $field['title'], 0, 200, 'UTF-8'),
                'value_type' => self::FIELD_TYPES[$field['type']],
                'optional' => (int) $field['required'] !== 1,
                'field_id' => (int) $field['id'],
                'field_name' => (string) $field['name'],
            ] + (isset($params['maxlength']) && (int) $params['maxlength'] > 0 ? ['max_length' => (int) $params['maxlength']] : []);
        }

        return $list;
    }

    /** @return array<string, string> purpose => label offered for a value type */
    public static function purposes(string $valueType): array
    {
        return self::PURPOSES[$valueType] ?? [];
    }

    /** @return list<array<string, mixed>> */
    private function customFields(int $catid): array
    {
        $types = array_keys(self::FIELD_TYPES);
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['f.id', 'f.name', 'f.title', 'f.type', 'f.required', 'f.fieldparams', 'f.params']))
            ->from($this->db->quoteName('#__fields', 'f'))
            ->where($this->db->quoteName('f.context') . " = 'com_content.article'")
            ->where($this->db->quoteName('f.state') . ' = 1')
            ->where($this->db->quoteName('f.access') . ' = 1')
            ->whereIn($this->db->quoteName('f.type'), $types, ParameterType::STRING)
            ->where('(NOT EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__fields_categories', 'c0')
                . ' WHERE ' . $this->db->quoteName('c0.field_id') . ' = ' . $this->db->quoteName('f.id') . ')'
                . ' OR EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__fields_categories', 'c1')
                . ' WHERE ' . $this->db->quoteName('c1.field_id') . ' = ' . $this->db->quoteName('f.id')
                . ' AND ' . $this->db->quoteName('c1.category_id') . ' = :catid))')
            ->bind(':catid', $catid, ParameterType::INTEGER)
            ->order($this->db->quoteName(['f.ordering', 'f.id']));
        $rows = $this->db->setQuery($query)->loadAssocList();

        return array_values(array_filter($rows, static function (array $row): bool {
            // Fields kept for subforms only never appear on the article itself.
            $params = json_decode((string) $row['params'], true) ?: [];

            return empty($params['only_use_in_subform']);
        }));
    }
}
