<?php

declare(strict_types=1);

namespace app\components;

/**
 * Why the project file reader does not show a file: one of the refusal
 * outcomes of ProjectFile with its reason (the exception's message, a
 * message constant of ProjectFile). Thrown by the checks of
 * ProjectFileReader and ProjectFilePath, and turned into a ProjectFile by
 * the reader; it never leaves the reader. No RuntimeException: the reader
 * catches those of the SPL calls it makes, and a refusal must not be taken
 * for one.
 */
final class ProjectFileRefusal extends \Exception
{
    /**
     * @param string $outcome a refusal outcome of ProjectFile (ProjectFile::OUTCOME_*)
     * @param string $reason a message constant of ProjectFile
     * @param int $bytes the file's size when the refusal names it (too_large)
     */
    public function __construct(public readonly string $outcome, string $reason, public readonly int $bytes = 0)
    {
        parent::__construct($reason);
    }
}
