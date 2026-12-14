<?php
/** Kitchen stock: read-only levels + batches/expiry + flag running low. */
use App\Services\StockService;

$items = $items ?? [];
$batches = $batches ?? [];
$canFlag = !empty($canFlag);
$today = $today ?? date('Y-m-d');
$expiryAlertDays = (int) ($expiryAlertDays ?? 3);
$alertUntil = date('Y-m-d', strtotime($today . ' +' . $expiryAlertDays . ' days'));
?>
<div data-live-reload data-interval="30000" class="stack">
    <p class="muted">Read-only stock levels. Flag an item running low so Admin can reorder.</p>
    <?php if (!$canFlag): ?><p class="banner banner--info"><span>Admin view — flagging running low is done by kitchen staff.</span></p><?php endif; ?>

    <section class="card stack">
        <h2>Stock levels</h2>
        <?php if ($items === []): ?><div class="empty"><p>No stock items yet. Admin adds them in Stock.</p></div><?php endif; ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Item</th><th>On hand</th><th>Low threshold</th><th>State</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td><strong><?= e($item['name']) ?></strong>
                            <?php if (!empty($item['is_perishable'])): ?> <span class="badge badge--amber">Perishable</span><?php endif; ?></td>
                        <td><?= e(StockService::formatQty((int) $item['on_hand_milli'], $item['unit'])) ?></td>
                        <td><?= e(StockService::formatQty((int) $item['low_threshold_milli'], $item['unit'])) ?></td>
                        <td><?php if (!empty($item['is_low'])): ?><span class="badge badge--terracotta">Low</span><?php else: ?><span class="badge badge--olive">OK</span><?php endif; ?></td>
                        <td>
                            <?php if ($canFlag): ?>
                                <form method="post" action="<?= e(url('/kitchen/stock/' . $item['id'] . '/flag-low')) ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <button class="btn btn--secondary btn--small">Flag running low</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card stack">
        <h2>Batches and expiry</h2>
        <?php if ($batches === []): ?><div class="empty"><p>No batches with stock left.</p></div><?php endif; ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Stock</th><th>Batch</th><th>Expiry</th><th>Remaining</th><th>Supplier</th></tr></thead>
                <tbody>
                <?php foreach ($batches as $batch): ?>
                    <?php
                    $expiry = $batch['expiry_date'] ?? null;
                    $expired = $expiry !== null && $expiry < $today;
                    $soon = $expiry !== null && !$expired && $expiry <= $alertUntil;
                    ?>
                    <tr>
                        <td><?= e($batch['stock_name']) ?></td>
                        <td><?= e($batch['batch_number'] ?: '—') ?></td>
                        <td><?= $expiry ? e(date('d M Y', strtotime($expiry))) : '—' ?>
                            <?php if ($expired): ?><span class="badge badge--terracotta">Expired</span>
                            <?php elseif ($soon): ?><span class="badge badge--amber">Expires soon</span><?php endif; ?>
                        </td>
                        <td><?= e(StockService::formatQty((int) $batch['quantity_remaining_milli'], $batch['unit'])) ?></td>
                        <td><?= e($batch['supplier_name'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
