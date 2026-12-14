<?php
/** Users list with search and filters (P1-AUTH-14). */
$users = $users ?? [];
$total = $total ?? 0;
$page = $page ?? 1;
$pages = $pages ?? 1;
$q = $q ?? '';
$role = $role ?? '';
$status = $status ?? '';
$qs = static fn (array $over = []): string => url('/admin/users?' . http_build_query(array_filter(['q' => $q, 'role' => $role, 'status' => $status, 'page' => $page] + $over, fn ($v) => $v !== '' && $v !== null)));
?>
<div class="page-head">
    <h1>Users and access</h1>
    <div class="page-actions">
        <a class="btn btn--secondary" href="<?= e(url('/admin/users/import')) ?>">Import CSV</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/users/export?' . http_build_query(array_filter(['q' => $q, 'role' => $role, 'status' => $status], fn ($v) => $v !== '')))) ?>">Export CSV</a>
        <a class="btn btn--primary" href="<?= e(url('/admin/users/new')) ?>">Add user</a>
    </div>
</div>

<div class="filter-row">
    <form class="search" style="display:inline-flex" method="get" action="<?= e(url('/admin/users')) ?>">
        <?php if ($role !== ''): ?><input type="hidden" name="role" value="<?= e($role) ?>"><?php endif; ?>
        <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search name, ID, username, mobile" aria-label="Search users">
        <button class="btn btn--ghost btn--small">Search</button>
    </form>
    <a class="filter-chip<?= $role === '' ? ' is-active' : '' ?>" href="<?= e($qs(['role' => null, 'page' => null])) ?>">All roles</a>
    <?php foreach (['customer', 'order_taker', 'kitchen_staff', 'admin'] as $r): ?>
        <a class="filter-chip<?= $role === $r ? ' is-active' : '' ?>" href="<?= e($qs(['role' => $r, 'page' => null])) ?>"><?= e(\App\Core\Auth::roleName($r)) ?></a>
    <?php endforeach; ?>
    <span class="divider-vertical">·</span>
    <?php foreach (['' => 'Any status', 'active' => 'Active', 'inactive' => 'Deactivated', 'pending' => 'Awaiting approval'] as $key => $label): ?>
        <a class="filter-chip<?= $status === $key ? ' is-active' : '' ?>" href="<?= e($qs(['status' => $key, 'page' => null])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</div>

<p class="muted"><?= $total ?> user<?= $total === 1 ? '' : 's' ?> match.</p>

<div class="table-wrap">
<table class="table">
    <thead><tr><th scope="col">User</th><th scope="col">Role</th><th scope="col">Identifier</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
    <tbody>
    <?php if ($users === []): ?>
        <tr><td colspan="5"><div class="empty"><?= icon('users') ?><p>No users match this search.</p></div></td></tr>
    <?php endif; ?>
    <?php foreach ($users as $user): ?>
        <tr>
            <td><strong><?= e($user['full_name']) ?></strong><?= $user['class_name'] ? '<br><span class="muted">' . e($user['class_name']) . '</span>' : '' ?></td>
            <td><?= e(\App\Core\Auth::roleName((string) $user['role'])) ?></td>
            <td class="num"><?= e($user['student_id'] ?? $user['username'] ?? \App\Core\Phone::mask($user['mobile_number'])) ?></td>
            <td>
                <?php if (!(int) $user['is_active']): ?>
                    <span class="badge badge--terracotta"><?= icon('alert-circle') ?> Deactivated</span>
                <?php elseif ($user['approval_status'] === 'pending'): ?>
                    <span class="badge badge--amber"><?= icon('clock') ?> Awaiting approval</span>
                <?php elseif ((int) $user['must_change_password']): ?>
                    <span class="badge badge--slate"><?= icon('clock') ?> First password pending</span>
                <?php else: ?>
                    <span class="badge badge--olive"><?= icon('check-circle') ?> Active</span>
                <?php endif; ?>
                <?php if (!empty($user['order_blocked'])): ?>
                    <br><span class="badge badge--terracotta"><?= icon('alert-circle') ?> Ordering blocked</span>
                    <?php if (!empty($user['order_block_reason'])): ?><br><span class="muted"><?= e($user['order_block_reason']) ?></span><?php endif; ?>
                <?php endif; ?>
            </td>
            <td>
                <a href="<?= e(url('/admin/users/' . $user['id'])) ?>">Edit</a> ·
                <?php if ((int) $user['is_active']): ?>
                    <form class="inline-form" method="post" action="<?= e(url('/admin/users/' . $user['id'] . '/deactivate')) ?>" onsubmit="return OK.confirmDialog('Deactivate this user? Their sessions end at once.')"><?= csrf_field() ?><button class="linklike">Deactivate</button></form> ·
                <?php else: ?>
                    <form class="inline-form" method="post" action="<?= e(url('/admin/users/' . $user['id'] . '/reactivate')) ?>"><?= csrf_field() ?><button class="linklike">Reactivate</button></form> ·
                <?php endif; ?>
                <?php if ($user['approval_status'] === 'pending'): ?>
                    <form class="inline-form" method="post" action="<?= e(url('/admin/users/' . $user['id'] . '/approve')) ?>"><?= csrf_field() ?><button class="linklike">Approve</button></form> ·
                <?php endif; ?>
                <form class="inline-form" method="post" action="<?= e(url('/admin/users/' . $user['id'] . '/reset-password')) ?>"><?= csrf_field() ?><button class="linklike">Reset password</button></form> ·
                <?php if ($user['role'] === 'customer'): ?>
                    <a href="<?= e(url('/admin/finance/wallets/' . $user['id'])) ?>">Wallet</a> ·
                <?php endif; ?>
                <?php if (in_array($user['role'], ['order_taker', 'admin'], true)): ?>
                    <form class="inline-form" method="post" action="<?= e(url('/admin/users/' . $user['id'] . '/reset-pin')) ?>" onsubmit="return OK.confirmDialog('Reset this PIN? A new one is set at next use.')"><?= csrf_field() ?><button class="linklike">Reset PIN</button></form> ·
                <?php endif; ?>
                <details>
                    <summary><?= !empty($user['order_blocked']) ? 'Unblock ordering' : 'Block ordering' ?></summary>
                    <form method="post" action="<?= e(url('/admin/users/' . $user['id'] . '/order-block')) ?>" class="stack-small">
                        <?= csrf_field() ?>
                        <input type="hidden" name="order_blocked" value="<?= !empty($user['order_blocked']) ? '0' : '1' ?>">
                        <?php if (empty($user['order_blocked'])): ?>
                            <div class="field"><label>Reason (shown to the customer) <input type="text" name="reason" required maxlength="200"></label></div>
                        <?php endif; ?>
                        <button class="btn btn--secondary btn--small"><?= !empty($user['order_blocked']) ? 'Unblock ordering' : 'Block ordering' ?></button>
                    </form>
                </details>
                <form class="inline-form" method="post" action="<?= e(url('/admin/users/' . $user['id'] . '/delete')) ?>" onsubmit="return OK.confirmDialog('Delete this user? Only possible when the account was never used.')"><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Pages">
        <?php for ($p = 1; $p <= $pages; $p++): ?>
            <a class="filter-chip<?= $p === $page ? ' is-active' : '' ?>" href="<?= e($qs(['page' => $p])) ?>"><?= $p ?></a>
        <?php endfor; ?>
    </nav>
<?php endif; ?>
