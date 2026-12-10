<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Execution;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\AssignmentHandlerInterface;
use Jeeflow\Core\Spi\OrgUserProviderInterface;
use Jeeflow\Core\Spi\UserProviderInterface;

/**
 * 当前用户（任务操作人）部门经理取人
 * （对齐 Java OrgUserAssignmentHandlers.DeptLeaderAssignmentHandler）
 *
 * 与 ApplicantDeptLeaderAssignmentHandler 的差别只在"取谁的部门"：那边是流程发起人
 * （processInstance.operator），这边是**当前任务的操作人**（execution.getOperator()）
 * ——同一个人在不同节点上可能属于不同部门。
 * 与 DeptMainLeaderAssignmentHandler 的差别只在最后一跳：那边取分管领导
 * （findDeptMainLeaders），这边取部门经理（findDeptLeaders）。
 */
class DeptLeaderAssignmentHandler implements AssignmentHandlerInterface
{
    /** 跨语言流程定义使用的 Java 全限定注册名。 */
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$DeptLeaderAssignmentHandler';

    public function assign(Execution $execution): ?string
    {
        $deptId = $this->deptIdOf($execution->getOperator());
        if ($deptId === null || $deptId === '') {
            return null;
        }
        $org = ServiceContext::find(OrgUserProviderInterface::class);
        if ($org === null) {
            return null;
        }
        $ids = $org->findDeptLeaders($deptId);
        return ($ids === null || $ids === []) ? null : implode(',', $ids);
    }

    private function deptIdOf(?string $userId): ?string
    {
        if ($userId === null || $userId === '') {
            return null;
        }
        $userProvider = ServiceContext::find(UserProviderInterface::class);
        if ($userProvider === null) {
            return null;
        }
        $u = $userProvider->getUser($userId);
        return $u['deptId'] ?? null;
    }
}