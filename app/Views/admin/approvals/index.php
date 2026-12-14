<?php
/** Approval queue: a second Admin decides; the requester cannot approve their own (ERP-01/02). */
$approvals = $approvals ?? [];
$status = $status ?? 'waiting';
$waitingCount = $waitingCount ?? 0;
$me = \App\Core\Auth::id();
?>
<div class="page-head">
    <div><h1>Approvals</h1><p class="muted"><?= e($waitingCount) ?> waiting. Manual confirmations and refunds above the threshold, and large price changes, need a second Admin.</p></div>
</div>

<div class="filter-row">
    <?php foreach (['waiting' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All'] as $key => $label): ?>
        <a class="filter-chip<?= $status === $key ? ' is-active' : '' ?>" href="<?= e(url('/admin/approvals?status=' . $key)) ?>"><?= e($label) ?><?= $key === 'waiting' && $waitingCount > 0 ? ' · ' . e($waitingCount) : '' ?></a>
    <?php endforeach; ?>
</div>

<?php if ($approvals === []): ?>
    <div class="empty"><?= icon('check-circle') ?><p>Nothing <?= e($status === 'all' ? 'in the queue' : $status) ?>.</p></div>
<?php else: ?>
<div class="stack">
<?php foreach ($approvals as $approval): ?>
    <?php
    $payload = json_decode((string) ($approval['payload'] ?? ''), true);
    $payload = is_array($payload) ? $payload : [];
    $own = (int) $approval['requested_by_user_id'] === (int) $me;
    ?>
    <section class="card stack-small<?= $approval['status'] === 'waiting' ? ' is-unread' : '' ?>">
        <div class="row-between">
            <strong><?= e(ucfirst(\App\Services\ApprovalService::typeLabel((string) $approval['type']))) ?> · <?= e(money($approval['amount_paisa'])) ?></strong>
            <?= status_badge($approval['status']) ?>
        </div>
        <p><?= e($approval['reason']) ?></p>
        <p class="muted">Requested by <?= e($approval['requested_by_name'] ?? 'Admin') ?> · <?= e(\App\Core\Clock::format($approval['created_at'])) ?>
            <?php if (!empty($approval['order_number'])): ?>· Order <?= e($approval['order_number']) ?><?php endif; ?>
            <?php if (!empty($payload['order_public_id'])): ?>· <a href="<?= e(url('/admin/orders/' . $payload['order_public_id'])) ?>">Open order</a><?php endif; ?>
        </p>
        <?php if ($payload !== []): ?>
            <details><summary>Request details</summary>
                <div class="table-wrap"><table class="table"><tbody>
                <?php foreach ($payload as $key => $value): ?>
                    <tr><td><?= e(str_replace('_', ' ', (string) $key)) ?></td>
                    <td><?= e(is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE)) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table></div>
            </details>
        <?php endif; ?>
        <?php if ($approval['status'] === 'waiting'): ?>
            <?php if ($own): ?>
                <p class="muted"><?= icon('alert-circle') ?> You requested this, so a second Admin must decide it.</p>
            <?php endif; ?>
            <div class="form-grid grid-2">
                <form method="post" action="<?= e(url('/admin/approvals/' . $approval['id'] . '/approve')) ?>" class="stack-small">
                    <?= csrf_field() ?>
                    <div class="field"><label>Approval note (optional) <input type="text" name="note" maxlength="300"></label></div>
                    <button class="btn btn--primary">Approve and apply</button>
                </form>
                <form method="post" action="<?= e(url('/admin/approvals/' . $approval['id'] . '/reject')) ?>" class="stack-small">
                    <?= csrf_field() ?>
                    <div class="field"><label>Rejection note * <input type="text" name="note" required maxlength="300"></label></div>
                    <button class="btn btn--danger">Reject</button>
                </form>
            </div>
        <?php else: ?>
            <p class="muted"><?= e(ucfirst((string) $approval['status'])) ?> by <?= e($approval['decided_by_name'] ?? 'Admin') ?>
            · <?= e(\App\Core\Clock::format($approval['decided_at'] ?? null)) ?>
            <?= !empty($approval['decision_note']) ? '· ' . e($approval['decision_note']) : '' ?></p>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</div>
<?php endif; ?>
