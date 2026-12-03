<?php

namespace InSpace\Component\NovaPosting\Administrator\View\Dashboard;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Controller\ConnectionController;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\PassRunner;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use InSpace\Component\NovaPosting\Administrator\Joomla\DbStore;
use InSpace\Component\NovaPosting\Administrator\Joomla\RunnerFactory;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

/** The connection form and the connector's status: last pass, pending work and recent deliveries. */
class HtmlView extends BaseHtmlView
{
    public Form $form;

    public string $webhookUrl = '';

    public string $version = '';

    /** @var array<string, string|null> */
    public array $status = [];

    /** @var list<array<string, mixed>> */
    public array $deliveries = [];

    /** @var array<string, mixed>|null the backstop's Scheduled Task, if one exists */
    public ?array $task = null;

    public bool $tokenStored = false;

    public bool $secretStored = false;

    public function display($tpl = null): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $settings = RunnerFactory::settings();

        $this->form = Factory::getContainer()->get(FormFactoryInterface::class)->createForm('com_novaposting.connection', ['control' => 'jform']);
        $this->form->loadFile(JPATH_ADMINISTRATOR . '/components/com_novaposting/forms/connection.xml');
        $this->form->bind([
            'enabled' => $settings->get(Settings::ENABLED) ?? '0',
            'api_base' => $settings->get(Settings::API_BASE) ?? '',
            'site_id' => $settings->get(Settings::SITE_ID) ?? '',
            'category_id' => $settings->get(Settings::CATEGORY_ID) ?? '',
            'author_id' => $settings->get(Settings::AUTHOR_ID) ?? '',
            'draft_only' => $settings->get(Settings::DRAFT_ONLY) ?? '0',
        ]);
        // After a failed save, show the form as it was submitted and mark the fields that need attention.
        // The draft stays for the session (a refresh keeps it) until a save succeeds.
        $app = Factory::getApplication();
        $draft = $app->getUserState(ConnectionController::DRAFT);

        if (\is_array($draft)) {
            $this->form->bind($draft['values']);

            foreach ($draft['invalid'] as $name) {
                $this->form->setFieldAttribute($name, 'class', 'is-invalid');
            }
        }

        $this->tokenStored = (string) $settings->get(Settings::TOKEN) !== '';
        $this->secretStored = (string) $settings->get(Settings::WEBHOOK_SECRET) !== '';
        $this->webhookUrl = Uri::root() . 'index.php?option=com_ajax&group=task&plugin=novaposting&format=raw';
        $this->version = RunnerFactory::version();
        $this->status = [
            'last_run_at' => $settings->get(Settings::LAST_RUN_AT),
            'last_run_summary' => $settings->get(Settings::LAST_RUN_SUMMARY),
            'wake_pending' => PassRunner::wakePending($settings) ? '1' : '0',
            'paused_until' => $settings->get(Settings::PAUSED_UNTIL),
            'auth_failed_at' => $settings->get(Settings::AUTH_FAILED_AT),
        ];
        $this->deliveries = (new DbStore($db))->recentDeliveries(20);

        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'state', 'next_execution', 'last_execution', 'last_exit_code']))
            ->from($db->quoteName('#__scheduler_tasks'))
            ->where($db->quoteName('type') . " = 'novaposting.pull'")
            ->where($db->quoteName('state') . ' >= 0')
            ->order($db->quoteName('id'))
            ->setLimit(1);
        $task = $db->setQuery($query)->loadAssoc();
        $this->task = \is_array($task) ? $task : null;

        ToolbarHelper::title(Text::_('COM_NOVAPOSTING'), 'upload');
        $this->getDocument()->getToolbar()->preferences('com_novaposting');

        parent::display($tpl);
    }
}
