<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Execution;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\AssignmentHandlerInterface;
use Jeeflow\Core\Spi\OrgUserProviderInterface;
use Jeeflow\Core\Spi\UserProviderInterface;

/**
 * 发起人部门分管领导取人（对齐 Java OrgUserAssignmentHandlers.ApplicantDeptMainLeaderAssignmentHandler）
 *
 * 与 ApplicantDeptLeaderAssignmentHandler 只差最后一跳：那边取 findDeptLeaders（部门经理），
 * 这边取 findDeptMainLeaders（部门分管领导，落 sys_dept.main_leader_id）。
 * 取人链路完全一致：发起人 → 其 deptId → 该部门分管领导列表。
 */
class ApplicantDeptMainLeaderAssignmentHandler implements AssignmentHandlerInterface
{
    /** 跨语言流程定义使用的 Java 全限定注册名。 */
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$ApplicantDeptMainLeaderAssignmentHandler';

    public function assign(Execution $execution): ?string
    {
        $applicant = $execution->getProcessInstance()?->getOperator();
        $deptId = $this->deptIdOf($applicant);
        if ($deptId === null || $deptId === '') {
            return null;
        }
        $org = ServiceContext::find(OrgUserProviderInterface::class);
        if ($org === null) {
            return null;
        }
        $ids = $org->findDeptMainLeaders($deptId);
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