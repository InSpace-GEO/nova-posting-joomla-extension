-- The connector ledger (#__novaposting_setting, _delivery, _attempt, _event, _article, _layout, _layout_revision) is
-- kept: it records what was written and reported, so a reinstall never writes or reports a delivery
-- twice (ADR-0002). Only the credentials and the on switch are removed.
DELETE FROM `#__novaposting_setting` WHERE `name` IN ('token', 'webhook_secret', 'enabled');
DROP TABLE IF EXISTS `#__novaposting_state`;
