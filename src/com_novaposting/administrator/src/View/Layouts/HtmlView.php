<?php

namespace InSpace\Component\NovaPosting\Administrator\View\Layouts;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Joomla\Layout\LayoutProjector;
use InSpace\Component\NovaPosting\Administrator\Joomla\RunnerFactory;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;

/** The V3 layouts of the current NOVA connection, one per NOVA content type. */
class HtmlView extends BaseHtmlView
{
    /** @var list<array<string, mixed>> */
    public array $layouts = [];

    /** @var array<string, string> */
    public array $pageTypes = LayoutProjector::PAGE_TYPES;

    public Form $form;

    public function display($tpl = null): void
    {
        $this->layouts = RunnerFactory::layoutStore()->layouts(RunnerFactory::owner(RunnerFactory::settings()));
        $this->form = Factory::getContainer()->get(FormFactoryInterface::class)->createForm('com_novaposting.newlayout', ['control' => 'jform']);
        $this->form->load('<form><field name="catid" type="category" extension="com_content" published="1" label="COM_NOVAPOSTING_FIELD_CATEGORY_LABEL" required="true"><option value="">JSELECT</option></field></form>');

        ToolbarHelper::title(Text::_('COM_NOVAPOSTING_LAYOUTS'), 'list');
        $this->getDocument()->getToolbar()->link('COM_NOVAPOSTING_BACK_TO_CONNECTION', 'index.php?option=com_novaposting')->icon('icon-arrow-left');

        parent::display($tpl);
    }
}
