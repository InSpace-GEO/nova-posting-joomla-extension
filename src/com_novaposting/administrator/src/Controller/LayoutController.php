<?php

namespace InSpace\Component\NovaPosting\Administrator\Controller;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Layout\SyncFailed;
use InSpace\Component\NovaPosting\Administrator\Core\Layout\TemplateSync;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use InSpace\Component\NovaPosting\Administrator\Joomla\DbLock;
use InSpace\Component\NovaPosting\Administrator\Joomla\Layout\Destinations;
use InSpace\Component\NovaPosting\Administrator\Joomla\Layout\LayoutProjector;
use InSpace\Component\NovaPosting\Administrator\Joomla\RunnerFactory;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\Database\DatabaseInterface;

/**
 * Creates, saves and syncs V3 layouts. Saving is local and sends nothing; only "Sync" contacts
 * posting-service, and only while the connection is enabled (the first authorised request
 * switches the site's publishing route).
 */
class LayoutController extends BaseController
{
    public function create(): void
    {
        $this->checkToken();
        $this->setRedirect(Route::_('index.php?option=com_novaposting&view=layouts', false));

        if (!$this->allowed()) {
            return;
        }

        $input = (array) $this->input->post->get('jform', [], 'array');
        $name = trim((string) ($input['name'] ?? ''));
        $type = (string) ($input['page_type'] ?? '');
        $catid = (int) ($input['catid'] ?? 0);

        if ($name === '' || !isset(LayoutProjector::PAGE_TYPES[$type]) || $catid <= 0) {
            $this->setMessage(Text::_('COM_NOVAPOSTING_LAYOUT_ERROR_CREATE'), 'error');

            return;
        }

        $settings = RunnerFactory::settings();
        $store = RunnerFactory::layoutStore();

        foreach ($store->layouts(RunnerFactory::owner($settings)) as $layout) {
            if ($layout['page_type'] === $type) {
                $this->setMessage(Text::_('COM_NOVAPOSTING_LAYOUT_ERROR_TYPE_TAKEN'), 'error');

                return;
            }
        }

        $id = $store->createLayout([
            'owner' => RunnerFactory::owner($settings), 'page_type' => $type, 'name' => mb_substr($name, 0, 255, 'UTF-8'),
            'catid' => $catid, 'example_id' => 0, 'rules' => '{}', 'instructions' => '', 'revision' => 1,
        ]);
        $this->setRedirect(Route::_('index.php?option=com_novaposting&view=layout&id=' . $id, false));
    }

    public function save(): void
    {
        $this->checkToken();
        $id = $this->input->getInt('id');
        $this->setRedirect(Route::_('index.php?option=com_novaposting&view=layout&id=' . $id, false));

        if (!$this->allowed()) {
            return;
        }

        $store = RunnerFactory::layoutStore();
        $layout = $store->layout($id);

        if ($layout === null || $layout['owner'] !== RunnerFactory::owner(RunnerFactory::settings())) {
            $this->setMessage(Text::_('COM_NOVAPOSTING_LAYOUT_ERROR_MISSING'), 'error');

            return;
        }

        $destinations = (new Destinations(Factory::getContainer()->get(DatabaseInterface::class)))->forCategory($layout['catid']);
        $posted = (array) $this->input->post->get('rules', [], 'array');
        $rules = [];

        foreach ($posted as $key => $rule) {
            $purpose = (string) ($rule['purpose'] ?? '');

            if (!isset($destinations[$key]) || $purpose === '' || $purpose === 'unmapped') {
                continue;
            }

            $rules[$key] = [
                'purpose' => $purpose,
                'label' => trim((string) ($rule['label'] ?? '')),
                'instructions' => trim((string) ($rule['instructions'] ?? '')),
                'required' => !empty($rule['required']),
            ];
        }

        $problems = LayoutProjector::problems($rules, $destinations);
        $example = $this->input->post->getInt('example_id');
        $instructions = trim((string) $this->input->post->get('instructions', '', 'raw'));

        if ($example <= 0 || !$this->exampleInCategory($example, $layout['catid'])) {
            $problems['_example'] = Text::_('COM_NOVAPOSTING_LAYOUT_ERROR_EXAMPLE');
        }

        if ($problems !== []) {
            // Shown again as entered, with the fields that need attention marked (View\Layout).
            $draft = [];

            foreach ($posted as $key => $rule) {
                if (isset($destinations[$key]) && \is_array($rule)) {
                    $draft[$key] = [
                        'purpose' => (string) ($rule['purpose'] ?? 'unmapped'),
                        'label' => trim((string) ($rule['label'] ?? '')),
                        'instructions' => (string) ($rule['instructions'] ?? ''),
                        'required' => !empty($rule['required']),
                    ];
                }
            }

            $this->app->setUserState(self::draftKey($id), [
                'rules' => $draft, 'example_id' => $example, 'instructions' => $instructions, 'problems' => $problems,
            ]);
            $this->setMessage(Text::plural('COM_NOVAPOSTING_LAYOUT_N_PROBLEMS', \count($problems)), 'error');

            return;
        }

        $this->app->setUserState(self::draftKey($id), null);

        $changed = $rules !== $layout['rules'] || $example !== $layout['example_id'] || $instructions !== (string) $layout['instructions'];

        if ($changed) {
            $store->updateLayout($id, [
                'rules' => json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'example_id' => $example,
                'instructions' => mb_substr($instructions, 0, 8000, 'UTF-8'),
                'revision' => $layout['revision'] + 1,
            ]);
        }

        $this->setMessage(Text::_($changed ? 'COM_NOVAPOSTING_LAYOUT_SAVED' : 'COM_NOVAPOSTING_LAYOUT_UNCHANGED'));
    }

    public function sync(): void
    {
        $this->checkToken();
        $id = $this->input->getInt('id');
        $this->setRedirect(Route::_('index.php?option=com_novaposting&view=layout&id=' . $id, false));

        if (!$this->allowed()) {
            return;
        }

        $settings = RunnerFactory::settings();

        if ($settings->get(Settings::ENABLED) !== '1') {
            $this->setMessage(Text::_('COM_NOVAPOSTING_LAYOUT_SYNC_DISABLED'), 'warning');

            return;
        }

        $api = RunnerFactory::api($settings);
        $store = RunnerFactory::layoutStore();
        $owner = RunnerFactory::owner($settings);
        $layout = $store->layout($id);

        if ($api === null || $layout === null || $layout['owner'] !== $owner) {
            $this->setMessage(Text::_('COM_NOVAPOSTING_LAYOUT_ERROR_MISSING'), 'error');

            return;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $destinations = (new Destinations($db))->forCategory($layout['catid']);
        $problems = LayoutProjector::problems($layout['rules'], $destinations);
        $example = LayoutProjector::capture($db, $layout['example_id'], $destinations);

        if ($problems !== [] || $example === null) {
            $this->setMessage(implode(' ', $problems ?: [Text::_('COM_NOVAPOSTING_LAYOUT_ERROR_EXAMPLE')]), 'error');

            return;
        }

        $app = Factory::getApplication();
        $lock = new DbLock($db, mb_substr($app->get('db') . '.' . $app->get('dbprefix') . 'novaposting_sync', 0, 64));

        if (!$lock->acquire()) {
            $this->setMessage(Text::_('COM_NOVAPOSTING_LAYOUT_SYNC_BUSY'), 'warning');

            return;
        }

        try {
            $result = (new TemplateSync($api, $store, RunnerFactory::validator(), $owner))
                ->run($id, LayoutProjector::project($layout, $destinations, $example));
            $this->setMessage(Text::sprintf('COM_NOVAPOSTING_LAYOUT_SYNCED', $result['template_revision']));
        } catch (SyncFailed $failure) {
            RunnerFactory::log('layout sync failed ' . $failure->reason);
            $this->setMessage($failure->getMessage(), 'error');
        } finally {
            $lock->release();
        }
    }

    /** User-state key of a layout's unsaved form, kept after a failed save. */
    public static function draftKey(int $id): string
    {
        return 'com_novaposting.layout.' . $id . '.draft';
    }

    private function allowed(): bool
    {
        if ($this->app->getIdentity()->authorise('core.admin', 'com_novaposting')) {
            return true;
        }

        $this->setMessage(Text::_('JERROR_ALERTNOAUTHOR'), 'error');

        return false;
    }

    private function exampleInCategory(int $articleId, int $catid): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()->select('1')->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')->where($db->quoteName('catid') . ' = :catid')
            ->where($db->quoteName('state') . ' IN (0, 1)')
            ->bind(':id', $articleId, \Joomla\Database\ParameterType::INTEGER)
            ->bind(':catid', $catid, \Joomla\Database\ParameterType::INTEGER);

        return $db->setQuery($query)->loadResult() !== null;
    }
}
