<?php

namespace InSpace\Component\NovaPosting\Administrator\Controller;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Contract\Uuid;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\PassRunner;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use InSpace\Component\NovaPosting\Administrator\Joomla\RunnerFactory;
use InSpace\Component\NovaPosting\Administrator\Joomla\SecretBox;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

/**
 * Saves the connection (never contacting posting-service) and runs "Check deliveries".
 * A connector's first authorised request permanently switches the site's publishing route to
 * this extension, so nothing is sent until an administrator turns Enabled on.
 */
class ConnectionController extends BaseController
{
    /** User-state key of the connection form's unsaved values, kept after a failed save. */
    public const DRAFT = 'com_novaposting.connection.draft';

    private const KEYS = [Settings::API_BASE, Settings::SITE_ID, Settings::CATEGORY_ID, Settings::AUTHOR_ID, Settings::DRAFT_ONLY];

    public function save(): void
    {
        $this->checkToken();
        $this->setRedirect(Route::_('index.php?option=com_novaposting', false));

        if (!$this->app->getIdentity()->authorise('core.admin', 'com_novaposting')) {
            $this->setMessage(Text::_('JERROR_ALERTNOAUTHOR'), 'error');

            return;
        }

        if (!SecretBox::available()) {
            $this->setMessage(Text::_('COM_NOVAPOSTING_ERROR_NO_SODIUM'), 'error');

            return;
        }

        $input = (array) $this->input->post->get('jform', [], 'array');
        $settings = RunnerFactory::settings();
        $values = [
            Settings::API_BASE => rtrim(trim((string) ($input['api_base'] ?? '')), '/'),
            Settings::SITE_ID => strtolower(trim((string) ($input['site_id'] ?? ''))),
            Settings::CATEGORY_ID => (string) (int) ($input['category_id'] ?? 0),
            Settings::AUTHOR_ID => (string) (int) ($input['author_id'] ?? 0),
            Settings::DRAFT_ONLY => ($input['draft_only'] ?? '0') === '1' ? '1' : '0',
        ];
        $token = trim((string) ($input['token'] ?? ''));
        $secret = trim((string) ($input['webhook_secret'] ?? ''));
        $enabled = ($input['enabled'] ?? '0') === '1';
        $errors = [];

        if ($values[Settings::API_BASE] !== '' && !RunnerFactory::acceptableBase($values[Settings::API_BASE])) {
            $errors[] = Text::_('COM_NOVAPOSTING_ERROR_API_BASE');
        }

        if ($values[Settings::SITE_ID] !== '' && !Uuid::isValid($values[Settings::SITE_ID])) {
            $errors[] = Text::_('COM_NOVAPOSTING_ERROR_SITE_ID');
        }

        $haveToken = $token !== '' || (string) $settings->get(Settings::TOKEN) !== '';
        $haveSecret = $secret !== '' || (string) $settings->get(Settings::WEBHOOK_SECRET) !== '';

        $invalid = [];

        if ($values[Settings::API_BASE] !== '' && !RunnerFactory::acceptableBase($values[Settings::API_BASE])) {
            $invalid[] = 'api_base';
        }

        if ($values[Settings::SITE_ID] !== '' && !Uuid::isValid($values[Settings::SITE_ID])) {
            $invalid[] = 'site_id';
        }

        if ($enabled && ($values[Settings::API_BASE] === '' || $values[Settings::SITE_ID] === '' || !$haveToken || !$haveSecret || $values[Settings::CATEGORY_ID] === '0')) {
            $errors[] = Text::_('COM_NOVAPOSTING_ERROR_ENABLE_INCOMPLETE');
            $missing = [
                'api_base' => $values[Settings::API_BASE] === '', 'site_id' => $values[Settings::SITE_ID] === '',
                'token' => !$haveToken, 'webhook_secret' => !$haveSecret, 'category_id' => $values[Settings::CATEGORY_ID] === '0',
            ];
            $invalid = array_merge($invalid, array_keys(array_filter($missing)));
        }

        if ($errors !== []) {
            // Shown again as entered (never the token or secret), with the fields that need attention marked.
            $this->app->setUserState(self::DRAFT, [
                'values' => [
                    'enabled' => $enabled ? '1' : '0', 'api_base' => $values[Settings::API_BASE], 'site_id' => $values[Settings::SITE_ID],
                    'category_id' => $values[Settings::CATEGORY_ID], 'author_id' => $values[Settings::AUTHOR_ID], 'draft_only' => $values[Settings::DRAFT_ONLY],
                ],
                'invalid' => array_values(array_unique($invalid)),
            ]);
            $this->setMessage(implode(' ', $errors), 'error');

            return;
        }

        $this->app->setUserState(self::DRAFT, null);

        // A different service or site starts a new feed: its checkpoint and pause state do not carry over.
        if ($values[Settings::API_BASE] !== (string) $settings->get(Settings::API_BASE) || $values[Settings::SITE_ID] !== (string) $settings->get(Settings::SITE_ID)) {
            foreach ([Settings::CURSOR, Settings::PAUSED_UNTIL, Settings::AUTH_FAILED_AT, Settings::WAKE_GENERATION, Settings::CONSUMED_GENERATION] as $key) {
                $settings->set($key, null);
            }
        }

        foreach (self::KEYS as $key) {
            $settings->set($key, $values[$key]);
        }

        if ($token !== '') {
            $settings->set(Settings::TOKEN, $token);
            $settings->set(Settings::AUTH_FAILED_AT, null);
        }

        if ($secret !== '') {
            $settings->set(Settings::WEBHOOK_SECRET, $secret);
        }

        $settings->set(Settings::ENABLED, $enabled ? '1' : '0');
        $this->setMessage(Text::_('COM_NOVAPOSTING_SAVED'));
    }

    public function check(): void
    {
        $this->checkToken();
        $this->setRedirect(Route::_('index.php?option=com_novaposting', false));

        if (!$this->app->getIdentity()->authorise('core.manage', 'com_novaposting')) {
            $this->setMessage(Text::_('JERROR_ALERTNOAUTHOR'), 'error');

            return;
        }

        $settings = RunnerFactory::settings();

        if ($settings->get(Settings::ENABLED) !== '1') {
            $this->setMessage(Text::_('COM_NOVAPOSTING_CHECK_DISABLED'), 'warning');

            return;
        }

        PassRunner::signalWake($settings);
        $result = RunnerFactory::runPass('admin', 25)->toArray();
        $this->setMessage(Text::sprintf(
            'COM_NOVAPOSTING_CHECK_RESULT',
            $result['status'],
            $result['discovered'],
            $result['published'],
            $result['failed'],
            $result['held']
        ), \in_array($result['status'], ['completed', 'busy'], true) ? 'message' : 'warning');
    }
}
