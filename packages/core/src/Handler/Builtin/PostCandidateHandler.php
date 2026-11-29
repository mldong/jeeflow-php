<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Model\TaskModel;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\CandidateHandlerInterface;
use Jeeflow\Core\Spi\PostUserProviderInterface;

/** 指定岗位候选人（对齐 Java PostCandidateHandler）。 */
class PostCandidateHandler implements CandidateHandlerInterface
{
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.PostCandidateHandler';

    public function handle(?TaskModel $taskModel): array
    {
        if ($taskModel === null) {
            return [];
        }
        $provider = ServiceContext::find(PostUserProviderInterface::class);
        if (!$provider instanceof PostUserProviderInterface) {
            return [];
        }
        $ids = [];
        foreach (CandidateSupport::splitValues($taskModel->getCandidatePosts()) as $postCode) {
            try {
                $ids = array_merge($ids, $provider->findByPost($postCode));
            } catch (\Throwable) {
                // 单岗位失败只跳过该岗位，不影响其余岗位。
            }
        }
        return CandidateSupport::normalizeIds($ids);
    }
}
