<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Api\CurlTransport;
use InSpace\Component\NovaPosting\Administrator\Core\Api\PostingApi;
use InSpace\Component\NovaPosting\Administrator\Core\Contract\SchemaValidator;
use InSpace\Component\NovaPosting\Administrator\Core\Delivery\SnapshotReader;
use InSpace\Component\NovaPosting\Administrator\Core\Event\EventBuilder;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\WriterRegistry;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\PassResult;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\PassRunner;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\SystemClock;
use InSpace\Component\NovaPosting\Administrator\Core\Trigger\Backstop;
use InSpace\Component\NovaPosting\Administrator\Joomla\Layout\DbLayoutStore;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;

/** Wires the connector from the site's stored settings. Building it never contacts posting-service. */
final class RunnerFactory
{
    public const ADMIN_PATH = JPATH_ADMINISTRATOR . '/components/com_novaposting';

    public static function settings(): Settings
    {
        $app = Factory::getApplication();

        return new DbSettings(Factory::getContainer()->get(DatabaseInterface::class), new SecretBox((string) $app->get('secret')));
    }

    public static function backstop(): Backstop
    {
        return new Backstop(self::settings(), new DbStore(Factory::getContainer()->get(DatabaseInterface::class)));
    }

    /** One pass, under the site-wide lock. $trigger names the caller in the last-run summary. */
    public static function runPass(string $trigger, int $budgetSeconds): PassResult
    {
        return self::runner($budgetSeconds)->run($trigger);
    }

    public static function runner(int $budgetSeconds): PassRunner
    {
        self::registerLogger();

        /** @var CMSApplicationInterface $app */
        $app = Factory::getApplication();
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $settings = self::settings();
        $validator = self::validator();
        $api = self::api($settings);
        $clock = new SystemClock();

        return new PassRunner(
            $settings,
            new DbStore($db),
            new DbLock($db, mb_substr($app->get('db') . '.' . $app->get('dbprefix') . 'novaposting_pass', 0, 64)),
            $clock,
            $api,
            new SnapshotReader($validator),
            $validator,
            new EventBuilder($validator),
            new WriterRegistry(['*' => new ArticleWriter($app, $db, $settings, static fn (): \DateTimeImmutable => $clock->now(), self::layoutStore(), self::owner($settings))]),
            $budgetSeconds,
            static function (string $what, array $context): void {
                self::log($what . ' ' . json_encode($context, JSON_UNESCAPED_SLASHES), $what === 'held' || $what === 'pass_error' ? Log::WARNING : Log::INFO);
            },
        );
    }

    /**
     * Best effort: a log file the web server cannot write (for example one a cron job created as
     * another user) must never fail a pass or the webhook.
     */
    public static function log(string $message, int $priority = Log::INFO): void
    {
        self::registerLogger();

        try {
            Log::add($message, $priority, 'novaposting');
        } catch (\Throwable $e) {
            // Nothing else to do: the pass result is still stored in the settings table.
        }
    }

    /** Pass notes (identifiers only, never content or secrets) go to administrator/logs/novaposting.php. */
    private static function registerLogger(): void
    {
        static $registered = false;

        if (!$registered) {
            Log::addLogger(['text_file' => 'novaposting.php'], Log::ALL, ['novaposting']);
            $registered = true;
        }
    }

    /** The posting-service client, or null while the connection is incomplete. */
    public static function api(Settings $settings): ?PostingApi
    {
        $base = (string) $settings->get(Settings::API_BASE);
        $token = (string) $settings->get(Settings::TOKEN);
        $site = (string) $settings->get(Settings::SITE_ID);

        return ($base !== '' && $token !== '' && $site !== '' && self::acceptableBase($base))
            ? new PostingApi(new CurlTransport(self::allowHttp()), $base, $site, $token, self::version())
            : null;
    }

    public static function validator(): SchemaValidator
    {
        return SchemaValidator::fromFile(self::ADMIN_PATH . '/contract.json');
    }

    public static function layoutStore(): DbLayoutStore
    {
        $clock = new SystemClock();

        return new DbLayoutStore(Factory::getContainer()->get(DatabaseInterface::class), static fn (): \DateTimeImmutable => $clock->now());
    }

    /**
     * Layouts and frozen revisions belong to one connection (service address and site ID), so
     * switching NOVA environments never applies another environment's template revisions.
     */
    public static function owner(Settings $settings): string
    {
        return hash('sha256', json_encode([(string) $settings->get(Settings::API_BASE), strtolower((string) $settings->get(Settings::SITE_ID))]));
    }

    /** The installed package version, sent as X-Nova-Plugin-Version (bare semver). */
    public static function version(): string
    {
        $manifest = Installer::parseXMLInstallFile(self::ADMIN_PATH . '/novaposting.xml');

        return \is_array($manifest) && \is_string($manifest['version'] ?? null) ? $manifest['version'] : '0.0.0';
    }

    /**
     * Plain-HTTP API addresses are refused unless the web server sets NOVA_POSTING_ALLOW_HTTP=1.
     * Only the Docker test sites in this repository do.
     */
    public static function allowHttp(): bool
    {
        return getenv('NOVA_POSTING_ALLOW_HTTP') === '1';
    }

    public static function acceptableBase(string $base): bool
    {
        $pattern = self::allowHttp() ? '#^https?://[^/?\#@\s]+$#D' : '#^https://[^/?\#@\s]+$#D';

        return preg_match($pattern, $base) === 1;
    }
}
