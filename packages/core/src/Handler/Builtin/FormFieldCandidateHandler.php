<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Execution;
use Jeeflow\Core\Model\TaskModel;
use Jeeflow\Core\Spi\CandidateHandlerInterface;

/** 表单字段候选人（对齐 Java FormFieldCandidateHandler）。 */
class FormFieldCandidateHandler implements CandidateHandlerInterface
{
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.FormFieldCandidateHandler';

    public function handle(?TaskModel $taskModel, ?Execution $execution = null): array
    {
        if ($taskModel === null || $execution === null) {
            return [];
        }
        $value = CandidateSupport::findFieldValue($execution->getArgs(), $taskModel->getName());
        return CandidateSupport::normalizeIds(CandidateSupport::splitValues($value));
    }
}
