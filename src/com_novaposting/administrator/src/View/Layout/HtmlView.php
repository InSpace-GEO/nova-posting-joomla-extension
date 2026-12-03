<?php

namespace InSpace\Component\NovaPosting\Administrator\View\Layout;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Controller\LayoutController;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use InSpace\Component\NovaPosting\Administrator\Joomla\Layout\Destinations;
use InSpace\Component\NovaPosting\Administrator\Joomla\Layout\LayoutProjector;
use InSpace\Component\NovaPosting\Administrator\Joomla\RunnerFactory;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Edits one layout: the example article, then per destination its purpose, instructions and
 * whether a value is required. Saving is local; Sync registers the saved revision with NOVA.
 */
class HtmlView extends BaseHtmlView
{
    /** @var array<string, mixed>|null */
    public ?array $layout = null;

    /** @var array<string, array<string, mixed>> */
    public array $destinations = [];

    /** @var array<int, string> article id => title, in the layout's category */
    public array $examples = [];

    /** @var array<string, string> the example's current content per destination */
    public array $exampleValues = [];

    public bool $enabled = false;

    /** @var array<string, string> problems of a failed save, by destination key ('_example', '_layout') */
    public array $problems = [];

    public function display($tpl = null): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $settings = RunnerFactory::settings();
        $layout = RunnerFactory::layoutStore()->layout(Factory::getApplication()->getInput()->getInt('id'));

        if ($layout !== null && $layout['owner'] === RunnerFactory::owner($settings)) {
            // After a failed save, show the form as it was submitted, with its problems. The draft stays
            // for the session (a refresh keeps it) until a save succeeds.
            $app = Factory::getApplication();
            $draft = $app->getUserState(LayoutController::draftKey($layout['id']));

            if (\is_array($draft)) {
                $layout['rules'] = $draft['rules'];
                $layout['example_id'] = (int) $draft['example_id'];
                $layout['instructions'] = (string) $draft['instructions'];
                $this->problems = $draft['problems'];
            }

            $this->layout = $layout;
            $this->destinations = (new Destinations($db))->forCategory($layout['catid']);
            $catid = $layout['catid'];
            $query = $db->createQuery()->select($db->quoteName(['id', 'title']))->from($db->quoteName('#__content'))
                ->where($db->quoteName('catid') . ' = :catid')->where($db->quoteName('state') . ' IN (0, 1)')
                ->bind(':catid', $catid, ParameterType::INTEGER)
                ->order($db->quoteName('title'))->setLimit(200);
            $this->examples = $db->setQuery($query)->loadAssocList('id', 'title');
            $captured = $layout['example_id'] > 0 ? LayoutProjector::capture($db, $layout['example_id'], $this->destinations) : null;
            $this->exampleValues = $captured['values'] ?? [];
        }

        $this->enabled = $settings->get(Settings::ENABLED) === '1';

        ToolbarHelper::title(Text::_('COM_NOVAPOSTING_LAYOUT') . ($this->layout ? ': ' . $this->layout['name'] : ''), 'list');
        $this->getDocument()->getToolbar()->link('COM_NOVAPOSTING_LAYOUTS', 'index.php?option=com_novaposting&view=layouts')->icon('icon-arrow-left');

        parent::display($tpl);
    }
}
