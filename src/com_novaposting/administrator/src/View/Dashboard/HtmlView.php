<?php

namespace InSpace\Component\NovaPosting\Administrator\View\Dashboard;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Status page. In this version it only proves install and update: it shows
 * the installed versions and the rows written by the schema files.
 */
class HtmlView extends BaseHtmlView
{
    /** @var array<string, string> */
    public array $versions = [];

    /** @var list<object> */
    public array $state = [];

    public function display($tpl = null): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->createQuery()
            ->select($db->quoteName(['element', 'manifest_cache']))
            ->from($db->quoteName('#__extensions'))
            ->whereIn($db->quoteName('element'), ['pkg_novaposting', 'com_novaposting', 'novaposting'], ParameterType::STRING);

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            $manifest = json_decode((string) $row->manifest_cache, true) ?: [];
            $this->versions[$row->element] = $manifest['version'] ?? '?';
        }

        $files = Installer::parseXMLInstallFile(JPATH_ADMINISTRATOR . '/components/com_novaposting/novaposting.xml');
        $this->versions['files on disk'] = $files['version'] ?? '?';

        $query = $db->createQuery()
            ->select($db->quoteName(['name', 'value']))
            ->from($db->quoteName('#__novaposting_state'))
            ->order($db->quoteName('name'));
        $this->state = $db->setQuery($query)->loadObjectList();

        ToolbarHelper::title(Text::_('COM_NOVAPOSTING'), 'upload');
        $this->getDocument()->getToolbar()->preferences('com_novaposting');

        parent::display($tpl);
    }
}
