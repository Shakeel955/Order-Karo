<?php
/** Pricing breakdown rows. Expects $pricing (PricingService::quote shape or order fields). */
$pricing = $pricing ?? [];
$rows = [
    ['Subtotal', (int) ($pricing['subtotal_paisa'] ?? 0), false],
    ['Happy hour discount', -(int) ($pricing['happy_hour_discount_paisa'] ?? 0), true],
    ['Account discount', -(int) ($pricing['account_discount_paisa'] ?? 0), true],
    ['Promo discount', -(int) ($pricing['promo_discount_paisa'] ?? 0), true],
    ['Loyalty discount', -(int) ($pricing['loyalty_discount_paisa'] ?? 0), true],
];
$tax = (int) ($pricing['tax_paisa'] ?? 0);
$includeTax = !empty($pricing['prices_include_tax']);
$english = !empty($english);
$tr = fn (string $text) => $english ? $text : __($text);
?>
<div class="pricing-breakdown">
    <?php foreach ($rows as [$label, $amount, $onlyIfNonZero]): ?>
        <?php if ($onlyIfNonZero && $amount === 0) continue; ?>
        <div class="row-between pricing-row">
            <span><?= e($tr($label)) ?><?php if ($label === 'Account discount' && !empty($pricing['account_discount_pct'])): ?> (<?= e($pricing['account_discount_pct']) ?>%)<?php endif; ?><?php if ($label === 'Promo discount' && !empty($pricing['promo']['code'])): ?> (<?= e($pricing['promo']['code']) ?>)<?php endif; ?><?php if ($label === 'Loyalty discount' && !empty($pricing['loyalty_points_redeemed'])): ?> (<?= e($pricing['loyalty_points_redeemed']) ?> <?= e($tr('points')) ?>)<?php endif; ?></span>
            <span><?= $amount < 0 ? '−' . e(money(-$amount)) : e(money($amount)) ?></span>
        </div>
    <?php endforeach; ?>
    <?php if ($tax !== 0 || !empty($pricing['tax_rate_bp'])): ?>
        <div class="row-between pricing-row">
            <span><?= e($tr('Tax')) ?><?php if (!empty($pricing['tax_rate_bp'])): ?> (<?= e(rtrim(rtrim(number_format(((int) $pricing['tax_rate_bp']) / 100, 2), '0'), '.')) ?>%)<?php endif; ?><?= $includeTax ? ' · ' . e($tr('included in prices')) : '' ?></span>
            <span><?= e(money($tax)) ?></span>
        </div>
    <?php endif; ?>
    <div class="divider"></div>
    <div class="row-between pricing-row pricing-row--total">
        <strong><?= e($tr('Total')) ?></strong>
        <strong><?= e(money($pricing['total_paisa'] ?? 0)) ?></strong>
    </div>
</div>
