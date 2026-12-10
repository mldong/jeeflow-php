<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Execution;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\AssignmentHandlerInterface;
use Jeeflow\Core\Spi\OrgUserProviderInterface;

/**
 * 任务节点唯一编码关联角色（roleCode = 节点 name）。
 *
 * 与 TaskPostAssigneeHandler 同形（那个取岗位、本枚取角色），差别只在 SPI：
 * 岗位走 PostUserProviderInterface::findByPost，角色走 OrgUserProviderInterface::findByRole。
 * 任务创建时 processTask 尚为 null，节点信息只能从 nodeModel（当前 TaskModel）取。
 */
class TaskRoleAssigneeHandler implements AssignmentHandlerInterface
{
    /** 跨语言流程定义使用的 Java 全限定注册名。 */
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$TaskRoleAssigneeHandler';

    public function assign(Execution $execution): ?string
    {
        $roleCode = $execution->getNodeModel()?->getName();
        if ($roleCode === null || $roleCode === '') {
            return null;
        }

        $org = ServiceContext::find(OrgUserProviderInterface::class);
        if ($org === null) {
            return null;
        }

        try {
            $userIds = $org->findByRole($roleCode);
        } catch (\Throwable) {
            return null;
        }
        return $userIds === [] ? null : implode(',', $userIds);
    }
}