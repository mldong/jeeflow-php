<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Execution;
use Jeeflow\Core\Handler\CreateTaskHandler;
use Jeeflow\Core\Model\TaskModel;
use Jeeflow\Core\Spi\CandidateHandlerInterface;

/** 与下一节点办理人一致候选人（对齐 Java SameAsAssigneeCandidateHandler）。 */
class SameAsAssigneeCandidateHandler implements CandidateHandlerInterface
{
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.SameAsAssigneeCandidateHandler';

    public function handle(?TaskModel $taskModel, ?Execution $execution = null): array
    {
        if ($taskModel === null || $execution === null) {
            return [];
        }
        $previous = $execution->getNodeModel();
        $execution->setNodeModel($taskModel);
        try {
            // 只复用默认参与者解析；刻意不读 tf_nextNodeOperator，避免把本次选人循环算进候选。
            return CandidateSupport::normalizeIds(CreateTaskHandler::resolveDefaultActors($taskModel, $execution));
        } catch (\Throwable) {
            return [];
        } finally {
            $execution->setNodeModel($previous);
        }
    }
}
