<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Execution;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\AssignmentHandlerInterface;
use Jeeflow\Core\Spi\PostUserProviderInterface;

/**
 * 任务节点唯一编码关联岗位（postCode = 节点 name，issues/259）。
 */
class TaskPostAssigneeHandler implements AssignmentHandlerInterface
{
    /** 跨语言流程定义使用的 Java 全限定注册名。 */
    public const REGISTRATION_NAME = 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$TaskPostAssigneeHandler';

    public function assign(Execution $execution): ?string
    {
        $postCode = $execution->getNodeModel()?->getName();
        if ($postCode === null || $postCode === '') {
            return null;
        }

        $provider = ServiceContext::find(PostUserProviderInterface::class);
        if ($provider === null) {
            return null;
        }

        try {
            $userIds = $provider->findByPost($postCode);
        } catch (\Throwable) {
            return null;
        }
        return $userIds === [] ? null : implode(',', $userIds);
    }
}
