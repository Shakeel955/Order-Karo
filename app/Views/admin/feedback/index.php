<?php
/** Feedback list, flagged low ratings, and per-item averages (P3-FBK-03). */
$feedback = $feedback ?? [];
$itemAverages = $itemAverages ?? [];
$flaggedOnly = $flaggedOnly ?? false;
$flaggedCount = $flaggedCount ?? 0;
$stars = static fn (int $rating): string => str_repeat('★', max(0, min(5, $rating))) . str_repeat('☆', 5 - max(0, min(5, $rating)));
?>
<div class="page-head">
    <div><h1>Feedback</h1><p class="muted"><?= e($flaggedCount) ?> flagged low rating<?= $flaggedCount === 1 ? '' : 's' ?> (2 stars or less).</p></div>
    <div class="page-actions">
        <a class="btn btn--secondary" href="<?= e(url('/admin/feedback' . ($flaggedOnly ? '' : '?flagged=1'))) ?>"><?= $flaggedOnly ? 'Show all feedback' : 'Flagged only' ?></a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/reports/ratings')) ?>">Ratings report</a>
    </div>
</div>

<div class="admin-panels with-side">
    <section class="card stack">
        <h2><?= $flaggedOnly ? 'Flagged feedback' : 'All feedback' ?></h2>
        <?php if ($feedback === []): ?><div class="empty"><p><?= $flaggedOnly ? 'No flagged feedback.' : 'No feedback yet.' ?></p></div>
        <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Rating</th><th>Customer</th><th>Order</th><th>Comment</th><th>When</th></tr></thead>
            <tbody>
            <?php foreach ($feedback as $row): ?>
                <tr>
                    <td><span aria-label="<?= e($row['rating']) ?> of 5"><?= e($stars((int) $row['rating'])) ?></span> <?= e($row['rating']) ?>/5
                        <?php if (!empty($row['is_flagged'])): ?><br><span class="badge badge--terracotta"><?= icon('alert-circle') ?> Flagged</span><?php endif; ?></td>
                    <td><?= e($row['customer_name']) ?></td>
                    <td><a href="<?= e(url('/admin/orders/' . $row['order_public_id'])) ?>"><?= e($row['order_number']) ?></a></td>
                    <td><?= e($row['comment'] ?? '—') ?></td>
                    <td><?= e(\App\Core\Clock::format($row['created_at'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </section>
    <aside class="card side-panel stack">
        <h2>Item averages</h2>
        <?php if ($itemAverages === []): ?><p class="muted">No per-item ratings yet.</p><?php endif; ?>
        <?php foreach ($itemAverages as $row): ?>
            <div class="row-between"><span><?= e($row['item_name']) ?></span>
            <span><?= e(number_format((float) $row['average_rating'], 2)) ?> · <?= e($row['ratings']) ?> rating<?= (int) $row['ratings'] === 1 ? '' : 's' ?></span></div>
        <?php endforeach; ?>
    </aside>
</div>
