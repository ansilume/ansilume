<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Project $model */
/** @var app\models\Credential[] $scmCredentials */
/** @var bool $maySetDirectory  whether the user sets the server directory of manual projects (LocalPathPolicy) */

use app\controllers\ProjectController;
use app\models\Credential;
use app\models\Project;
use app\services\LocalPathPolicy;
use yii\helpers\Html;
use yii\widgets\ActiveForm;

$this->title = $model->isNewRecord ? 'New Project' : 'Edit: ' . $model->name;

$credOptions = ['' => '— None (public repo) —'];
foreach ($scmCredentials as $c) {
    $credOptions[$c->id] = $c->name . ' (' . Credential::typeLabel($c->credential_type) . ')';
}
// The form hides the Git fields, with the errors under them, for every type but Git.
$hiddenGitFieldErrors = $model->scm_type !== Project::SCM_TYPE_GIT ? $model->gitFieldErrors() : [];
// The directory field is disabled, and so not sent, for users who may not set it.
$localPathHint = $maySetDirectory ? ProjectController::LOCAL_PATH_HINT : LocalPathPolicy::REFUSED;
// Users who may not set the directory are not offered Manual (no SCM), a save they could never make; the
// form of a project stored as manual keeps it, so its save keeps its type.
$scmTypes = [Project::SCM_TYPE_GIT => 'Git'];
if ($maySetDirectory || $model->getOldAttribute('scm_type') === Project::SCM_TYPE_MANUAL) {
    $scmTypes[Project::SCM_TYPE_MANUAL] = 'Manual (no SCM)';
}
?>
<div class="row justify-content-center">
<div class="col-lg-7">
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><?= Html::a('Projects', ['index']) ?></li>
        <?php if (!$model->isNewRecord) : ?>
            <li class="breadcrumb-item"><?= Html::a(Html::encode($model->name), ['view', 'id' => $model->id]) ?></li>
        <?php endif; ?>
        <li class="breadcrumb-item active"><?= $model->isNewRecord ? 'New' : 'Edit' ?></li>
    </ol>
</nav>
<h2><?= Html::encode($this->title) ?></h2>

<?php if ($hiddenGitFieldErrors !== []) : ?>
    <div class="alert alert-danger" id="project-git-field-errors" role="alert">
        <p class="mb-1"><?= Html::encode(Project::GIT_FIELDS_REFUSED) ?></p>
        <ul class="mb-0">
            <?php foreach ($hiddenGitFieldErrors as $error) : ?>
                <li><?= Html::encode($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php $form = ActiveForm::begin(['id' => 'project-form']); ?>

    <?= $form->field($model, 'name')->textInput(['maxlength' => 128, 'autofocus' => true]) ?>
    <?= $form->field($model, 'description')->textarea(['rows' => 3]) ?>

    <?= $form->field($model, 'scm_type')->dropDownList($scmTypes) ?>

    <div id="git-fields" <?= $model->scm_type !== Project::SCM_TYPE_GIT ? 'style="display:none"' : '' // xss-ok: hardcoded attribute?>>

        <?= $form->field($model, 'scm_url')->textInput(['maxlength' => true, 'placeholder' => 'https://github.com/org/repo.git', 'id' => 'project-scm_url']) ?>
        <?= $form->field($model, 'scm_branch')->textInput(['maxlength' => true]) ?>
        <?= $form->field($model, 'scm_credential_id')->dropDownList(
            $credOptions,
            ['id' => 'project-scm_credential_id']
        )->hint(Html::encode(Project::SSH_URL_NEEDS_SSH_KEY . ' ' . Project::HTTPS_URL_NEEDS_TOKEN_OR_PASSWORD)) ?>
    </div>

    <div id="manual-fields" <?= $model->scm_type !== Project::SCM_TYPE_MANUAL ? 'style="display:none"' : '' // xss-ok: hardcoded attribute?>>

        <?= $form->field($model, 'local_path')->textInput([
            'maxlength' => 512,
            'placeholder' => '/opt/playbooks/myproject',
            'disabled' => !$maySetDirectory,
        ])->hint(Html::encode($localPathHint)) ?>
    </div>

    <?= $form->field($model, 'vault_password_source')->dropDownList([
        Project::VAULT_SOURCE_ANSILUME => Project::vaultSourceLabel(Project::VAULT_SOURCE_ANSILUME),
        Project::VAULT_SOURCE_REPOSITORY => Project::vaultSourceLabel(Project::VAULT_SOURCE_REPOSITORY),
    ])->label('Vault passwords on runners')->hint(
        '"Ansilume only": runners use only the vault password attached to the job template and ignore the vault settings '
        . 'of the repository\'s ansible.cfg (vault_password_file, vault_identity_list, ask_vault_pass, vault_id_match). '
        . '"Ansilume and repository": runners also apply those settings, so a password file or script from the repository '
        . 'is used as well. Runners older than 2.8 always behave like "Ansilume and repository".'
    ) ?>

    <div class="mt-3">
        <?= Html::submitButton($model->isNewRecord ? 'Create Project' : 'Save Changes', ['class' => 'btn btn-primary']) ?>
        <?= Html::a('Cancel', $model->isNewRecord ? ['index'] : ['view', 'id' => $model->id], ['class' => 'btn btn-outline-secondary ms-2']) ?>
    </div>

<?php ActiveForm::end(); ?>

</div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var scmType      = document.getElementById('project-scm_type');
    var gitFields    = document.getElementById('git-fields');
    var manualFields = document.getElementById('manual-fields');
    if (scmType) {
        scmType.addEventListener('change', function () {
            gitFields.style.display    = this.value === 'git'    ? '' : 'none';
            manualFields.style.display = this.value === 'manual' ? '' : 'none';
        });
    }
});
</script>
