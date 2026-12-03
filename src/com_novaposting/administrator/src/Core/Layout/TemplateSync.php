<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Layout;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Api\HttpResponse;
use InSpace\Component\NovaPosting\Administrator\Core\Api\PostingApi;
use InSpace\Component\NovaPosting\Administrator\Core\Api\TransportException;
use InSpace\Component\NovaPosting\Administrator\Core\Contract\SchemaValidator;
use InSpace\Component\NovaPosting\Administrator\Core\Contract\Uuid;

/**
 * Registers a saved layout as this site's V3 template and selects it as the default for its NOVA
 * content type, the way the Craft plug-in does (posting-service integration guideline,
 * "Optional publishing configuration" and "V3 templates").
 *
 * Crash safety: a "creating" state is stored before POST /templates, so a lost response is
 * recovered by finding the created template instead of creating a second one; a "pending"
 * projection is stored before PUT, so a lost update is recognised by its revision. A lost
 * acknowledgement of the defaults change is reconciled with a GET, never a second PUT.
 * Defaults are shared with templates made elsewhere: they are read with the route list and
 * written back whole, and a default or template owned by someone else is never taken over.
 *
 * The caller holds the connection lock and has checked that the connection is enabled.
 */
final class TemplateSync
{
    public function __construct(
        private readonly PostingApi $api,
        private readonly LayoutStore $store,
        private readonly SchemaValidator $validator,
        private readonly string $owner,
    ) {
    }

    /**
     * @param array{revision: int, template: array<string, mixed>, targets: array<string, string>, omissions: list<string>, example: array<string, mixed>, native: array<string, mixed>} $projection
     *
     * @return array{template_id: string, template_revision: int}
     *
     * @throws SyncFailed
     */
    public function run(int $layoutId, array $projection): array
    {
        $layout = $this->store->layout($layoutId);

        if ($layout === null) {
            throw new SyncFailed('layout_missing', 'The layout no longer exists.');
        }

        $input = $projection['template'];
        $type = (string) $input['page_type'];

        $errors = $this->validator->validate('PublishingTemplateInputV3', json_decode(self::encode($input), false));

        if ($errors !== []) {
            throw new SyncFailed('template_invalid', 'This layout does not form a valid V3 template: ' . implode('; ', \array_slice($errors, 0, 3)));
        }

        [$settings, $settingsTag] = $this->read('GET', '/template-defaults', null, null, 'PublishingTemplateDefaults', true);
        $id = $layout['template_id'] !== null && $layout['template_id'] !== '' ? (string) $layout['template_id'] : null;
        $selected = $settings['defaults'][$type] ?? null;

        if ($selected !== null && $selected !== $id) {
            throw new SyncFailed('default_owned', 'Another template is already the default for this content type. Review that assignment with NOVA first.');
        }

        if ($id === null) {
            $remote = $this->create($layoutId, $layout, $input, $projection);
        } else {
            $remote = $this->update($layoutId, $layout, $id, $input, $projection);
        }

        if (!Uuid::isValid((string) ($remote['id'] ?? '')) || ($id !== null && $remote['id'] !== $id)
            || !self::live($remote) || !Canonical::equal(Canonical::subset($remote, $input), $input)) {
            throw new SyncFailed('template_mismatch', 'Posting-service returned a different template.');
        }

        $id = (string) $remote['id'];
        $revision = (int) $remote['revision'];
        $authority = [
            'template' => $input,
            'targets' => $projection['targets'],
            'omissions' => $projection['omissions'],
            'example' => $projection['example'],
            'native' => $projection['native'],
            'layout_id' => $layoutId,
            'layout_revision' => $projection['revision'],
        ];
        $frozen = $this->store->frozen($this->owner, $id, $revision);

        if ($frozen !== null && !Canonical::equal($frozen, $authority)) {
            throw new SyncFailed('revision_conflict', 'This template revision is already frozen with a different layout.');
        }

        if ($frozen === null) {
            $this->store->freeze($this->owner, $id, $revision, $authority);
        }

        $this->store->updateLayout($layoutId, [
            'template_id' => $id, 'template_revision' => $revision, 'synced_revision' => $projection['revision'],
            'sync_state' => '', 'pending' => null,
        ]);

        if ($selected === null) {
            $this->selectDefault($settings, $settingsTag, $type, $id);
        }

        return ['template_id' => $id, 'template_revision' => $revision];
    }

    /** @return array<string, mixed> the created (or recovered) template */
    private function create(int $layoutId, array $layout, array $input, array $projection): array
    {
        if ($layout['sync_state'] === 'creating') {
            // An earlier POST may have committed with its response lost: find it instead of creating another.
            [$list] = $this->read('GET', '/templates?template_version=3', null, null, null);
            $matches = [];

            foreach (\is_array($list) ? $list : [] as $template) {
                if (\is_array($template) && self::live($template)
                    && Canonical::equal(Canonical::subset($template, $input), $input)) {
                    $matches[] = $template;
                }
            }

            if (\count($matches) === 1) {
                return $matches[0];
            }

            if (\count($matches) > 1) {
                throw new SyncFailed('creation_ambiguous', 'Several identical templates exist; ask NOVA which one belongs to this site.');
            }
        }

        $this->store->updateLayout($layoutId, ['sync_state' => 'creating', 'pending' => self::encode($projection)]);

        try {
            [$remote] = $this->read('POST', '/templates', self::encode($input), null, 'PublishingTemplate');
        } catch (SyncFailed $failure) {
            // These answers refuse the request before anything is created; any other outcome is unknown.
            if ($failure->status !== null && $failure->status >= 400 && $failure->status < 500 && $failure->status !== 408) {
                $this->store->updateLayout($layoutId, ['sync_state' => '', 'pending' => null]);
            }

            throw $failure;
        }

        return $remote;
    }

    /** @return array<string, mixed> the template after the update (or unchanged) */
    private function update(int $layoutId, array $layout, string $id, array $input, array $projection): array
    {
        [$remote, $tag] = $this->read('GET', '/templates/' . rawurlencode($id), null, null, 'PublishingTemplate');

        if (($remote['id'] ?? null) !== $id || !self::live($remote)) {
            throw new SyncFailed('template_unavailable', 'The synced template was retired or is unavailable. Ask NOVA before syncing again.');
        }

        $matches = Canonical::equal(Canonical::subset($remote, $input), $input);
        $known = (int) $layout['template_revision'];
        $pending = $layout['pending'] !== null ? self::decode((string) $layout['pending']) : null;

        if ((int) $remote['revision'] !== $known) {
            // Only our own earlier PUT, whose response was lost, may have moved the revision.
            if ($layout['sync_state'] === 'pending' && $matches && (int) $remote['revision'] === $known + 1
                && Canonical::equal($pending, self::decode(self::encode($projection)))) {
                return $remote;
            }

            throw new SyncFailed('remote_changed', 'The template was changed outside this site. Review it with NOVA before syncing.');
        }

        $frozen = $this->store->frozen($this->owner, $id, $known);
        $unchanged = $matches && $frozen !== null
            && Canonical::equal(
                [$frozen['targets'], $frozen['omissions'], $frozen['example'], $frozen['native'] ?? null],
                [$projection['targets'], $projection['omissions'], $projection['example'], $projection['native']]
            );

        if ($unchanged) {
            return $remote;
        }

        // Also when only the native side changed (omissions or example): a new remote revision keeps
        // deliveries made against the old one resolving through their own frozen authority.
        $this->store->updateLayout($layoutId, ['sync_state' => 'pending', 'pending' => self::encode($projection)]);

        [$updated] = $this->read('PUT', '/templates/' . rawurlencode($id), self::encode($input), $tag, 'PublishingTemplate');

        if ((int) $updated['revision'] !== $known + 1) {
            throw new SyncFailed('revision_unexpected', 'Posting-service returned an unexpected template revision.');
        }

        return $updated;
    }

    /** @param array<string, mixed> $settings */
    private function selectDefault(array $settings, string $tag, string $type, string $id): void
    {
        $defaults = $settings['defaults'];
        $defaults[$type] = $id;
        $change = ['defaults' => (object) $defaults];

        if (\array_key_exists('routes', $settings)) {
            $change['routes'] = $settings['routes'];
        }

        try {
            [$confirmed] = $this->read('PUT', '/template-defaults', self::encode($change), $tag, 'PublishingTemplateDefaults', true);
        } catch (SyncFailed $failure) {
            if ($failure->status !== null && $failure->status >= 400 && $failure->status < 500) {
                throw $failure;
            }

            // A lost acknowledgement can follow a committed change: read instead of writing again.
            [$confirmed] = $this->read('GET', '/template-defaults', null, null, 'PublishingTemplateDefaults', true);
        }

        if ((int) $confirmed['revision'] !== (int) $settings['revision'] + 1
            || !Canonical::equal($confirmed['defaults'], $defaults)
            || !Canonical::equal(self::routeSet($confirmed['routes'] ?? []), self::routeSet($settings['routes'] ?? []))) {
            throw new SyncFailed('default_unconfirmed', 'Posting-service did not confirm the content-type default. Check it with NOVA.');
        }
    }

    /**
     * @return array{0: mixed, 1: string} decoded body and its revision ETag
     *
     * @throws SyncFailed
     */
    private function read(string $method, string $suffix, ?string $body, ?string $ifMatch, ?string $schema, bool $routes = false): array
    {
        try {
            $response = $this->api->configuration($method, $suffix, $body, $ifMatch, $routes);
        } catch (TransportException $e) {
            throw new SyncFailed('unreachable', 'Posting-service could not be reached.');
        }

        $expected = $method === 'POST' ? 201 : 200;

        if ($response->status !== $expected) {
            throw self::refusal($method, $suffix, $response);
        }

        try {
            $decoded = json_decode($response->body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new SyncFailed('invalid_response', 'Posting-service returned an unreadable response.', $response->status);
        }

        if ($schema !== null && $this->validator->validate($schema, $decoded) !== []) {
            throw new SyncFailed('invalid_response', 'Posting-service returned a response outside the contract.', $response->status);
        }

        $array = json_decode($response->body, true, 512, JSON_BIGINT_AS_STRING);
        $tag = (string) $response->header('etag');

        if (\is_array($array) && isset($array['revision']) && $tag !== '"' . $array['revision'] . '"') {
            throw new SyncFailed('unconfirmed_revision', 'Posting-service returned an unconfirmed revision.', $response->status);
        }

        return [$array, $tag];
    }

    private static function refusal(string $method, string $suffix, HttpResponse $response): SyncFailed
    {
        $code = json_decode($response->body, true)['error']['code'] ?? '';
        $messages = [
            401 => 'NOVA refused the API token.',
            403 => 'The API token may not change templates (it needs templates:write). Ask NOVA for a token with template access.',
            409 => $code === 'site_template_managed'
                ? 'This site uses NOVA-managed content templates; layouts cannot be synced from here.'
                : 'Posting-service reported a conflict. Review the template with NOVA.',
            412 => 'The template or defaults changed meanwhile. Sync again.',
            428 => 'Posting-service required a revision check that was missing.',
            422 => 'Posting-service refused the template definition.',
            429 => 'Posting-service asked to slow down. Try again in a minute.',
        ];

        return new SyncFailed(
            $code !== '' ? (string) $code : 'status_' . $response->status,
            $messages[$response->status] ?? \sprintf('Template sync failed (%s %s, HTTP %d).', $method, strtok($suffix, '?'), $response->status),
            $response->status,
        );
    }

    /** Not retired: the key must exist and be null (`??` would treat null as missing). */
    private static function live(array $template): bool
    {
        return \array_key_exists('retired_at', $template) && $template['retired_at'] === null;
    }

    /** @return list<string> */
    private static function routeSet(mixed $routes): array
    {
        $rows = array_map(static fn ($row): string => self::encode(Canonical::of($row)), \is_array($routes) ? $routes : []);
        sort($rows, SORT_STRING);

        return $rows;
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
