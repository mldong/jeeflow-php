<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler;

use Jeeflow\Core\Execution;
use Jeeflow\Core\Domain\FlowData;
use Jeeflow\Core\Enum\FlowConst;
use Jeeflow\Core\Enum\PerformType;
use Jeeflow\Core\Model\ProcessModel;
use Jeeflow\Core\Model\TaskModel;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Util\CcActorUtil;

/**
 * 创建任务处理器
 *
 * 对齐 Java CreateTaskHandler。
 */
class CreateTaskHandler implements HandlerInterface
{
    private TaskModel $taskModel;

    public function __construct(TaskModel $taskModel)
    {
        $this->taskModel = $taskModel;
    }

    public function handle(Execution $execution): void
    {
        $instance = $execution->getProcessInstance();
        $model = $execution->getProcessModel();
        $operator = $execution->getOperator();

        $execution->setNodeModel($this->taskModel);
        $actors = $this->resolveActors($execution);
        $isFirstTaskNode = \Jeeflow\Core\Util\FlowUtil::isFirstTaskName(
            $model, $this->taskModel->getName());

        if ($this->taskModel->getPerformType() === PerformType::COUNTERSIGN) {
            $tasks = $instance->createCountersignTasks(
                $this->taskModel->getName(),
                $this->taskModel->getDisplayName(),
                $this->taskModel->getTaskType(),
                $this->taskModel->getPerformType(),
                $this->taskModel->getForm() ?: null,
                $actors,
                $operator,
                $this->taskModel->getCountersignType(),
                // 建单不变量：parent＝本 execution 刚办结的任务；发起时为 null ⇒ 工厂落 '0'
                $execution->getProcessTaskId(), $isFirstTaskNode,
                // issues/126 案 A：节点到期表达式随建单一起交给聚合根（串行首位 / 并行全员两档）
                $this->taskModel->getExpireTime()
            );
        } else {
            $task = $instance->createTask(
                $this->taskModel->getName(),
                $this->taskModel->getDisplayName(),
                $this->taskModel->getTaskType(),
                $this->taskModel->getPerformType(),
                $this->taskModel->getForm() ?: null,
                $actors,
                $operator,
                $execution->getProcessTaskId(), $isFirstTaskNode,
                // issues/126 案 A：普通建单按节点表达式算任务行 expire_time
                $this->taskModel->getExpireTime()
            );
            $tasks = [$task];
        }

        \Jeeflow\Core\Support\ReapplySupport::attachScopes(
            $model, $instance, $tasks, $this->taskModel->getName(),
            (string) ($execution->getProcessTaskId() ?? ''));
        $execution->addTasks($tasks);
    }

    /**
     * @return string[]
     */
    private function resolveActors(Execution $execution): array
    {
        // 1. 动态指定下一节点处理人优先（issues/142 B 批 · spec 06 §2.11 表第三行）。
        $byVar = CcActorUtil::normalizeActors($execution->getArgs()->get(FlowConst::NEXT_NODE_OPERATOR));
        if ($byVar !== []) {
            return $byVar;
        }
        return self::resolveDefaultActors($this->taskModel, $execution);
    }

    /**
     * 默认参与者解析纯函数：固定 assignee 优先，为空时才走 assignmentHandler。
     * SameAsAssigneeCandidateHandler 复用本方法，因此不会读取 tf_nextNodeOperator。
     *
     * @return string[]
     */
    public static function resolveDefaultActors(TaskModel $taskModel, Execution $execution): array
    {
        $actors = [];
        $args = $execution->getArgs();

        // 2. 固定指派 assignee
        $assignee = $taskModel->getAssignee();
        if ($assignee !== '') {
            foreach (explode(',', $assignee) as $raw) {
                $token = trim($raw);
                if ($token === '') continue;
                // mldong 契约特殊值：applicant → 流程发起人
                if (str_contains($token, 'applicant')) {
                    $token = str_replace('applicant', $execution->getProcessInstance()->getOperator(), $token);
                }
                $v = $args->get($token);
                if ($v !== null) {
                    if (is_array($v) || $v instanceof \Traversable) {
                        foreach ((array) $v as $o) {
                            $t = trim((string) $o);
                            if ($t !== '' && !in_array($t, $actors, true)) $actors[] = $t;
                        }
                    } else {
                        $t = trim((string) $v);
                        if ($t !== '' && !in_array($t, $actors, true)) $actors[] = $t;
                    }
                } elseif (!in_array($token, $actors, true)) {
                    $actors[] = $token;
                }
            }
        }

        // 3. 动态指派处理器 assignmentHandler（actors 为空时才生效，对齐 Java）
        if ($actors === []) {
            $handlerName = $taskModel->getAssignmentHandler();
            if ($handlerName !== '') {
                $registry = ServiceContext::find(AssignmentHandlerRegistry::class);
                if ($registry instanceof AssignmentHandlerRegistry) {
                    $handler = $registry->resolve($handlerName);
                    if ($handler !== null) {
                        $result = $handler->assign($execution);
                        if ($result !== null && $result !== '') {
                            foreach (explode(',', $result) as $a) {
                                $t = trim($a);
                                if ($t !== '' && !in_array($t, $actors, true)) {
                                    $actors[] = $t;
                                }
                            }
                        }
                    }
                }
            }
        }

        return $actors;
    }
}
