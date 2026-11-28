<?php

declare(strict_types=1);

namespace app\tests\integration\services;

use app\components\ProjectCheckout;
use app\components\ProjectFile;
use app\models\AuditLog;
use app\models\Project;
use app\services\ProjectFileReader;
use app\services\ProjectService;
use app\tests\integration\DbTestCase;
use app\tests\unit\components\vault\TemporaryTree;

/**
 * Every content read of the project file reader, on the web and through the
 * API, is audited: one project.file-read entry per read, refusals included,
 * with the path, the commit, the size, the outcome and where it came from,
 * never with the file's content.
 */
class ProjectFileReaderAuditTest extends DbTestCase
{
    use TemporaryTree;

    private const SHA1 = 'c59644280db0b2ea2792d572f8ba1843ff8c625f';

    /** A line of the file whose text the audit entry must not hold. */
    private const SECRET_LINE = 'db_password: plaintext-committed-by-mistake';

    private ProjectFileReader $reader;

    private Project $project;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $workspace = $this->newTree();
        $this->userId = (int)$this->createUser('file_reader')->id;
        $this->project = $this->createProject($this->userId);
        $this->project->scm_type = Project::SCM_TYPE_GIT;
        $this->project->scm_url = 'https://git.example.com/infra.git';
        $this->project->status = Project::STATUS_SYNCED;
        $this->project->last_synced_at = time();
        $this->project->save(false);
        $root = $workspace . '/' . $this->project->id;
        $this->put($root, '.git/HEAD', self::SHA1 . "\n");
        $this->put($root, 'group_vars/all.yml', self::SECRET_LINE . "\n");
        $checkout = new ProjectCheckout(['projectService' => new ProjectService(['workspacePath' => $workspace])]);
        $this->reader = new ProjectFileReader(['checkout' => $checkout]);
    }

    protected function tearDown(): void
    {
        $this->removeTrees();
        parent::tearDown();
    }

    public function testAReadIsAuditedOnceWithoutTheContent(): void
    {
        $file = $this->reader->readAndAudit($this->project, 'group_vars/all.yml', $this->userId, ProjectFileReader::VIA_WEB);

        $this->assertSame(ProjectFile::OUTCOME_SHOWN, $file->outcome);
        $this->assertSame(self::SECRET_LINE . "\n", $file->content, 'the caller gets the text');
        $entries = $this->entries();
        $this->assertCount(1, $entries);
        $this->assertSame(AuditLog::ACTION_PROJECT_FILE_READ, $entries[0]->action);
        $this->assertSame('project.file-read', $entries[0]->action);
        $this->assertSame('project', $entries[0]->object_type);
        $this->assertSame((int)$this->project->id, (int)$entries[0]->object_id);
        $this->assertSame($this->userId, (int)$entries[0]->user_id);
        $this->assertSame([
            'path' => 'group_vars/all.yml',
            'commit' => self::SHA1,
            'bytes' => strlen(self::SECRET_LINE . "\n"),
            'outcome' => ProjectFile::OUTCOME_SHOWN,
            'via' => 'web',
        ], json_decode((string)$entries[0]->metadata, true));
        $this->assertStringNotContainsString('plaintext-committed', (string)$entries[0]->metadata);
    }

    public function testARefusalIsAuditedWithItsOutcome(): void
    {
        $file = $this->reader->readAndAudit($this->project, './.git//config', $this->userId, ProjectFileReader::VIA_API);

        $this->assertSame(ProjectFile::OUTCOME_HIDDEN_PATH, $file->outcome);
        $entries = $this->entries();
        $this->assertCount(1, $entries);
        $this->assertSame([
            'path' => '.git/config',
            'commit' => self::SHA1,
            'bytes' => 0,
            'outcome' => ProjectFile::OUTCOME_HIDDEN_PATH,
            'via' => 'api',
        ], json_decode((string)$entries[0]->metadata, true));
    }

    public function testAPathThatIsNoTextIsAuditedAsInvalid(): void
    {
        $this->reader->readAndAudit($this->project, ['group_vars/all.yml'], $this->userId, ProjectFileReader::VIA_API);

        $entries = $this->entries();
        $this->assertCount(1, $entries);
        $metadata = json_decode((string)$entries[0]->metadata, true);
        $this->assertIsArray($metadata);
        $this->assertSame('', $metadata['path']);
        $this->assertSame(ProjectFile::OUTCOME_INVALID_PATH, $metadata['outcome']);
    }

    /**
     * Regression guard: a path that is not valid UTF-8 made json_encode()
     * fail, and AuditService stored the entry without any metadata.
     */
    public function testAPathInAnotherEncodingKeepsItsAuditContext(): void
    {
        $this->reader->readAndAudit($this->project, "caf\xE9.yml", $this->userId, ProjectFileReader::VIA_WEB);

        $metadata = json_decode((string)$this->entries()[0]->metadata, true);
        $this->assertIsArray($metadata);
        $this->assertSame('caf?.yml', $metadata['path']);
        $this->assertSame(ProjectFile::OUTCOME_NOT_FOUND, $metadata['outcome']);
    }

    /**
     * regression (final review): the immutable audit entry of a path with
     * control characters names each as ?, never the raw byte.
     */
    public function testRegressionAPathWithControlCharactersIsAuditedWithoutThem(): void
    {
        $this->reader->readAndAudit($this->project, "site.yml\0\n\x1B.txt", $this->userId, ProjectFileReader::VIA_WEB);

        $metadata = json_decode((string)$this->entries()[0]->metadata, true);
        $this->assertIsArray($metadata);
        $this->assertSame('site.yml???.txt', $metadata['path']);
        $this->assertSame(ProjectFile::OUTCOME_INVALID_PATH, $metadata['outcome']);
    }

    public function testAnUnknownChannelIsRefusedBeforeAnythingIsRead(): void
    {
        try {
            $this->reader->readAndAudit($this->project, 'group_vars/all.yml', $this->userId, 'cli');
            $this->fail('An unknown channel was taken.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(sprintf(ProjectFileReader::UNKNOWN_VIA, 'cli'), $e->getMessage());
        }

        $this->assertSame([], $this->entries());
    }

    /**
     * @return list<AuditLog>
     */
    private function entries(): array
    {
        return AuditLog::find()
            ->where(['action' => AuditLog::ACTION_PROJECT_FILE_READ, 'object_type' => 'project', 'object_id' => $this->project->id])
            ->orderBy(['id' => SORT_ASC])
            ->all();
    }
}
