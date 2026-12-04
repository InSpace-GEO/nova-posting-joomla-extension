<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla;

\defined('_JEXEC') or die;

/**
 * The optional URL report (ConnectorPublication) sent with publication_succeeded: where the
 * article is in Joomla, so NOVA can store the published path and keep the planned one in its
 * URL history. NOVA's delivery `url` is usually a bare path (`/my-page`); the contract wants
 * `intended_url` absolute, so a path is resolved against the article URL's own origin.
 */
final class ArticlePublication
{
    private const MAX_URL = 2048;

    /**
     * @param string      $url         the article's absolute site URL, as Joomla routes it
     * @param int         $state       the article's Joomla state (1 published, 0 unpublished, 2 archived)
     * @param string|null $deliveryUrl the delivery's `url`, absolute or a path
     *
     * @return array<string, mixed>|null null when Joomla gives no path-identified URL to report
     */
    public static function report(string $url, int $state, int $articleId, ?string $deliveryUrl, ?string $language, string $observedAt): ?array
    {
        // NOVA stores paths: a URL that only a query string identifies is left out (contract).
        if (\strlen($url) > self::MAX_URL || !preg_match('#^(https?://[^/?\#@\s]+)/[^?\#\s]*$#iD', $url, $match)) {
            return null;
        }

        $report = [
            'url' => $url,
            'url_status' => $state === 1 ? 'final' : 'provisional',
            'cms_status' => [1 => 'published', 0 => 'unpublished', 2 => 'archived'][$state] ?? 'unknown',
            'native' => ['system' => 'joomla', 'type' => 'article', 'id' => (string) $articleId],
            'observed_at' => $observedAt,
        ];
        $intended = self::absolute($deliveryUrl, $match[1]);

        if ($intended !== null) {
            $report['intended_url'] = $intended;
        }

        if ($language !== null && $language !== '') {
            $report['language'] = $language;
        }

        return $report;
    }

    /** The delivery URL as an absolute URL, or null when it is neither absolute nor a path. */
    private static function absolute(?string $deliveryUrl, string $origin): ?string
    {
        $value = trim((string) $deliveryUrl);

        if (preg_match('#^https?://[^/?\#@\s]+(?:[/?][^\#\s]*)?$#iD', $value)) {
            $absolute = $value;
        } elseif (preg_match('#^/(?!/)[^\#\s]*$#D', $value)) {
            $absolute = $origin . $value;
        } else {
            return null;
        }

        return \strlen($absolute) <= self::MAX_URL ? $absolute : null;
    }
}
