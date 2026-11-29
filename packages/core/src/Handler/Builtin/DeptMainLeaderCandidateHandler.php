<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Model\TaskModel;
use Jeeflow\Core\Spi\CandidateHandlerInterface;

/** 指定部门分管领导候选人（对齐 Java DeptMainLeaderCandidateHandler）。 */
class DeptMainLeaderCandidateHandler implements CandidateHandlerInterface
{
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.DeptMainLeaderCandidateHandler';

    public function handle(?TaskModel $taskModel): array
    {
        return DeptLeaderCandidateHandler::resolve($taskModel, true);
    }
}
