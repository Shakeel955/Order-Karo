<?php
/** Dish food cost and margin, and ingredient price history. */
$dishes = $dishes ?? [];
$history = $history ?? [];
$qty = static fn (int $milli, string $unit): string => \App\Services\StockService::formatQty($milli, $unit);
?>
<div class="page-head">
    <div><h1>Food cost and margins</h1>
        <p class="muted">Cost comes from each dish's recipe and the latest price you paid for every ingredient. Dishes without a recipe are not listed.</p></div>
</div>

<section class="card stack">
    <h2>Margin per dish</h2>
    <?php if ($dishes === []): ?><div class="empty"><?= icon('box') ?><p>No recipes yet. Add recipes in Stock to see food cost.</p></div>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Dish</th><th class="num">Price</th><th class="num">Food cost</th><th class="num">Margin</th><th class="num">Margin %</th></tr></thead>
        <tbody>
        <?php foreach ($dishes as $d): ?>
            <tr>
                <td><?= e($d['name']) ?><?php if ($d['unknown_cost'] > 0): ?> <span class="badge badge--amber" title="Some ingredients have no purchase price yet"><?= e($d['unknown_cost']) ?> without price</span><?php endif; ?></td>
                <td class="num"><?= e(money($d['price_paisa'])) ?></td>
                <td class="num"><?= e(money($d['cost_paisa'])) ?></td>
                <td class="num"><?= e(money($d['margin_paisa'])) ?></td>
                <td class="num"><span class="badge <?= $d['margin_percent'] < 30 ? 'badge--terracotta' : ($d['margin_percent'] < 50 ? 'badge--amber' : 'badge--olive') ?>"><?= e($d['margin_percent']) ?>%</span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<section class="card stack">
    <h2>Ingredient price history</h2>
    <?php if ($history === []): ?><div class="empty"><?= icon('receipt') ?><p>No goods received yet. Prices appear here when you receive a purchase order.</p></div>
    <?php else: foreach ($history as $item): ?>
        <h3><?= e($item['name']) ?> <span class="muted">per <?= e($item['unit']) ?></span></h3>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Date</th><th>Supplier</th><th class="num">Received</th><th class="num">Unit price</th><th class="num">Change</th></tr></thead>
            <tbody>
            <?php foreach ($item['rows'] as $r): ?>
                <tr>
                    <td><?= e(substr((string) $r['created_at'], 0, 10)) ?></td>
                    <td><?= e($r['supplier'] ?? '—') ?></td>
                    <td class="num"><?= e($qty((int) $r['quantity_milli'], $item['unit'])) ?></td>
                    <td class="num"><?= e(money((int) $r['unit_cost_paisa'])) ?></td>
                    <td class="num"><?= $r['change_paisa'] === null ? '—' : e(($r['change_paisa'] > 0 ? '+' : '') . money((int) $r['change_paisa'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endforeach; endif; ?>
</section>
