<?php

/**
 * @package     MauticConnect
 * @subpackage  mod_mauticconnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

/** @var string $mauticHtml */
/** @var string $introText */
/** @var \Joomla\Registry\Registry $params */

if ($mauticHtml === '' && $introText === '') {
    return;
}
?>
<div class="mod-mauticconnect mod-mauticconnect-<?php echo htmlspecialchars($params->get('element', 'form'), ENT_QUOTES); ?>">
    <?php if ($introText !== '') : ?>
        <div class="mod-mauticconnect-intro"><?php echo $introText; ?></div>
    <?php endif; ?>
    <?php echo $mauticHtml; ?>
</div>
