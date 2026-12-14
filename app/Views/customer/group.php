<?php
/** One group order: members, own items, add items, pay share, host close. */
$group = $group ?? [];
$catalog = $catalog ?? [];
$walletBalance = (int) ($walletBalance ?? 0);
$isHost = !empty($isHost);
$ownQuote = $ownQuote ?? null;
$auth = $auth ?? \App\Core\Auth::user();
$myId = (int) ($auth['id'] ?? 0);
$open = ($group['status'] ?? '') === 'open';
$myMember = null;
foreach ($group['members'] ?? [] as $member) {
    if ((int) $member['user_id'] === $myId) {
        $myMember = $member;
    }
}
$myPaid = $myMember !== null && ($myMember['payment_status'] ?? '') === 'paid';
$shortfall = $ownQuote !== null ? max(0, (int) $ownQuote['total_paisa'] - $walletBalance) : 0;
?>
<section class="card stack">
    <div class="row-between">
        <h2><?= e(__('Join code')) ?>: <span class="join-code"><?= e($group['join_code']) ?></span></h2>
        <?= status_badge($group['status']) ?>
    </div>
    <p class="muted">
        <?= e(__('Host')) ?>: <?= e($group['host_name']) ?> ·
        <?= $group['table_number'] ? e(__('Table')) . ' ' . e($group['table_number']) : e(__('Counter collection')) ?>
    </p>
    <?php if (!$open): ?>
        <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?> <?= e(__('This group order is closed. Unpaid shares were removed.')) ?></p>
    <?php elseif ($myPaid): ?>
        <p class="banner banner--success" role="status"><?= icon('check-circle') ?> <?= e(__('Your share is paid and sent to the kitchen.')) ?></p>
    <?php endif; ?>
</section>

<?php foreach ($group['members'] ?? [] as $member): ?>
    <section class="card stack-small">
        <div class="row-between">
            <strong><?= e($member['full_name']) ?><?= (int) $member['user_id'] === $myId ? ' (' . e(__('you')) . ')' : '' ?><?= (int) $member['user_id'] === (int) $group['host_user_id'] ? ' · ' . e(__('Host')) : '' ?></strong>
            <span class="badge <?= ($member['payment_status'] ?? '') === 'paid' ? 'badge--olive' : 'badge--slate' ?>">
                <?= e(__(ucfirst((string) ($member['payment_status'] ?? 'unpaid')))) ?>
            </span>
        </div>
        <?php if (($member['items'] ?? []) === []): ?>
            <p class="muted"><?= e(__('Nothing added yet.')) ?></p>
        <?php endif; ?>
        <?php foreach ($member['items'] ?? [] as $item): ?>
            <div class="row-between">
                <span><?= e($item['quantity']) ?> × <?= e($item['name']) ?><?php if (!empty($item['note'])): ?> <span class="muted">· <?= e($item['note']) ?></span><?php endif; ?></span>
                <span>
                    <?= e(money((int) $item['unit_paisa'] * (int) $item['quantity'])) ?>
                    <?php if ($open && !$myPaid && (int) $member['user_id'] === $myId): ?>
                        <form method="post" action="<?= e(url('/groups/' . $group['public_id'] . '/items/' . $item['id'] . '/remove')) ?>" class="inline-form">
                            <?= csrf_field() ?><button class="linklike linklike--danger"><?= e(__('Remove')) ?></button>
                        </form>
                    <?php endif; ?>
                </span>
            </div>
        <?php endforeach; ?>
        <div class="row-between"><span class="muted"><?= e(__('Items subtotal')) ?></span><strong><?= e(money($member['share_paisa'])) ?></strong></div>
    </section>
<?php endforeach; ?>

<?php if ($open && !$myPaid): ?>
    <section class="card stack">
        <h2><?= e(__('Add to your part')) ?></h2>
        <form method="post" action="<?= e(url('/groups/' . $group['public_id'] . '/items')) ?>" class="stack" id="group-add-form">
            <?= csrf_field() ?>
            <div class="field">
                <label for="group-item"><?= e(__('Item')) ?></label>
                <select id="group-item" name="menu_item_id" required>
                    <option value=""><?= e(__('Choose an item')) ?></option>
                    <?php foreach ($catalog as $category): ?>
                        <optgroup label="<?= e($category['name']) ?>">
                            <?php foreach ($category['items'] as $item): ?>
                                <option value="<?= e($item['id']) ?>" <?= !empty($item['sold_out']) ? 'disabled' : '' ?>>
                                    <?= e(\App\Services\MenuService::displayName($item)) ?> · <?= e(money($item['price_paisa'])) ?><?= !empty($item['sold_out']) ? ' · ' . e(__('Sold out')) : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>
            <div id="group-options"></div>
            <div class="field">
                <label for="group-qty"><?= e(__('Quantity')) ?></label>
                <input id="group-qty" name="quantity" type="number" min="1" max="99" value="1" inputmode="numeric">
            </div>
            <div class="field">
                <label for="group-note"><?= e(__('Note')) ?> <span class="muted">(<?= e(__('optional')) ?>)</span></label>
                <input id="group-note" name="note" maxlength="200">
            </div>
            <button class="btn btn--primary btn--block"><?= e(__('Add item')) ?></button>
        </form>
        <script>
        (function () {
            var groupsByItem = {};
            <?php foreach ($catalog as $category): foreach ($category['items'] as $item): ?>
            groupsByItem[<?= (int) $item['id'] ?>] = <?= json_encode($item['option_groups'] ?? [], JSON_UNESCAPED_UNICODE) ?>;
            <?php endforeach; endforeach; ?>
            var select = document.getElementById('group-item');
            var box = document.getElementById('group-options');
            function render() {
                var groups = groupsByItem[select.value] || [];
                box.innerHTML = groups.map(function (group) {
                    var rows = (group.options || []).map(function (option) {
                        var type = group.selection === 'single' ? 'radio' : 'checkbox';
                        var required = Number(group.is_required) === 1 && group.selection === 'single' ? ' required' : '';
                        return '<label class="option-row"><input type="' + type + '" name="option_ids[]" value="' +
                            Number(option.id) + '"' + required + '><span>' + OK.esc(option.name) + '</span></label>';
                    }).join('');
                    return '<fieldset class="option-group"><legend>' + OK.esc(group.name) +
                        (Number(group.is_required) === 1 ? ' (required)' : '') + '</legend>' + rows + '</fieldset>';
                }).join('');
            }
            select.addEventListener('change', render);
            render();
        })();
        </script>
    </section>

    <section class="card stack">
        <h2><?= e(__('Pay your share')) ?></h2>
        <?php if ($ownQuote === null): ?>
            <p class="muted"><?= e(__('Add at least one item first. Your share is paid from your wallet.')) ?></p>
        <?php else: ?>
            <?= partial('partials/pricing-breakdown', ['pricing' => $ownQuote]) ?>
            <p class="muted"><?= e(__('Wallet balance')) ?>: <?= e(money($walletBalance)) ?></p>
            <?php if ($shortfall > 0): ?>
                <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
                    <?= e(__('You are short by')) ?> <?= e(money($shortfall)) ?>.
                    <a href="<?= e(url('/wallet')) ?>"><?= e(__('Top up your wallet')) ?></a>
                </p>
            <?php endif; ?>
            <form method="post" action="<?= e(url('/groups/' . $group['public_id'] . '/pay')) ?>"
                  onsubmit="return OK.confirmDialog('<?= e(__('Pay your share from your wallet?')) ?>')">
                <?= csrf_field() ?>
                <button class="btn btn--primary btn--block" <?= $shortfall > 0 ? 'disabled' : '' ?>>
                    <?= e(__('Pay my share')) ?> · <?= e(money($ownQuote['total_paisa'])) ?>
                </button>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($open && $isHost): ?>
    <section class="card stack">
        <h2><?= e(__('Host actions')) ?></h2>
        <p class="muted"><?= e(__('Closing removes unpaid shares. Paid shares stay in the kitchen.')) ?></p>
        <form method="post" action="<?= e(url('/groups/' . $group['public_id'] . '/close')) ?>"
              onsubmit="return OK.confirmDialog('<?= e(__('Close this group order? Unpaid shares will be removed.')) ?>')">
            <?= csrf_field() ?>
            <button class="btn btn--danger btn--block"><?= e(__('Close group order')) ?></button>
        </form>
    </section>
<?php endif; ?>
<p><a href="<?= e(url('/groups')) ?>">← <?= e(__('All group orders')) ?></a></p>
