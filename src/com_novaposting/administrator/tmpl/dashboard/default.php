<?php

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \InSpace\Component\NovaPosting\Administrator\View\Dashboard\HtmlView $this */

$summary = $this->status['last_run_summary'] !== null ? json_decode((string) $this->status['last_run_summary'], true) : null;
$this->getDocument()->getWebAssetManager()->addInlineStyle(
    '#novaposting-status,#novaposting-deliveries{table-layout:fixed;width:100%}'
    . '#novaposting-status th{width:9rem}#novaposting-status td,#novaposting-deliveries td{overflow-wrap:anywhere}'
);
?>
<div class="row">
    <div class="col-lg-7">
        <form action="<?php echo Route::_('index.php?option=com_novaposting'); ?>" method="post" name="adminForm" id="novaposting-connection" autocomplete="off">
            <div class="card mb-3">
                <div class="card-body">
                    <h2 class="card-title h4"><?php echo Text::_('COM_NOVAPOSTING_FIELDSET_CONNECTION'); ?></h2>
                    <p><?php echo Text::_('COM_NOVAPOSTING_CONNECTION_INTRO'); ?></p>
                    <?php echo $this->form->renderFieldset('connection'); ?>
                    <p class="small">
                        <?php echo Text::_('COM_NOVAPOSTING_FIELD_TOKEN_LABEL'); ?>:
                        <strong><?php echo Text::_($this->tokenStored ? 'COM_NOVAPOSTING_STORED' : 'COM_NOVAPOSTING_NOT_SET'); ?></strong> ·
                        <?php echo Text::_('COM_NOVAPOSTING_FIELD_WEBHOOK_SECRET_LABEL'); ?>:
                        <strong><?php echo Text::_($this->secretStored ? 'COM_NOVAPOSTING_STORED' : 'COM_NOVAPOSTING_NOT_SET'); ?></strong>
                    </p>
                </div>
            </div>
            <div class="card mb-3">
                <div class="card-body">
                    <h2 class="card-title h4"><?php echo Text::_('COM_NOVAPOSTING_FIELDSET_PUBLISHING'); ?></h2>
                    <?php echo $this->form->renderFieldset('publishing'); ?>
                </div>
            </div>
            <input type="hidden" name="task" value="connection.save">
            <button type="submit" class="btn btn-primary"><?php echo Text::_('JAPPLY'); ?></button>
            <?php echo HTMLHelper::_('form.token'); ?>
        </form>
    </div>
    <div class="col-lg-5">
        <p><a class="btn btn-outline-primary" id="novaposting-layouts-link" href="<?php echo Route::_('index.php?option=com_novaposting&view=layouts'); ?>"><?php echo Text::_('COM_NOVAPOSTING_LAYOUTS_LINK'); ?></a></p>
        <div class="card mb-3">
            <div class="card-body">
                <h2 class="card-title h4"><?php echo Text::_('COM_NOVAPOSTING_WEBHOOK_HEADING'); ?></h2>
                <p><?php echo Text::_('COM_NOVAPOSTING_WEBHOOK_INTRO'); ?></p>
                <input type="text" readonly class="form-control" id="novaposting-webhook-url" value="<?php echo $this->escape($this->webhookUrl); ?>">
            </div>
        </div>
        <div class="card mb-3">
            <div class="card-body">
                <h2 class="card-title h4"><?php echo Text::_('COM_NOVAPOSTING_STATUS_HEADING'); ?></h2>
                <?php if ($this->task === null || (int) $this->task['state'] !== 1) : ?>
                    <div class="alert alert-warning"><?php echo Text::_('COM_NOVAPOSTING_TASK_MISSING'); ?></div>
                <?php endif; ?>
                <?php if ($this->status['auth_failed_at'] !== null) : ?>
                    <div class="alert alert-danger"><?php echo Text::sprintf('COM_NOVAPOSTING_AUTH_FAILED', $this->escape((string) $this->status['auth_failed_at'])); ?></div>
                <?php endif; ?>
                <table class="table table-sm" id="novaposting-status">
                    <tbody>
                        <tr><th scope="row"><?php echo Text::_('COM_NOVAPOSTING_VERSION'); ?></th><td><?php echo $this->escape($this->version); ?></td></tr>
                        <tr><th scope="row"><?php echo Text::_('COM_NOVAPOSTING_LAST_RUN'); ?></th><td><?php echo $this->escape((string) ($this->status['last_run_at'] ?? '-')); ?> UTC</td></tr>
                        <tr><th scope="row"><?php echo Text::_('COM_NOVAPOSTING_LAST_RESULT'); ?></th><td id="novaposting-last-result">
                            <?php if (\is_array($summary)) : ?>
                                <?php echo Text::sprintf('COM_NOVAPOSTING_SUMMARY_STATUS', $this->escape((string) ($summary['status'] ?? '')), $this->escape((string) ($summary['trigger'] ?? ''))); ?><br>
                                <?php echo Text::sprintf('COM_NOVAPOSTING_SUMMARY_COUNTS', (int) ($summary['discovered'] ?? 0), (int) ($summary['published'] ?? 0), (int) ($summary['failed'] ?? 0), (int) ($summary['held'] ?? 0)); ?>
                                <?php if (($summary['message'] ?? '') !== '') : ?><br><span class="text-muted"><?php echo $this->escape((string) $summary['message']); ?></span><?php endif; ?>
                            <?php else : ?>-<?php endif; ?>
                        </td></tr>
                        <tr><th scope="row"><?php echo Text::_('COM_NOVAPOSTING_WAKE_PENDING'); ?></th><td><?php echo Text::_($this->status['wake_pending'] === '1' ? 'JYES' : 'JNO'); ?></td></tr>
                        <?php if ($this->status['paused_until'] !== null) : ?>
                            <tr><th scope="row"><?php echo Text::_('COM_NOVAPOSTING_PAUSED_UNTIL'); ?></th><td><?php echo $this->escape((string) $this->status['paused_until']); ?> UTC</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
                <form action="<?php echo Route::_('index.php?option=com_novaposting'); ?>" method="post" id="novaposting-check">
                    <input type="hidden" name="task" value="connection.check">
                    <button type="submit" class="btn btn-secondary"><?php echo Text::_('COM_NOVAPOSTING_CHECK_BUTTON'); ?></button>
                    <?php echo HTMLHelper::_('form.token'); ?>
                </form>
            </div>
        </div>
    </div>
</div>
<div class="card mb-3">
    <div class="card-body">
        <h2 class="card-title h4"><?php echo Text::_('COM_NOVAPOSTING_DELIVERIES_HEADING'); ?></h2>
        <?php if ($this->deliveries === []) : ?>
            <p><?php echo Text::_('COM_NOVAPOSTING_DELIVERIES_NONE'); ?></p>
        <?php else : ?>
            <table class="table table-sm" id="novaposting-deliveries">
                <thead><tr><th style="width:40%">ID</th><th><?php echo Text::_('JSTATUS'); ?></th><th><?php echo Text::_('COM_NOVAPOSTING_REASON'); ?></th><th><?php echo Text::_('COM_NOVAPOSTING_UPDATED'); ?></th></tr></thead>
                <tbody>
                <?php foreach ($this->deliveries as $row) : ?>
                    <tr>
                        <td><code><?php echo $this->escape((string) $row['delivery_id']); ?></code></td>
                        <td><?php echo $this->escape((string) $row['state']); ?></td>
                        <td><?php echo $this->escape((string) ($row['reason'] ?? '')); ?></td>
                        <td><?php echo $this->escape((string) $row['updated_at']); ?> UTC</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
