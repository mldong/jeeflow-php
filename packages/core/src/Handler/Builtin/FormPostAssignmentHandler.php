<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Execution;
use Jeeflow\Core\Spi\AssignmentHandlerInterface;

/** 表单指定 1–N 个岗位，按岗位成员分配参与者（issues/259）。 */
class FormPostAssignmentHandler implements AssignmentHandlerInterface
{
    /** 跨语言流程定义使用的 Java 全限定注册名。 */
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.FormPostAssignmentHandler';

    public function assign(Execution $execution): ?string
    {
        return FormPostAssignSupport::resolve($execution);
    }
}
