<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Layout;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Delivery\Snapshot;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\ConfirmedFailure;

/**
 * Resolves a templated (V3) delivery against the authority this site froze for that exact remote
 * template revision, as the Craft plug-in does. Only that authority may name native destinations.
 * A template this site never synced, a V1 template, a field whose descriptor differs, an unknown
 * content key, a missing required value or a value of the wrong kind refuses the delivery before
 * anything is written.
 */
final class LayoutPlan
{
    private const VALUE_TYPES = ['text', 'rich_text', 'url', 'email'];

    /**
     * @param array<string, mixed>|null $authority the frozen authority, or null when none exists
     *
     * @return array{values: array<string, string>, types: array<string, string>, omissions: list<string>, example: array<string, mixed>, layout_id: int}
     *
     * @throws ConfirmedFailure
     */
    public static function resolve(?array $authority, Snapshot $snapshot): array
    {
        $config = json_decode((string) json_encode($snapshot->configuration), true);

        if (!\is_array($config) || !\is_string($config['id'] ?? null) || !\is_int($config['revision'] ?? null)) {
            throw new ConfirmedFailure('template_invalid: the delivery has no usable template identity');
        }

        if ($authority === null) {
            throw new ConfirmedFailure(\sprintf(
                'template_revision_unknown: template %s revision %d was not synced from this site',
                $config['id'],
                $config['revision']
            ));
        }

        $template = $authority['template'];

        if (($template['definition']['version'] ?? null) !== 3) {
            throw new ConfirmedFailure('template_version_unsupported: only V3 layouts are supported');
        }

        if (($config['page_type'] ?? null) !== $template['page_type'] || ($config['name'] ?? null) !== $template['name']
            || ($config['groups'] ?? null) !== [] || !\is_array($config['fields'] ?? null) || !array_is_list($config['fields'])) {
            throw new ConfirmedFailure('template_drift: the delivery configuration differs from the synced layout');
        }

        $fields = array_column($template['definition']['fields'], null, 'id');
        $targets = $authority['targets'];
        $content = $snapshot->content;

        foreach (array_keys($content) as $key) {
            if (!isset($targets[$key])) {
                throw new ConfirmedFailure('template_drift: the delivery carries a field the layout does not map');
            }
        }

        $seen = $values = $types = [];

        foreach ($config['fields'] as $field) {
            $id = $field['id'] ?? null;

            if (!\is_string($id) || !isset($fields[$id], $targets[$id]) || isset($seen[$id])) {
                throw new ConfirmedFailure('template_drift: unknown or repeated field in the delivery configuration');
            }

            foreach (['label', 'required', 'value_type'] as $key) {
                if (($field[$key] ?? null) !== ($fields[$id][$key] ?? null)) {
                    throw new ConfirmedFailure(\sprintf('template_drift: field "%s" differs from the synced layout (%s)', $fields[$id]['label'], $key));
                }
            }

            if (($field['constraints'] ?? null) !== ($fields[$id]['constraints'] ?? null)) {
                throw new ConfirmedFailure(\sprintf('template_drift: field "%s" differs from the synced layout (constraints)', $fields[$id]['label']));
            }

            $seen[$id] = true;
            $type = (string) $field['value_type'];

            if (!\in_array($type, self::VALUE_TYPES, true)) {
                throw new ConfirmedFailure(\sprintf('value_type_unsupported: field "%s" is %s', $fields[$id]['label'], $type));
            }

            if (!\array_key_exists($id, $content)) {
                if ($field['required']) {
                    throw new ConfirmedFailure(\sprintf('required_value_missing: "%s"', $fields[$id]['label']));
                }

                continue;
            }

            $value = $content[$id];

            if (!\is_string($value) || !self::valid($type, $value)) {
                throw new ConfirmedFailure(\sprintf('invalid_value: "%s" is not a valid %s', $fields[$id]['label'], $type));
            }

            $limit = $field['constraints']['max_length'] ?? null;

            if ($limit !== null && mb_strlen($value, 'UTF-8') > $limit) {
                throw new ConfirmedFailure(\sprintf('invalid_value: "%s" exceeds %d characters', $fields[$id]['label'], $limit));
            }

            $values[$targets[$id]] = $value;
            $types[$targets[$id]] = $type;
        }

        if (\count($seen) !== \count($fields)) {
            throw new ConfirmedFailure('template_drift: the delivery configuration is missing a field of the synced layout');
        }

        return [
            'values' => $values,
            'types' => $types,
            'omissions' => array_values($authority['omissions']),
            'example' => $authority['example'],
            'layout_id' => (int) ($authority['layout_id'] ?? 0),
        ];
    }

    private static function valid(string $type, string $value): bool
    {
        return match ($type) {
            'url' => preg_match('#^https?://[^\s/?\#]+[^\s]*$#iD', $value) === 1,
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            default => true,
        };
    }
}
