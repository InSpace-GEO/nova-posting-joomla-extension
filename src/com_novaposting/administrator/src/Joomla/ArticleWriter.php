<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Delivery\Snapshot;
use InSpace\Component\NovaPosting\Administrator\Core\Layout\LayoutPlan;
use InSpace\Component\NovaPosting\Administrator\Core\Layout\LayoutStore;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\ConfirmedFailure;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\Reconciled;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\WritePlan;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\Writer;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\WriteResult;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use InSpace\Component\NovaPosting\Administrator\Joomla\Layout\Destinations;
use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\Router\Route;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Writes a delivery into one com_content article, through Joomla's own article model so workflow,
 * versions, assets, custom fields and content plugins behave as for an editor's save. A delivery
 * without a template uses NOVA's canonical keys; a templated (V3) delivery is resolved through the
 * layout this site synced for its exact template revision (LayoutPlan).
 *
 * One article per (site, url_id, language): the first delivery creates it, later ones update it.
 *
 * The write marker lives in the article row itself (attribs.novaposting_write = the plan's
 * witness), so it is saved by the same statement as the article. A database transaction around
 * the model save would not help: Joomla's asset table runs LOCK TABLES, which commits it.
 * reconcile() finds the article by that marker; no marker means the write did not land.
 */
final class ArticleWriter implements Writer
{
    public const TARGET_TYPE = 'article';
    public const MARKER = 'novaposting_write';
    private const DEMO_URL_MARKER = 'lorem-ipsum-demo-';
    private const MAX_IMAGE_BYTES = 10 * 1024 * 1024;
    private const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    public function __construct(
        private readonly CMSApplicationInterface $app,
        private readonly DatabaseInterface $db,
        private readonly Settings $settings,
        private readonly \Closure $now,
        private readonly LayoutStore $layouts,
        private readonly string $owner,
    ) {
    }

    public function plan(Snapshot $snapshot): WritePlan
    {
        $existing = $this->mappedArticle($snapshot);

        if ($existing === null) {
            // A write whose marker landed but whose record did not (see reconcile()) is finished here.
            $marked = $this->articleWithMarker($this->witness($snapshot, $this->spec($snapshot, true)));
            $existing = $marked !== null ? $this->article($marked) : null;
        }

        $spec = $this->spec($snapshot, $existing === null);

        if ($existing === null && $this->aliasTaken($spec['alias'], $spec['catid'])) {
            throw new ConfirmedFailure('alias_in_use: an article with alias "' . $spec['alias'] . '" already exists in the target category');
        }

        return new WritePlan(
            self::TARGET_TYPE,
            $existing !== null ? (int) $existing['id'] : null,
            $this->witness($snapshot, $spec),
            $existing !== null ? json_encode($this->priorValues((int) $existing['id']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
        );
    }

    public function apply(WritePlan $plan, Snapshot $snapshot): WriteResult
    {
        $existing = $plan->targetId !== null ? $this->article($plan->targetId) : null;

        if ($plan->targetId !== null && $existing === null) {
            throw new ConfirmedFailure('mapped_article_missing: article ' . $plan->targetId . ' no longer exists');
        }

        $spec = $this->spec($snapshot, $existing === null);
        $attrs = $spec['attrs'];
        $options = $existing !== null ? $this->attribs($plan->targetId) : [];

        if (\array_key_exists('page_title', $attrs)) {
            $options['article_page_title'] = $attrs['page_title'];
        }

        // Merged into the article's own options: an update keeps everything an editor set.
        $options[self::MARKER] = $plan->witness;
        $data = [
            'id' => $plan->targetId ?? 0,
            // The model reads catid and alias on every save; an update keeps the article's own.
            'catid' => $existing !== null ? (int) $existing['catid'] : $spec['catid'],
            'alias' => $existing !== null ? (string) $existing['alias'] : $spec['alias'],
            'attribs' => $options,
            'state' => $this->state($snapshot, $existing),
        ];

        foreach (['title', 'articletext', 'metadesc', 'created_by_alias'] as $key) {
            if (\array_key_exists($key, $attrs)) {
                $data[$key] = $attrs[$key];
            }
        }

        $author = $this->author();

        if ($existing === null) {
            $data += [
                'language' => $spec['language'],
                'created_by' => $author,
                'access' => 1,
                'featured' => 0,
            ];
        }

        $image = $spec['image_url'] !== '' ? $this->downloadImage($spec['image_url']) : null;

        if ($image !== null) {
            $data['images'] = ArticleImages::withMainImage(
                $existing !== null ? $this->images((int) $existing['id']) : null,
                $image,
                (string) ($snapshot->text('image_alt') ?? '')
            );
        }

        self::defineComponentPaths();
        $model = $this->app->bootComponent('com_content')->getMVCFactory()->createModel('Article', 'Administrator', ['ignore_request' => true]);

        // Save as the article author, like the Craft and TYPO3 plug-ins' posting user, so content and
        // action-log plug-ins see who wrote it. Custom fields are written below (writeFields) rather than
        // by the Fields plug-in, whose save depends on the request's client and the session's user.
        $previous = $this->app->getIdentity();
        $this->app->loadIdentity(Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($author));

        try {
            $saved = $model->save($data);
            $savedId = $saved ? (int) $model->getState('article.id') : 0;

            if ($saved && $spec['fields'] !== []) {
                $this->writeFields($savedId, $spec['fields']);
            }
        } finally {
            $this->app->loadIdentity($previous);
        }

        if (!$saved) {
            // A refusal normally comes before anything is stored (Table::check, onContentBeforeSave).
            // AdminModel::save() also returns false when a content plugin throws in onContentAfterSave,
            // after the row is stored: then the marker shows it and the write counts as done.
            $stored = $plan->targetId !== null
                ? (($this->attribs($plan->targetId)[self::MARKER] ?? null) === $plan->witness ? $plan->targetId : null)
                : $this->articleWithMarker($plan->witness);

            if ($stored === null) {
                throw new ConfirmedFailure('article_save_refused: ' . strip_tags((string) $model->getError()));
            }

            $articleId = $stored;
        } else {
            $articleId = $savedId;
        }

        // Custom field values are saved by Joomla's Fields plug-in after the article row: check them.
        if (!$this->fieldsMatch($articleId, $spec['fields'])) {
            throw new \RuntimeException('custom field values were not saved');
        }

        $this->mapArticle($snapshot, $articleId);

        return $this->result($snapshot, $articleId, ($this->now)());
    }

    public function reconcile(WritePlan $plan, Snapshot $snapshot): Reconciled
    {
        if ($plan->targetId !== null) {
            if ($this->article($plan->targetId) === null) {
                return Reconciled::unknown();
            }

            if (($this->attribs($plan->targetId)[self::MARKER] ?? null) !== $plan->witness) {
                return Reconciled::notApplied();
            }

            $articleId = $plan->targetId;
        } else {
            $articleId = $this->articleWithMarker($plan->witness);

            if ($articleId === null) {
                return Reconciled::notApplied();
            }
        }

        // The row carries the marker, but custom fields are saved after it. If they are missing,
        // writing again is safe: plan() then finds this article by its marker and updates it.
        try {
            $fields = $this->spec($snapshot, $plan->targetId === null)['fields'];
        } catch (ConfirmedFailure $failure) {
            return Reconciled::unknown();
        }

        if (!$this->fieldsMatch($articleId, $fields)) {
            return Reconciled::notApplied();
        }

        $this->mapArticle($snapshot, $articleId);

        return Reconciled::committed($this->result($snapshot, $articleId, ($this->now)()));
    }

    /**
     * What the write sets, resolved and validated without changing anything.
     *
     * attrs: article attributes to set (title, articletext, metadesc, page_title, created_by_alias);
     * fields: custom field values by field name. A new article gets every attribute; an update only
     * those the delivery carries (the contract omits missing replacements).
     *
     * @return array{attrs: array<string, string>, fields: array<string, string>, catid: int, alias: string, language: string, image_url: string}
     */
    private function spec(Snapshot $snapshot, bool $isNew): array
    {
        $language = $this->contentLanguage($snapshot->language);

        if ($snapshot->configuration !== null) {
            return $this->layoutSpec($snapshot, $isNew, $language);
        }

        $title = trim((string) ($snapshot->text('h1') ?? $snapshot->text('title') ?? ''));

        if ($title === '') {
            throw new ConfirmedFailure('missing_title: the delivery has neither h1 nor title');
        }

        $body = $snapshot->text('content');

        if ($body === null) {
            $body = (string) ($snapshot->text('top_content') ?? '') . (string) ($snapshot->text('bottom_content') ?? '');
        }

        if (trim($body) === '') {
            throw new ConfirmedFailure('missing_content: the delivery has no body');
        }

        $catid = (int) ($this->settings->get(Settings::CATEGORY_ID) ?? 0);

        if (!$this->categoryUsable($catid)) {
            throw new ConfirmedFailure('category_unavailable: set a published article category in NOVA Posting');
        }

        $present = static fn (string $key): bool => $isNew || \array_key_exists($key, $snapshot->content);
        $attrs = [
            'title' => mb_substr($title, 0, 255, 'UTF-8'),
            'articletext' => $this->cleanBody($body, true),
        ];

        if ($present('meta_description')) {
            $attrs['metadesc'] = mb_substr(trim((string) ($snapshot->text('meta_description') ?? '')), 0, 512, 'UTF-8');
        }

        if ($present('title')) {
            $attrs['page_title'] = mb_substr(trim((string) ($snapshot->text('title') ?? '')), 0, 255, 'UTF-8');
        }

        if ($present('author_name')) {
            $attrs['created_by_alias'] = mb_substr(trim((string) ($snapshot->text('author_name') ?? '')), 0, 255, 'UTF-8');
        }

        return [
            'attrs' => $attrs,
            'fields' => [],
            'catid' => $catid,
            'alias' => $this->alias($snapshot, $title, $language),
            'language' => $language,
            'image_url' => (string) ($snapshot->text('image_url') ?? ''),
        ];
    }

    /**
     * A templated (V3) delivery, resolved through the layout frozen for its exact template revision.
     * A new article starts from the example's captured content; destinations the layout leaves empty
     * on new articles are emptied; delivered values replace the rest. An update writes only the
     * values the delivery carries.
     *
     * @return array{attrs: array<string, string>, fields: array<string, string>, catid: int, alias: string, language: string, image_url: string}
     */
    private function layoutSpec(Snapshot $snapshot, bool $isNew, string $language): array
    {
        $config = $snapshot->configuration;
        $authority = \is_string($config->id ?? null) && \is_int($config->revision ?? null)
            ? $this->layouts->frozen($this->owner, $config->id, $config->revision)
            : null;
        $plan = LayoutPlan::resolve($authority, $snapshot);
        $native = $authority['native'];
        $values = $isNew ? $plan['example']['values'] : [];

        foreach ($plan['omissions'] as $key) {
            $values[$key] = '';
        }

        foreach ($plan['values'] as $key => $value) {
            $values[$key] = $plan['types'][$key] === 'rich_text' ? $this->cleanBody($value, false) : $value;
        }

        $attrs = $fields = [];
        $columns = [
            Destinations::TITLE => 'title', Destinations::TEXT => 'articletext', Destinations::METADESC => 'metadesc',
            Destinations::PAGE_TITLE => 'page_title', Destinations::AUTHOR_ALIAS => 'created_by_alias',
        ];

        foreach ($values as $key => $value) {
            if (isset($columns[$key])) {
                $attrs[$columns[$key]] = $value;
            } elseif (isset($native[$key]['field_name'])) {
                $fields[(string) $native[$key]['field_name']] = $value;
            }
        }

        $title = trim((string) ($attrs['title'] ?? ''));

        if ($isNew && $title === '') {
            throw new ConfirmedFailure('missing_title: the layout gives the article no title');
        }

        $catid = (int) $plan['example']['catid'];

        if ($isNew && !$this->categoryUsable($catid)) {
            throw new ConfirmedFailure('category_unavailable: the layout\'s category is missing or unpublished');
        }

        return [
            'attrs' => $attrs,
            'fields' => $fields,
            'catid' => $catid,
            'alias' => $title !== '' ? $this->alias($snapshot, $title, $language) : '',
            'language' => $language,
            'image_url' => '',
        ];
    }

    /**
     * Stores custom field values the way com_fields' FieldModel::setFieldValue() does (one row per
     * field and item; no row for an empty value). Not through that method: its permission check reads
     * the session's user, which a notification or Scheduled Task pass does not have.
     *
     * @param array<string, string> $fields values by custom field name; '' removes the value
     */
    private function writeFields(int $articleId, array $fields): void
    {
        $names = array_keys($fields);
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'name']))
            ->from($this->db->quoteName('#__fields'))
            ->where($this->db->quoteName('context') . " = 'com_content.article'")
            ->whereIn($this->db->quoteName('name'), $names, ParameterType::STRING);
        $ids = $this->db->setQuery($query)->loadAssocList('name', 'id');
        $itemId = (string) $articleId;

        foreach ($fields as $name => $value) {
            if (!isset($ids[$name])) {
                continue;
            }

            $fieldId = (int) $ids[$name];
            $delete = $this->db->createQuery()
                ->delete($this->db->quoteName('#__fields_values'))
                ->where($this->db->quoteName('field_id') . ' = :field')
                ->where($this->db->quoteName('item_id') . ' = :item')
                ->bind(':field', $fieldId, ParameterType::INTEGER)
                ->bind(':item', $itemId);
            $this->db->setQuery($delete)->execute();

            if ($value === '') {
                continue;
            }

            $stored = $value;
            $insert = $this->db->createQuery()
                ->insert($this->db->quoteName('#__fields_values'))
                ->columns($this->db->quoteName(['field_id', 'item_id', 'value']))
                ->values(':field, :item, :value')
                ->bind(':field', $fieldId, ParameterType::INTEGER)
                ->bind(':item', $itemId)
                ->bind(':value', $stored);
            $this->db->setQuery($insert)->execute();
        }
    }

    /** Whether the stored custom field values equal $fields (by field name); '' means no value. */
    private function fieldsMatch(int $articleId, array $fields): bool
    {
        if ($fields === []) {
            return true;
        }

        $names = array_keys($fields);
        $itemId = (string) $articleId;
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['f.name', 'v.value']))
            ->from($this->db->quoteName('#__fields', 'f'))
            ->join('LEFT', $this->db->quoteName('#__fields_values', 'v'), $this->db->quoteName('v.field_id') . ' = ' . $this->db->quoteName('f.id') . ' AND ' . $this->db->quoteName('v.item_id') . ' = :item')
            ->where($this->db->quoteName('f.context') . " = 'com_content.article'")
            ->whereIn($this->db->quoteName('f.name'), $names, ParameterType::STRING)
            ->bind(':item', $itemId);
        $stored = [];

        foreach ($this->db->setQuery($query)->loadAssocList() as $row) {
            $stored[(string) $row['name']] = (string) ($row['value'] ?? '');
        }

        foreach ($fields as $name => $value) {
            if (($stored[$name] ?? null) !== (string) $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Joomla defines these only while it dispatches a component, so a command-line Scheduled Task
     * run has none, and the article model's form loading needs them. Set for com_content, the only
     * component this process saves through; a web request already has them.
     */
    private static function defineComponentPaths(): void
    {
        if (!\defined('JPATH_COMPONENT')) {
            \define('JPATH_COMPONENT', JPATH_ADMINISTRATOR . '/components/com_content');
        }

        if (!\defined('JPATH_COMPONENT_SITE')) {
            \define('JPATH_COMPONENT_SITE', JPATH_SITE . '/components/com_content');
        }

        if (!\defined('JPATH_COMPONENT_ADMINISTRATOR')) {
            \define('JPATH_COMPONENT_ADMINISTRATOR', JPATH_ADMINISTRATOR . '/components/com_content');
        }
    }

    /** @return array<string, mixed> the article's options (attribs) */
    private function attribs(int $id): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('attribs'))
            ->from($this->db->quoteName('#__content'))
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $decoded = json_decode((string) $this->db->setQuery($query)->loadResult(), true);

        return \is_array($decoded) ? $decoded : [];
    }

    private function articleWithMarker(string $witness): ?int
    {
        $path = '$.' . self::MARKER;
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('id'))
            ->from($this->db->quoteName('#__content'))
            ->where('JSON_UNQUOTE(JSON_EXTRACT(' . $this->db->quoteName('attribs') . ', :path)) = :witness')
            ->bind(':path', $path)
            ->bind(':witness', $witness)
            ->order($this->db->quoteName('id') . ' DESC')
            ->setLimit(1);
        $id = $this->db->setQuery($query)->loadResult();

        return $id !== null ? (int) $id : null;
    }

    /**
     * Joomla shows the article title as the page heading, so the body's own first <h1> (which
     * repeats the h1 key) is dropped rather than shown twice. The rest is filtered with Joomla's
     * default block list (scripts, frames, event handlers), a normal rich-text allowance.
     */
    private function cleanBody(string $html, bool $dropFirstH1): string
    {
        if ($dropFirstH1) {
            $html = (string) preg_replace('#<h1\b[^>]*>.*?</h1>#isu', '', $html, 1);
        }

        // The filter below removes these tags but keeps their text; their content is never article text.
        $html = (string) preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1\s*>#isu', '', $html);

        return trim(InputFilter::getInstance([], [], InputFilter::ONLY_BLOCK_DEFINED_TAGS, InputFilter::ONLY_BLOCK_DEFINED_ATTRIBUTES)->clean($html, 'html'));
    }

    /** The delivery URL's last path segment, else the title, made URL-safe the way Joomla does. */
    private function alias(Snapshot $snapshot, string $title, string $language): string
    {
        $path = $snapshot->url !== null ? (string) parse_url($snapshot->url, PHP_URL_PATH) : '';
        $segments = array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));
        $source = $segments !== [] ? rawurldecode((string) end($segments)) : $title;
        $alias = ApplicationHelper::stringURLSafe($source, $language === '*' ? '' : $language);

        if ($alias === '') {
            $alias = ApplicationHelper::stringURLSafe($title, $language === '*' ? '' : $language);
        }

        if ($alias === '') {
            throw new ConfirmedFailure('alias_unresolvable: neither the URL nor the title gives a usable alias');
        }

        return $alias;
    }

    /** A published content language matching the delivery language, else all languages ('*'). */
    private function contentLanguage(?string $language): string
    {
        if ($language === null || $language === '') {
            return '*';
        }

        $lower = strtolower($language);
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('lang_code'))
            ->from($this->db->quoteName('#__languages'))
            ->where($this->db->quoteName('published') . ' = 1')
            ->where('LOWER(' . $this->db->quoteName('lang_code') . ') = :code')
            ->bind(':code', $lower)
            ->setLimit(1);
        $code = $this->db->setQuery($query)->loadResult();

        return \is_string($code) && $code !== '' ? $code : '*';
    }

    /** The configured author, else the first Super User, so articles never belong to user 0. */
    private function author(): int
    {
        $configured = (int) ($this->settings->get(Settings::AUTHOR_ID) ?? 0);
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('u.id'))
            ->from($this->db->quoteName('#__users', 'u'))
            ->where($this->db->quoteName('u.block') . ' = 0');

        if ($configured > 0) {
            $query->where($this->db->quoteName('u.id') . ' = :id')->bind(':id', $configured, ParameterType::INTEGER);
        } else {
            $query->join('INNER', $this->db->quoteName('#__user_usergroup_map', 'm'), $this->db->quoteName('m.user_id') . ' = ' . $this->db->quoteName('u.id'))
                ->where($this->db->quoteName('m.group_id') . ' = 8')
                ->order($this->db->quoteName('u.id'));
        }

        $id = (int) $this->db->setQuery($query->setLimit(1))->loadResult();

        if ($id <= 0) {
            throw new ConfirmedFailure('author_unavailable: the configured author is missing or blocked');
        }

        return $id;
    }

    private function categoryUsable(int $catid): bool
    {
        if ($catid <= 0) {
            return false;
        }

        $query = $this->db->createQuery()
            ->select('1')
            ->from($this->db->quoteName('#__categories'))
            ->where($this->db->quoteName('id') . ' = :id')
            ->where($this->db->quoteName('extension') . " = 'com_content'")
            ->where($this->db->quoteName('published') . ' = 1')
            ->bind(':id', $catid, ParameterType::INTEGER);

        return $this->db->setQuery($query)->loadResult() !== null;
    }

    private function aliasTaken(string $alias, int $catid): bool
    {
        $query = $this->db->createQuery()
            ->select('1')
            ->from($this->db->quoteName('#__content'))
            ->where($this->db->quoteName('alias') . ' = :alias')
            ->where($this->db->quoteName('catid') . ' = :catid')
            ->bind(':alias', $alias)
            ->bind(':catid', $catid, ParameterType::INTEGER)
            ->setLimit(1);

        return $this->db->setQuery($query)->loadResult() !== null;
    }

    /** @return array<string, mixed>|null the article this extension created for the delivery's page */
    private function mappedArticle(Snapshot $snapshot): ?array
    {
        $site = $snapshot->siteId;
        $url = $snapshot->urlId;
        $language = (string) ($snapshot->language ?? '');
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('article_id'))
            ->from($this->db->quoteName('#__novaposting_article'))
            ->where($this->db->quoteName('site_id') . ' = :site')
            ->where($this->db->quoteName('url_id') . ' = :url')
            ->where($this->db->quoteName('language') . ' = :language')
            ->bind(':site', $site)
            ->bind(':url', $url)
            ->bind(':language', $language);
        $articleId = $this->db->setQuery($query)->loadResult();

        if ($articleId === null) {
            return null;
        }

        $article = $this->article((int) $articleId);

        if ($article === null) {
            // Deleted by the site's editors: never recreated or replaced without a person deciding.
            throw new ConfirmedFailure('mapped_article_missing: article ' . (int) $articleId . ' was deleted');
        }

        if ((int) $article['state'] === -2) {
            throw new ConfirmedFailure('mapped_article_trashed: article ' . (int) $articleId . ' is in the trash');
        }

        return $article;
    }

    /** @return array<string, mixed>|null */
    private function article(int $id): ?array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'state', 'catid', 'language', 'alias']))
            ->from($this->db->quoteName('#__content'))
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $row = $this->db->setQuery($query)->loadAssoc();

        return \is_array($row) ? $row : null;
    }

    /** The article's current `images` JSON, so an update keeps the image settings NOVA does not set. */
    private function images(int $id): ?string
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('images'))
            ->from($this->db->quoteName('#__content'))
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $images = $this->db->setQuery($query)->loadResult();

        return \is_string($images) ? $images : null;
    }

    /** @return array<string, mixed> */
    private function priorValues(int $id): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['title', 'introtext', 'fulltext', 'metadesc', 'images', 'state', 'created_by_alias', 'attribs']))
            ->from($this->db->quoteName('#__content'))
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        return (array) $this->db->setQuery($query)->loadAssoc();
    }

    /**
     * New articles follow the delivery's publication_status; draft-only mode and NOVA demo URLs
     * always give drafts. An article that is already published is never unpublished by a delivery.
     *
     * @param array<string, mixed>|null $existing
     */
    private function state(Snapshot $snapshot, ?array $existing): int
    {
        $wantsDraft = $snapshot->publicationStatus === 'draft'
            || $this->settings->get(Settings::DRAFT_ONLY) === '1'
            || ($snapshot->url !== null && str_contains($snapshot->url, self::DEMO_URL_MARKER));

        if ($existing !== null && (int) $existing['state'] === 1) {
            return 1;
        }

        if ($existing !== null && $wantsDraft) {
            return (int) $existing['state'];
        }

        return $wantsDraft ? 0 : 1;
    }

    /**
     * Identifies this delivery's write: the delivery, its exact bytes, and what a new article would get.
     *
     * @param array<string, mixed> $spec
     */
    private function witness(Snapshot $snapshot, array $spec): string
    {
        return hash('sha256', json_encode([$snapshot->deliveryId, $snapshot->etag, $spec], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Remembers which article this extension wrote for the delivery's page, for later deliveries. */
    private function mapArticle(Snapshot $snapshot, int $articleId): void
    {
        $now = ($this->now)()->format('Y-m-d H:i:s');
        $deliveryId = $snapshot->deliveryId;
        $site = $snapshot->siteId;
        $url = $snapshot->urlId;
        $language = (string) ($snapshot->language ?? '');
        $delete = $this->db->createQuery()
            ->delete($this->db->quoteName('#__novaposting_article'))
            ->where($this->db->quoteName('site_id') . ' = :site')
            ->where($this->db->quoteName('url_id') . ' = :url')
            ->where($this->db->quoteName('language') . ' = :language')
            ->bind(':site', $site)
            ->bind(':url', $url)
            ->bind(':language', $language);
        $this->db->setQuery($delete)->execute();

        $insert = $this->db->createQuery()
            ->insert($this->db->quoteName('#__novaposting_article'))
            ->columns($this->db->quoteName(['site_id', 'url_id', 'language', 'article_id', 'delivery_id', 'updated_at']))
            ->values(':site, :url, :language, :article, :delivery, :updated')
            ->bind(':site', $site)
            ->bind(':url', $url)
            ->bind(':language', $language)
            ->bind(':article', $articleId, ParameterType::INTEGER)
            ->bind(':delivery', $deliveryId)
            ->bind(':updated', $now);
        $this->db->setQuery($insert)->execute();
    }

    private function result(Snapshot $snapshot, int $articleId, \DateTimeImmutable $confirmedAt): WriteResult
    {
        return new WriteResult($articleId, 'joomla:article:' . $articleId, $confirmedAt, $this->publication($snapshot, $articleId, $confirmedAt));
    }

    /**
     * The optional URL report. Sent only when the site's own router gives an absolute path URL;
     * a query-string URL (SEF off) or a command-line run (no reliable site address) sends none.
     *
     * @return array<string, mixed>|null
     */
    private function publication(Snapshot $snapshot, int $articleId, \DateTimeImmutable $observedAt): ?array
    {
        $article = $this->article($articleId);

        if ($article === null || !$this->app->isClient('site') && !$this->app->isClient('administrator')) {
            return null;
        }

        try {
            $url = Route::link('site', RouteHelper::getArticleRoute($articleId, (int) $article['catid'], (string) $article['language']), false, Route::TLS_IGNORE, true);
        } catch (\Throwable $e) {
            RunnerFactory::log('publication_url_unavailable ' . \get_class($e) . ': ' . $e->getMessage());

            return null;
        }

        if (!preg_match('#^https?://[^/?\#]+/[^?\#]*$#D', $url)) {
            RunnerFactory::log('publication_url_not_a_path ' . $url);

            return null;
        }

        $state = (int) $article['state'];
        $report = [
            'url' => $url,
            'url_status' => $state === 1 ? 'final' : 'provisional',
            'cms_status' => [1 => 'published', 0 => 'unpublished', 2 => 'archived'][$state] ?? 'unknown',
            'native' => ['system' => 'joomla', 'type' => 'article', 'id' => (string) $articleId],
            'observed_at' => $observedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
        ];

        if ($snapshot->url !== null) {
            $report['intended_url'] = $snapshot->url;
        }

        if ($snapshot->language !== null && $snapshot->language !== '') {
            $report['language'] = $snapshot->language;
        }

        return $report;
    }

    /**
     * Downloads the main image into images/nova/ and returns its site-relative path. An image that
     * cannot be fetched is left out; the article is still written.
     */
    private function downloadImage(string $url): ?string
    {

        if (!preg_match('#^https://#i', $url)) {
            return null;
        }

        $handle = curl_init($url);

        if ($handle === false) {
            return null;
        }

        $body = '';
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                if (\strlen($body) + \strlen($chunk) > self::MAX_IMAGE_BYTES) {
                    return 0;
                }

                $body .= $chunk;

                return \strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $type = strtolower(trim(explode(';', (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE))[0]));
        curl_close($handle);

        if ($ok === false || $status !== 200 || !isset(self::IMAGE_TYPES[$type]) || $body === '') {
            return null;
        }

        $relative = 'images/nova/' . substr(hash('sha256', $body), 0, 32) . '.' . self::IMAGE_TYPES[$type];
        $absolute = JPATH_ROOT . '/' . $relative;

        if (!is_file($absolute)) {
            if (!is_dir(\dirname($absolute)) && !mkdir(\dirname($absolute), 0755, true) && !is_dir(\dirname($absolute))) {
                return null;
            }

            if (file_put_contents($absolute, $body, LOCK_EX) === false) {
                return null;
            }
        }

        return $relative;
    }
}
