<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Project $project */
/** @var app\components\ProjectFile $file what the reader answered (ProjectFileReader::readAndAudit()) */
/** @var bool $canSync a git project, project.update and operator access to it: the Sync button */

use app\components\ProjectFileDisplay;
use app\components\VaultValueMasker;
use app\components\VersionedAssetUrl;
use app\controllers\ProjectFileController;
use app\models\Project;
use yii\helpers\Html;
use yii\helpers\Url;

// The file's text is shown as text only: every line encoded, never as
// markup. web/js/project-file-view.js highlights it in the browser from the
// text of the <code> element (textContent), never through innerHTML.
$name = $file->path !== '' ? $file->path : 'Project file';
$this->title = $name;
$isGit = $project->scm_type === Project::SCM_TYPE_GIT;
$lines = $file->hasContent() ? ProjectFileDisplay::lines($file->content) : [];
$highlight = $file->hasContent() && ProjectFileDisplay::highlights($file->language, strlen($file->content), count($lines));
$statusBadge = match ($project->status) {
    Project::STATUS_SYNCED => 'success',
    Project::STATUS_SYNCING => 'primary',
    Project::STATUS_ERROR => 'danger',
    default => 'secondary',
};
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><?= Html::a('Projects', ['/project/index']) ?></li>
        <li class="breadcrumb-item"><?= Html::a(Html::encode($project->name), ['/project/view', 'id' => $project->id]) ?></li>
        <li class="breadcrumb-item active text-break"><?= Html::encode($name) ?></li>
    </ol>
</nav>

<div class="d-flex justify-content-between align-items-start mb-3 gap-2">
    <h2 class="mb-0 text-break" data-testid="project-file-path"><?= Html::encode($name) ?></h2>
    <?php if ($canSync) : ?>
        <form method="post" action="<?= Html::encode(Url::to(['/project/sync', 'id' => $project->id])) ?>" data-testid="project-file-sync" class="flex-shrink-0" onsubmit="return confirm('Queue a sync for this project?')">
            <input type="hidden" name="<?= Html::encode(\Yii::$app->request->csrfParam) ?>" value="<?= Html::encode(\Yii::$app->request->getCsrfToken()) ?>">
            <button type="submit" class="btn btn-outline-primary">Sync</button>
        </form>
    <?php endif; ?>
</div>

<div class="card mb-3">
    <div class="card-body">
        <dl class="row mb-0">
            <?php if ($isGit) : ?>
                <dt class="col-sm-3 col-lg-2">Branch</dt>
                <dd class="col-sm-9 col-lg-10"><code data-testid="project-file-branch"><?= Html::encode((string)$project->scm_branch) ?></code></dd>
            <?php endif; ?>
            <dt class="col-sm-3 col-lg-2">Commit</dt>
            <dd class="col-sm-9 col-lg-10">
                <?php if ($file->commit !== null) : ?>
                    <?= Html::tag('code', Html::encode(ProjectFileDisplay::shortCommit($file->commit)), ['data-testid' => 'project-file-commit', 'title' => $file->commit]) ?>
                <?php else : ?>
                    <span data-testid="project-file-commit">—</span>
                <?php endif; ?>
            </dd>
            <dt class="col-sm-3 col-lg-2">Last synced</dt>
            <dd class="col-sm-9 col-lg-10"><span data-testid="project-file-synced"><?= Html::encode($project->last_synced_at ? date('Y-m-d H:i:s', (int)$project->last_synced_at) : '—') ?></span></dd>
            <dt class="col-sm-3 col-lg-2">Status</dt>
            <dd class="col-sm-9 col-lg-10"><span class="badge text-bg-<?= Html::encode($statusBadge) ?>" data-testid="project-file-status"><?= Html::encode(Project::statusLabel((string)$project->status)) ?></span></dd>
        </dl>
        <?php if ($isGit) : ?>
            <p class="text-body-secondary small mb-0 mt-2" data-testid="project-file-version-note"><?= Html::encode(sprintf(ProjectFileController::VERSION_NOTE, (string)$project->scm_branch)) ?></p>
        <?php endif; ?>
    </div>
</div>

<?php if (!$file->isAnswered()) : ?>
    <div class="alert alert-warning" role="alert" data-testid="project-file-refusal" data-outcome="<?= Html::encode($file->outcome) ?>"><?= Html::encode((string)$file->reason) ?></div>
<?php elseif (!$file->hasContent()) : ?>
    <div class="alert alert-info" data-testid="project-file-vault"><span class="badge text-bg-warning me-2">Ansible Vault</span><?= Html::encode((string)$file->reason) ?></div>
<?php elseif ($lines === []) : ?>
    <p class="text-body-secondary" data-testid="project-file-empty"><?= Html::encode(ProjectFileController::EMPTY_FILE) ?></p>
<?php else : ?>
    <?php /* The stylesheet before the text, so the text never paints without its layout; refusals load none. */ ?>
    <?= Html::cssFile(VersionedAssetUrl::of('/css/project-file.css')) ?>
    <?php if ($file->maskedValues > 0) : ?>
        <p class="text-body-secondary small" data-testid="project-file-masked"><?= Html::encode(sprintf(ProjectFileController::MASKED_VALUES, $file->maskedValues, VaultValueMasker::MARKER)) ?></p>
    <?php endif; ?>
    <?php if ($file->language !== '' && !$highlight) : ?>
        <p class="text-body-secondary small" data-testid="project-file-plain"><?= Html::encode(sprintf(ProjectFileController::HIGHLIGHT_SKIPPED, ProjectFileDisplay::HIGHLIGHT_MAX_BYTES, ProjectFileDisplay::HIGHLIGHT_MAX_LINES)) ?></p>
    <?php endif; ?>
    <div class="project-file-content" data-testid="project-file-content" data-project-file-content data-language="<?= Html::encode($file->language) ?>" data-highlight="<?= Html::encode($highlight ? '1' : '0') ?>">
        <pre class="project-file-lines" aria-hidden="true" data-testid="project-file-lines"><?= Html::encode(implode("\n", range(1, count($lines)))) ?></pre>
        <pre class="project-file-text"><code class="project-file-code" data-testid="project-file-code"><?php
        // Line by line, each encoded; the browser's textContent is the text again.
        foreach ($lines as $number => $line) {
            echo ($number === 0 ? '' : "\n") . Html::encode($line);
        }
        ?></code></pre>
    </div>
    <?php if ($highlight) : ?>
        <?php foreach (ProjectFileDisplay::scripts($file->language) as $script) : ?>
            <?= Html::jsFile($script) ?>
        <?php endforeach; ?>
        <?= Html::jsFile(VersionedAssetUrl::of('/js/project-file-view.js')) ?>
    <?php endif; ?>
<?php endif; ?>
