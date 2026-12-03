<?php

namespace App\Exceptions;

class DuplicateTrainingSubmission extends \RuntimeException
{
    public function __construct(public readonly string $jobId)
    {
        parent::__construct('A training job for this request is already being processed.');
    }
}
