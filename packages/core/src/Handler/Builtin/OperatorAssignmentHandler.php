<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Execution;
use Jeeflow\Core\Spi\AssignmentHandlerInterface;

/** 流程发起人参与者处理器（对齐 Java OperatorAssignmentHandler）。 */
class OperatorAssignmentHandler implements AssignmentHandlerInterface
{
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.OperatorAssignmentHandler';

    public function assign(Execution $execution): ?string
    {
        return $execution->getProcessInstance()?->getOperator();
    }
}
