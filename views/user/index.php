<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var yii\data\ActiveDataProvider $dataProvider */
/** @var array<int, list<string>> $roles user ID => the names of the roles assigned to that user (AssignedRoles) */
/** @var array<int, bool> $changeable user ID => whether the signed-in user may change that user (UserChangePolicy) */
/** @var app\services\UserSearch $search the search of the list (q, auth_source) */

use app\models\User;
use app\services\UserSearch;
use yii\helpers\Html;
use yii\widgets\LinkPager;

$this->title = 'Users';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="mb-0">Users</h2>
    <?php if (\Yii::$app->user?->can('user.create')) : ?>
        <?= Html::a('New User', ['create'], ['class' => 'btn btn-primary']) ?>
    <?php endif; ?>
</div>

<?= Html::beginForm(['index'], 'get', ['class' => 'row g-2 align-items-center mb-2', 'id' => 'user-search', 'role' => 'search']) ?>
    <div class="col-auto">
        <?= Html::input('search', 'q', $search->q, [
            'class' => 'form-control form-control-sm',
            'placeholder' => 'Search username or email…',
            'aria-label' => 'Search username or email',
            'maxlength' => UserSearch::MAX_QUERY,
            'style' => 'min-width:260px',
        ]) ?>
    </div>
    <div class="col-auto">
        <?= Html::dropDownList('auth_source', $search->authSource, [
            '' => 'Any source',
            User::AUTH_SOURCE_LOCAL => 'Local',
            User::AUTH_SOURCE_LDAP => 'LDAP',
        ], ['class' => 'form-select form-select-sm', 'aria-label' => 'Source']) ?>
    </div>
    <div class="col-auto">
        <?= Html::submitButton('Search', ['class' => 'btn btn-sm btn-outline-primary']) ?>
        <?php if ($search->isActive()) : ?>
            <?= Html::a('Clear', ['index'], ['class' => 'btn btn-sm btn-outline-secondary ms-1']) ?>
        <?php endif; ?>
    </div>
<?= Html::endForm() ?>

<?php if (empty($dataProvider->getModels())) : ?>
    <p class="text-muted"><?= Html::encode($search->isActive() ? 'No users match this search.' : 'No users yet.') ?></p>
<?php else : ?>
<div class="table-responsive">
    <table class="table table-hover" id="user-table">
        <thead class="table-light">
            <tr><th>#</th><th>Username</th><th>Email</th><th>Source</th><th>Role</th><th>Status</th><th>MFA</th><th>Superadmin</th><th>Created</th><th></th></tr>
        </thead>
        <tbody>
        <?php foreach ($dataProvider->getModels() as $user) : ?>
            <?php $userRoles = $roles[$user->id] ?? []; ?>
            <tr>
                <td><?= $user->id ?></td>
                <td><?= Html::a(Html::encode($user->username), ['view', 'id' => $user->id]) ?></td>
                <td><?= Html::encode($user->email) ?></td>
                <td>
                    <?php if ($user->isLdap()) : ?>
                        <span class="badge text-bg-info">LDAP</span>
                    <?php else : ?>
                        <span class="badge text-bg-secondary">Local</span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php foreach ($userRoles as $role) : ?>
                        <span class="badge text-bg-secondary"><?= Html::encode($role) ?></span>
                    <?php endforeach; ?>
                    <?php if ($userRoles === []) :
                        ?><span class="text-muted">—</span><?php
                    endif; ?>
                </td>
                <td>
                    <?php if ($user->status === User::STATUS_ACTIVE) : ?>
                        <span class="badge text-bg-success">Active</span>
                    <?php else : ?>
                        <span class="badge text-bg-secondary">Inactive</span>
                    <?php endif; ?>
                </td>
                <td><?= $user->totp_enabled ? '<span class="badge text-bg-info">TOTP</span>' : '<span class="text-muted">—</span>' // xss-ok: hardcoded strings?></td>
                <td><?= $user->is_superadmin ? '<span class="badge text-bg-warning">Yes</span>' : '—' // xss-ok: hardcoded strings?></td>
                <td><?= date('Y-m-d', $user->created_at) ?></td>
                <td class="text-end text-nowrap">
                    <?= Html::a('View', ['view', 'id' => $user->id], ['class' => 'btn btn-sm btn-outline-secondary']) ?>
                    <?php if (($changeable[$user->id] ?? false) && \Yii::$app->user?->can('user.update')) : ?>
                        <?= Html::a('Edit', ['update', 'id' => $user->id], ['class' => 'btn btn-sm btn-outline-secondary ms-1']) ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
    <?= LinkPager::widget(['pagination' => $dataProvider->pagination, 'firstPageLabel' => '«', 'lastPageLabel' => '»']) ?>
<?php endif; ?>
