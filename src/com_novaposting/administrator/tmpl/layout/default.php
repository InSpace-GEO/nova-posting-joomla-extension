<?php

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Joomla\Layout\Destinations;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \InSpace\Component\NovaPosting\Administrator\View\Layout\HtmlView $this */

if ($this->layout === null) {
    echo '<div class="alert alert-warning">' . Text::_('COM_NOVAPOSTING_LAYOUT_ERROR_MISSING') . '</div>';

    return;
}

$layout = $this->layout;
$preview = static fn (string $value): string => mb_strimwidth(trim(strip_tags($value)), 0, 90, '…', 'UTF-8');
$problems = $this->problems;
$invalid = static fn (string $key): string => isset($problems[$key]) ? ' is-invalid' : '';
$this->getDocument()->getWebAssetManager()->addInlineStyle('#novaposting-rules [data-destination]{overflow-wrap:anywhere;margin-left:0;margin-right:0}');
?>
<?php if (isset($this->problems['_layout'])) : ?>
    <div class="alert alert-danger"><?php echo $this->escape($this->problems['_layout']); ?></div>
<?php endif; ?>
<form action="<?php echo Route::_('index.php?option=com_novaposting'); ?>" method="post" id="novaposting-layout">
    <div class="card mb-3">
        <div class="card-body">
            <p><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_INTRO'); ?></p>
            <div class="mb-3">
                <label class="form-label" for="example_id"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_EXAMPLE'); ?></label>
                <select class="form-select<?php echo $invalid('_example'); ?>" name="example_id" id="example_id">
                    <option value="0"><?php echo Text::_('JSELECT'); ?></option>
                    <?php foreach ($this->examples as $id => $title) : ?>
                        <option value="<?php echo (int) $id; ?>"<?php echo (int) $id === $layout['example_id'] ? ' selected' : ''; ?>><?php echo $this->escape($title); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($this->problems['_example'])) : ?>
                    <div class="invalid-feedback d-block"><?php echo $this->escape($this->problems['_example']); ?></div>
                <?php endif; ?>
                <div class="form-text"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_EXAMPLE_DESC'); ?></div>
            </div>
            <div id="novaposting-rules" class="mb-3">
                <div class="row g-2 fw-bold border-bottom pb-2 d-none d-lg-flex">
                    <div class="col-lg-4"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_DESTINATION'); ?></div>
                    <div class="col-lg-4"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_PURPOSE'); ?></div>
                    <div class="col-lg-4"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_INSTRUCTIONS'); ?></div>
                </div>
                <?php foreach ($this->destinations as $key => $destination) :
                    $rule = $layout['rules'][$key] ?? [];
                    $purpose = (string) ($rule['purpose'] ?? 'unmapped');
                    $name = 'rules[' . $this->escape($key) . ']';
                    $id = 'rule-' . preg_replace('/[^a-z0-9]+/', '-', $key);
                    ?>
                    <div class="row g-2 py-2 border-bottom<?php echo isset($this->problems[$key]) ? ' border border-danger rounded' : ''; ?>" data-destination="<?php echo $this->escape($key); ?>">
                        <div class="col-12 col-lg-4">
                            <label class="fw-bold" for="<?php echo $id; ?>"><?php echo $this->escape($destination['label']); ?></label>
                            <div class="small text-muted"><?php echo $this->escape($destination['value_type']); ?><?php echo $destination['optional'] ? '' : ' · ' . Text::_('COM_NOVAPOSTING_LAYOUT_REQUIRED_NATIVE'); ?></div>
                            <?php if (($this->exampleValues[$key] ?? '') !== '') : ?>
                                <div class="small"><?php echo $this->escape($preview($this->exampleValues[$key])); ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="col-12 col-md-6 col-lg-4">
                            <span class="d-lg-none small text-muted"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_PURPOSE'); ?></span>
                            <select class="form-select<?php echo $invalid($key); ?>" id="<?php echo $id; ?>" name="<?php echo $name; ?>[purpose]">
                                <option value="unmapped"<?php echo $purpose === 'unmapped' ? ' selected' : ''; ?>><?php echo Text::_('COM_NOVAPOSTING_PURPOSE_KEEP'); ?></option>
                                <?php if ($destination['optional']) : ?>
                                    <option value="omit"<?php echo $purpose === 'omit' ? ' selected' : ''; ?>><?php echo Text::_('COM_NOVAPOSTING_PURPOSE_OMIT'); ?></option>
                                <?php endif; ?>
                                <?php foreach (Destinations::purposes($destination['value_type']) as $value => $label) : ?>
                                    <option value="<?php echo $this->escape($value); ?>"<?php echo $purpose === $value ? ' selected' : ''; ?>><?php echo $this->escape($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input class="form-control mt-1" type="text" name="<?php echo $name; ?>[label]" maxlength="200" placeholder="<?php echo Text::_('COM_NOVAPOSTING_LAYOUT_CUSTOM_LABEL'); ?>" aria-label="<?php echo Text::_('COM_NOVAPOSTING_LAYOUT_CUSTOM_LABEL'); ?>" value="<?php echo $this->escape((string) ($rule['label'] ?? '')); ?>">
                            <?php if (isset($this->problems[$key])) : ?>
                                <div class="invalid-feedback d-block"><?php echo $this->escape($this->problems[$key]); ?></div>
                            <?php endif; ?>
                            <?php if ($destination['optional']) : ?>
                                <label class="form-check mt-1"><input class="form-check-input" type="checkbox" name="<?php echo $name; ?>[required]" value="1"<?php echo !empty($rule['required']) ? ' checked' : ''; ?>> <?php echo Text::_('COM_NOVAPOSTING_LAYOUT_REQUIRED'); ?></label>
                            <?php endif; ?>
                        </div>
                        <div class="col-12 col-md-6 col-lg-4">
                            <span class="d-lg-none small text-muted"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_INSTRUCTIONS'); ?></span>
                            <textarea class="form-control" name="<?php echo $name; ?>[instructions]" rows="2" maxlength="1000" aria-label="<?php echo Text::_('COM_NOVAPOSTING_LAYOUT_INSTRUCTIONS'); ?>"><?php echo $this->escape((string) ($rule['instructions'] ?? '')); ?></textarea>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="instructions"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_TEMPLATE_INSTRUCTIONS'); ?></label>
                <textarea class="form-control" name="instructions" id="instructions" rows="3" maxlength="8000"><?php echo $this->escape((string) $layout['instructions']); ?></textarea>
            </div>
            <input type="hidden" name="id" value="<?php echo (int) $layout['id']; ?>">
            <input type="hidden" name="task" value="layout.save">
            <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_SAVE'); ?></button>
            <?php echo HTMLHelper::_('form.token'); ?>
        </div>
    </div>
</form>
<form action="<?php echo Route::_('index.php?option=com_novaposting'); ?>" method="post" id="novaposting-sync" class="card mb-3">
    <div class="card-body">
        <h2 class="card-title h4"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_SYNC_HEADING'); ?></h2>
        <p>
            <?php if ($layout['synced_revision'] === null) : ?>
                <?php echo Text::_('COM_NOVAPOSTING_LAYOUT_NOT_SYNCED'); ?>
            <?php elseif ($layout['synced_revision'] !== $layout['revision']) : ?>
                <?php echo Text::_('COM_NOVAPOSTING_LAYOUT_CHANGED'); ?>
            <?php else : ?>
                <?php echo Text::sprintf('COM_NOVAPOSTING_LAYOUT_IN_SYNC', (int) $layout['template_revision']); ?>
            <?php endif; ?>
            <?php if ($layout['sync_state'] !== '') : ?>
                <br><strong><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_SYNC_UNCONFIRMED'); ?></strong>
            <?php endif; ?>
        </p>
        <p class="small"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_SYNC_DESC'); ?></p>
        <input type="hidden" name="id" value="<?php echo (int) $layout['id']; ?>">
        <input type="hidden" name="task" value="layout.sync">
        <button type="submit" class="btn btn-secondary"<?php echo $this->enabled ? '' : ' disabled'; ?>><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_SYNC'); ?></button>
        <?php if (!$this->enabled) : ?><div class="form-text"><?php echo Text::_('COM_NOVAPOSTING_LAYOUT_SYNC_DISABLED'); ?></div><?php endif; ?>
        <?php echo HTMLHelper::_('form.token'); ?>
    </div>
</form>
