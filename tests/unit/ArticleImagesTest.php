<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests;

use InSpace\Component\NovaPosting\Administrator\Joomla\ArticleImages;
use PHPUnit\Framework\TestCase;

final class ArticleImagesTest extends TestCase
{
    public function testANewArticleGetsTheImageAsIntroAndFullArticleImage(): void
    {
        self::assertSame([
            'image_intro' => 'images/nova/a.jpg',
            'image_intro_alt' => 'A suite',
            'image_fulltext' => 'images/nova/a.jpg',
            'image_fulltext_alt' => 'A suite',
        ], ArticleImages::withMainImage(null, 'images/nova/a.jpg', 'A suite'));
    }

    public function testAnUpdateReplacesBothImagesAndKeepsTheEditorsOtherSettings(): void
    {
        $existing = json_encode([
            'image_intro' => 'images/own/old.jpg', 'image_intro_alt' => 'Old', 'float_intro' => 'left',
            'image_fulltext' => 'images/own/old.jpg', 'image_fulltext_alt' => 'Old', 'image_fulltext_caption' => 'By the owner',
        ]);

        $images = ArticleImages::withMainImage($existing, 'images/nova/b.jpg', 'New');

        self::assertSame('images/nova/b.jpg', $images['image_intro']);
        self::assertSame('images/nova/b.jpg', $images['image_fulltext']);
        self::assertSame('New', $images['image_intro_alt']);
        self::assertSame('left', $images['float_intro']);
        self::assertSame('By the owner', $images['image_fulltext_caption']);
    }

    public function testAnAltTextClearsNoDescriptionAndAnEmptyAltKeepsIt(): void
    {
        $existing = json_encode(['image_intro_alt_empty' => '1', 'image_fulltext_alt_empty' => '1']);

        self::assertArrayNotHasKey('image_intro_alt_empty', ArticleImages::withMainImage($existing, 'images/nova/c.jpg', 'Alt'));
        self::assertSame('1', ArticleImages::withMainImage($existing, 'images/nova/c.jpg', '')['image_fulltext_alt_empty']);
    }

    public function testUnreadableExistingSettingsStartFromNothing(): void
    {
        self::assertCount(4, ArticleImages::withMainImage('not json', 'images/nova/d.jpg', ''));
    }
}
