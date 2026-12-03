<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Delivery\Snapshot;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\ConfirmedFailure;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\Reconciled;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\WritePlan;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\Writer;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\WriteResult;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\Router\Route;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Writes a delivery without a template (configuration null, canonical content keys) into one
 * com_content article, through Joomla's own article model so workflow, versions, assets and
 * content plugins behave as for an editor's save.
 *
 * One article per (site, url_id, language): the first delivery creates it, later ones update it.
 *
 * The write marker lives in the article row itself (attribs.novaposting_write = the plan's
 * witness), so it is saved by the same statement as the article. A database transaction around
 * the model save would not help: Joomla's asset table runs LOCK TABLES, which commits it.
 * reconcile() finds the article by that marker; no marker means the write did not land.
 *
 * Deliveries with a template (configuration not null) are refused before anything changes:
 * layout mapping comes in a later version.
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
    ) {
    }

    public function plan(Snapshot $snapshot): WritePlan
    {
        $fields = $this->fields($snapshot);
        $existing = $this->mappedArticle($snapshot);

        if ($existing === null && $this->aliasTaken($fields['alias'], $fields['catid'])) {
            throw new ConfirmedFailure('alias_in_use: an article with alias "' . $fields['alias'] . '" already exists in the target category');
        }

        return new WritePlan(
            self::TARGET_TYPE,
            $existing !== null ? (int) $existing['id'] : null,
            $this->witness($snapshot, $fields),
            $existing !== null ? json_encode($this->priorValues((int) $existing['id']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
        );
    }

    public function apply(WritePlan $plan, Snapshot $snapshot): WriteResult
    {
        $fields = $this->fields($snapshot);
        $existing = $plan->targetId !== null ? $this->article($plan->targetId) : null;

        if ($plan->targetId !== null && $existing === null) {
            throw new ConfirmedFailure('mapped_article_missing: article ' . $plan->targetId . ' no longer exists');
        }

        // A key the delivery omits carries no new value (the contract omits missing replacements), so
        // an update leaves that article field as it is; a new article starts it empty.
        $present = static fn (string $key): bool => $existing === null || \array_key_exists($key, $snapshot->content);
        $options = $existing !== null ? $this->attribs($plan->targetId) : [];

        if ($present('title')) {
            $options['article_page_title'] = $fields['page_title'];
        }

        // Merged into the article's own options: an update keeps everything an editor set.
        $options[self::MARKER] = $plan->witness;
        $data = [
            'id' => $plan->targetId ?? 0,
            // The model reads catid on every save; an update keeps the article's own category.
            'catid' => $existing !== null ? (int) $existing['catid'] : $fields['catid'],
            'title' => $fields['title'],
            'articletext' => $fields['articletext'],
            'attribs' => $options,
            'state' => $this->state($snapshot, $existing),
        ];

        if ($present('meta_description')) {
            $data['metadesc'] = $fields['metadesc'];
        }

        if ($present('author_name')) {
            $data['created_by_alias'] = $fields['created_by_alias'];
        }

        if ($existing === null) {
            $data += [
                'alias' => $fields['alias'],
                'language' => $fields['language'],
                'created_by' => $fields['created_by'],
                'access' => 1,
                'featured' => 0,
            ];
        }

        $image = $this->downloadImage($snapshot);

        if ($image !== null) {
            $data['images'] = ['image_fulltext' => $image, 'image_fulltext_alt' => (string) ($snapshot->text('image_alt') ?? '')];
        }

        self::defineComponentPaths();
        $model = $this->app->bootComponent('com_content')->getMVCFactory()->createModel('Article', 'Administrator', ['ignore_request' => true]);

        if (!$model->save($data)) {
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
            $articleId = (int) $model->getState('article.id');
        }

        $this->mapArticle($snapshot, $articleId);

        return $this->result($snapshot, $articleId, ($this->now)());
    }

    public function reconcile(WritePlan $plan, Snapshot $snapshot): Reconciled
    {
        if ($plan->targetId !== null) {
            $article = $this->article($plan->targetId);

            if ($article === null) {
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

        $this->mapArticle($snapshot, $articleId);

        return Reconciled::committed($this->result($snapshot, $articleId, ($this->now)()));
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
     * Everything the write sets, resolved and validated without changing anything.
     *
     * @return array<string, mixed>
     */
    private function fields(Snapshot $snapshot): array
    {
        if ($snapshot->configuration !== null) {
            throw new ConfirmedFailure('template_not_supported: this extension version publishes deliveries without a template only');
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

        $language = $this->contentLanguage($snapshot->language);

        return [
            'title' => mb_substr($title, 0, 255, 'UTF-8'),
            'alias' => $this->alias($snapshot, $title, $language),
            'articletext' => $this->cleanBody($body),
            'metadesc' => mb_substr(trim((string) ($snapshot->text('meta_description') ?? '')), 0, 512, 'UTF-8'),
            'page_title' => mb_substr(trim((string) ($snapshot->text('title') ?? '')), 0, 255, 'UTF-8'),
            'created_by_alias' => mb_substr(trim((string) ($snapshot->text('author_name') ?? '')), 0, 255, 'UTF-8'),
            'catid' => $catid,
            'language' => $language,
            'created_by' => $this->author(),
            'image_url' => (string) ($snapshot->text('image_url') ?? ''),
        ];
    }

    /**
     * Joomla shows the article title as the page heading, so the body's own first <h1> (which
     * repeats the h1 key) is dropped rather than shown twice. The rest is filtered with Joomla's
     * default block list (scripts, frames, event handlers), a normal rich-text allowance.
     */
    private function cleanBody(string $html): string
    {
        $html = (string) preg_replace('#<h1\b[^>]*>.*?</h1>#isu', '', $html, 1);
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

    /** @param array<string, mixed> $fields */
    private function witness(Snapshot $snapshot, array $fields): string
    {
        return hash('sha256', json_encode([$snapshot->deliveryId, $snapshot->etag, $fields], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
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
    private function downloadImage(Snapshot $snapshot): ?string
    {
        $url = (string) ($snapshot->text('image_url') ?? '');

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
