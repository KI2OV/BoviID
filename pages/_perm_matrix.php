<?php
/**
 * Permission matrix partial for pages/roles.php.
 *
 * @var array<string, true> $granted codes granted to the edited role
 * @var bool $isSystem system roles are view-only: every box is disabled
 */
?>
<div class="perm-matrix" data-perm-matrix>
    <?php foreach (Permissions::MODULES as $module => $moduleLabel): ?>
        <?php $entries = Permissions::byModule($module); ?>
        <?php if ($entries === []): continue; endif; ?>
        <div class="perm-group">
            <div class="perm-group-head">
                <h3><?= e($moduleLabel) ?></h3>
                <?php // Select-all makes sense only when the boxes are editable. ?>
                <?php if (!$isSystem): ?>
                    <label class="perm-all"><input type="checkbox" data-group-toggle> <span>выбрать все</span></label>
                <?php endif; ?>
            </div>
            <div class="perm-items">
                <?php foreach ($entries as $entry): ?>
                    <?php
                    $code = (string)$entry['code'];
                    $checked = isset($granted[$code]);
                    // Admin-module rights are never grantable to custom roles;
                    // a system-role view is read-only as a whole.
                    $locked = $isSystem || !$entry['grantable'];
                    $hint = (string)$entry['hint'];
                    if (!$entry['grantable']) {
                        $hint .= ' · только системная роль «Администратор»';
                    }
                    ?>
                    <label class="perm-item<?= $checked ? ' is-checked' : '' ?><?= $locked ? ' is-disabled' : '' ?>">
                        <input type="checkbox" name="perms[]" value="<?= e($code) ?>"
                               <?= $checked ? 'checked' : '' ?>
                               <?= $locked ? 'disabled' : '' ?>
                               data-requires="<?= e(implode(',', $entry['requires'])) ?>"
                               <?= $entry['dangerous'] ? 'data-danger="1"' : '' ?>>
                        <span>
                            <span class="perm-name"><?= e($entry['name']) ?><?= $entry['dangerous'] ? ' <span class="perm-danger">⚠ широкое право</span>' : '' ?></span>
                            <span class="perm-hint"><?= e($hint) ?></span>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>
