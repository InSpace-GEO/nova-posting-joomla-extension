<?php

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \InSpace\Component\NovaPosting\Administrator\View\Layouts\HtmlView $this */
?>
<div class="card mb-3">
    <div class="card-body">
        <p><?php echo Text::_('COM_NOVAPOSTING_LAYOUTS_INTRO'); ?></p>
        <?php if ($this->layouts === []) : ?>
            <p><?php echo Text::_('COM_NOVAPOSTING_LAYOUTS_NONE'); ?></p>
        <?php else : ?>
            <table class="table" id="novaposting-layouts">
                <thead><tr>
                    <th><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_NAME'); ?></th>
                    <th><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_PAGE_TYPE'); ?></th>
                    <th><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_STATUS'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($this->layouts as $layout) : ?>
                    <tr>
                        <td><a href="<?php echo Route::_('index.php?option=com_novaposting&view=layout&id=' . (int) $layout['id']); ?>"><?php echo $this->escape($layout['name']); ?></a></td>
                        <td><?php echo $this->escape($this->pageTypes[$layout['page_type']] ?? $layout['page_type']); ?></td>
                        <td>
                            <?php if ($layout['synced_revision'] === null) : ?>
                                <?php echo Text::_('COM_NOVAPOSTING_LAYOUT_NOT_SYNCED'); ?>
                            <?php elseif ($layout['synced_revision'] !== $layout['revision']) : ?>
                                <?php echo Text::_('COM_NOVAPOSTING_LAYOUT_CHANGED'); ?>
                            <?php else : ?>
                                <?php echo Text::sprintf('COM_NOVAPOSTING_LAYOUT_IN_SYNC', (int) $layout['template_revision']); ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
<form action="<?php echo Route::_('index.php?option=com_novaposting'); ?>" method="post" id="novaposting-new-layout" class="card mb-3">
    <div class="card-body">
        <h2 class="card-title h4"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_NEW'); ?></h2>
        <div class="mb-3">
            <label class="form-label" for="jform_name"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_NAME'); ?></label>
            <input class="form-control" type="text" name="jform[name]" id="jform_name" maxlength="255" required>
        </div>
        <div class="mb-3">
            <label class="form-label" for="jform_page_type"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_PAGE_TYPE'); ?></label>
            <select class="form-select" name="jform[page_type]" id="jform_page_type">
                <?php foreach ($this->pageTypes as $value => $label) : ?>
                    <option value="<?php echo $this->escape($value); ?>"><?php echo $this->escape($label); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php echo $this->form->renderField('catid'); ?>
        <input type="hidden" name="task" value="layout.create">
        <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_CREATE'); ?></button>
        <?php echo HTMLHelper::_('form.token'); ?>
    </div>
</form>
