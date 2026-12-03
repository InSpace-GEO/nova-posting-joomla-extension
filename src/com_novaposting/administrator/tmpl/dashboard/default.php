<?php

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Text;

/** @var \InSpace\Component\NovaPosting\Administrator\View\Dashboard\HtmlView $this */

$siteId = ComponentHelper::getParams('com_novaposting')->get('site_id', '');
?>
<div class="card mb-3">
    <div class="card-body">
        <h2 class="card-title"><?php echo Text::_('COM_NOVAPOSTING_DASHBOARD_HEADING'); ?></h2>
        <p><?php echo Text::_('COM_NOVAPOSTING_DASHBOARD_INTRO'); ?></p>
        <table class="table" id="novaposting-versions">
            <tbody>
            <?php foreach ($this->versions as $name => $version) : ?>
                <tr><th scope="row"><?php echo $this->escape($name); ?></th><td><?php echo $this->escape($version); ?></td></tr>
            <?php endforeach; ?>
                <tr><th scope="row">Joomla</th><td><?php echo $this->escape(JVERSION); ?></td></tr>
                <tr><th scope="row">PHP</th><td><?php echo $this->escape(PHP_VERSION); ?></td></tr>
                <tr><th scope="row"><?php echo Text::_('COM_NOVAPOSTING_FIELD_SITE_ID_LABEL'); ?></th><td id="novaposting-site-id"><?php echo $this->escape($siteId); ?></td></tr>
            </tbody>
        </table>
        <h3><?php echo Text::_('COM_NOVAPOSTING_DASHBOARD_SCHEMA'); ?></h3>
        <table class="table" id="novaposting-state">
            <tbody>
            <?php foreach ($this->state as $row) : ?>
                <tr><th scope="row"><?php echo $this->escape($row->name); ?></th><td><?php echo $this->escape($row->value); ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
