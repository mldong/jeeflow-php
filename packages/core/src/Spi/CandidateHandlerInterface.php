<?php

declare(strict_types=1);

namespace Jeeflow\Core\Spi;

use Jeeflow\Core\Model\TaskModel;

/**
 * 候选人处理器接口（对齐 Java CandidateHandler）。
 *
 * 旧实现只声明 handle(TaskModel) 即可继续运行。需要流程变量／实例上下文的新实现
 * 可在本方法上追加可选 Execution 参数；运行时按实参个数决定是否传入上下文，
 * 不会让旧实现观察到额外实参。
 *
 * @return string[] 用户 ID 列表；空值／查询失败返回空数组
 */
interface CandidateHandlerInterface
{
    public function handle(TaskModel $taskModel): array;
}
