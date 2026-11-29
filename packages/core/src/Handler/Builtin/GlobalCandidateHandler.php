<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Model\TaskModel;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\CandidateHandlerInterface;
use Jeeflow\Core\Spi\OrgUserProviderInterface;

/** 指定用户和角色候选人（对齐 Java GlobalCandidateHandler）。 */
class GlobalCandidateHandler implements CandidateHandlerInterface
{
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.GlobalCandidateHandler';

    public function handle(?TaskModel $taskModel): array
    {
        if ($taskModel === null) {
            return [];
        }
        $ids = CandidateSupport::splitValues($taskModel->getExt()->get('candidateUsers'));
        $provider = ServiceContext::find(OrgUserProviderInterface::class);
        if ($provider instanceof OrgUserProviderInterface) {
            foreach (CandidateSupport::splitValues($taskModel->getExt()->get('candidateGroups')) as $roleCode) {
                try {
                    $ids = array_merge($ids, $provider->findByRole($roleCode));
                } catch (\Throwable) {
                    // 单角色失败只跳过该角色，不影响用户列与其他角色。
                }
            }
        }
        return CandidateSupport::normalizeIds($ids);
    }
}
