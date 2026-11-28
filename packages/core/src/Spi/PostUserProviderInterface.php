<?php

declare(strict_types=1);

namespace Jeeflow\Core\Spi;

/**
 * 岗位成员查询钩子（可选，issues/259）——对齐 Java IPostUserProvider。
 *
 * 集成方实现后通过 ServiceContext::put(PostUserProviderInterface::class, ...) 注册。
 * 未注册时任务节点关联岗位／表单指定岗位处理器均返回空参与者，不抛异常。
 */
interface PostUserProviderInterface
{
    /**
     * 按岗位编码取用户 id 列表；岗位不存在或无成员时返回空列表。
     *
     * @return string[]
     */
    public function findByPost(string $postCode): array;
}
