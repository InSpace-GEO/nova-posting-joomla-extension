<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla;

\defined('_JEXEC') or die;

/**
 * The article's image settings with NOVA's main image as both the intro image (shown in blog and
 * category lists) and the full article image, as an editor would set them by hand. Every other
 * image setting an editor chose (float, class, caption) is kept.
 */
final class ArticleImages
{
    /**
     * @param string|null $existing the article's current `images` JSON, or null for a new article
     *
     * @return array<string, mixed>
     */
    public static function withMainImage(?string $existing, string $path, string $alt): array
    {
        $images = json_decode((string) $existing, true);
        $images = \is_array($images) ? $images : [];

        foreach (['intro', 'fulltext'] as $slot) {
            $images['image_' . $slot] = $path;
            $images['image_' . $slot . '_alt'] = $alt;

            if ($alt !== '') {
                // Joomla's "No description" box would hide the alt text NOVA sends.
                unset($images['image_' . $slot . '_alt_empty']);
            }
        }

        return $images;
    }
}
