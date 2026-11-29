<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Model\TaskModel;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\CandidateHandlerInterface;
use Jeeflow\Core\Spi\OrgUserProviderInterface;

/** 指定部门负责人候选人（对齐 Java DeptLeaderCandidateHandler）。 */
class DeptLeaderCandidateHandler implements CandidateHandlerInterface
{
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.DeptLeaderCandidateHandler';

    public function handle(?TaskModel $taskModel): array
    {
        return self::resolve($taskModel, false);
    }

    /** @return string[] */
    public static function resolve(?TaskModel $taskModel, bool $mainLeader): array
    {
        if ($taskModel === null) {
            return [];
        }
        $provider = ServiceContext::find(OrgUserProviderInterface::class);
        if (!$provider instanceof OrgUserProviderInterface) {
            return [];
        }
        $ids = [];
        foreach (CandidateSupport::splitValues($taskModel->getCandidateDeptIds()) as $deptId) {
            try {
                $ids = array_merge(
                    $ids,
                    $mainLeader ? $provider->findDeptMainLeaders($deptId) : $provider->findDeptLeaders($deptId)
                );
            } catch (\Throwable) {
                // 单部门失败只跳过该部门，不影响其余部门。
            }
        }
        return CandidateSupport::normalizeIds($ids);
    }
}
