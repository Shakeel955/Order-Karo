<?php /** Security check: demo accounts that still use the published password. */ $demoAccounts = $demoAccounts ?? []; ?>
<div class="page-head">
    <div><h1>Security</h1><p class="muted">Accounts still using the published demo password can be signed in to by anyone who has read the project notes.</p></div>
</div>
<?php if ($demoAccounts === []): ?>
    <div class="card"><p class="chip chip--olive"><?= icon('check-circle') ?> No active account uses the demo password.</p></div>
<?php else: ?>
    <div class="banner banner--call" role="alert"><?= icon('alert-circle') ?>
        <span><?= e((string) count($demoAccounts)) ?> active account(s) still use the demo password. Switch them off.</span></div>
    <div class="card">
        <table class="table">
            <thead><tr><th>Account</th><th>Role</th></tr></thead>
            <tbody>
            <?php foreach ($demoAccounts as $a): ?>
                <tr><td><?= e((string) ($a['username'] ?? ('#' . $a['id']))) ?></td><td><?= e((string) $a['role']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <form method="post" action="<?= e(url('/admin/security/disable-demo')) ?>" data-confirm="Switch off every demo account? They cannot sign in until an admin turns them back on.">
            <?= csrf_field() ?><button class="btn btn--danger">Switch off all demo accounts</button>
        </form>
    </div>
<?php endif; ?>
