<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler;

use Jeeflow\Core\Handler\Builtin\ApplicantDeptLeaderAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\ApplicantDeptMainLeaderAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\DeptLeaderAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\DeptMainLeaderAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\FormPostAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\OperatorAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\TaskPostAssigneeHandler;
use Jeeflow\Core\Handler\Builtin\TaskRoleAssigneeHandler;
use Jeeflow\Core\Spi\AssignmentHandlerInterface;

/**
 * 参与者处理器注册表（对齐 Java Class.forName + AssignmentHandler 模式）
 *
 * Java 端通过 Class.forName(handlerClass) 反射实例化 handler；
 * PHP 端改为注册表模式：集成方在 ServiceProvider 中 register(handlerName, handler)。
 * handlerName 与 Java 全限定类名一致，保证流程定义 JSON 跨语言可移植。
 */
class AssignmentHandlerRegistry
{
    /** @var array<string, AssignmentHandlerInterface> */
    private array $handlers = [];

    /** issues/259 两枚岗位处理器开箱即注册；存量 handler 仍由集成方按原方式登记。 */
    public function __construct()
    {
        $this->register(OperatorAssignmentHandler::REGISTRATION_NAME, new OperatorAssignmentHandler());
        $this->register(TaskPostAssigneeHandler::REGISTRATION_NAME, new TaskPostAssigneeHandler());
        $this->register(FormPostAssignmentHandler::REGISTRATION_NAME, new FormPostAssignmentHandler());
        // 部门分管领导两枚 + 任务节点角色：元数据（Metadata/HandlerRegistry）早已向设计器
        // 宣称支持，实现却缺在引擎侧 ⇒ resolve() 回 null，CreateTaskHandler 静默跳过、
        // 任务生成但无任何办理人（OA 收文承办永久卡死就是这么来的）。开箱注册补齐这三枚。
        $this->register(ApplicantDeptMainLeaderAssignmentHandler::REGISTRATION_NAME, new ApplicantDeptMainLeaderAssignmentHandler());
        $this->register(DeptMainLeaderAssignmentHandler::REGISTRATION_NAME, new DeptMainLeaderAssignmentHandler());
        $this->register(TaskRoleAssigneeHandler::REGISTRATION_NAME, new TaskRoleAssigneeHandler());
        // 部门经理两枚（issues 第五轮 T2）：与上面三枚同一类缺口——元数据同样宣称支持，
        // 引擎却解析不到（Applicant 版有类但缺 REGISTRATION_NAME；DeptLeader 版连类都没有）。
        // Laravel 壳与 OA 自己注册了所以不咬人，但任何不自行注册的 PHP 集成都会踩
        // 与 P0-2 一样的静默跳过。开箱注册补齐，让"元数据宣称＝运行时可解析"成为不变量。
        $this->register(ApplicantDeptLeaderAssignmentHandler::REGISTRATION_NAME, new ApplicantDeptLeaderAssignmentHandler());
        $this->register(DeptLeaderAssignmentHandler::REGISTRATION_NAME, new DeptLeaderAssignmentHandler());
    }

    public function register(string $name, AssignmentHandlerInterface $handler): void
    {
        $this->handlers[$name] = $handler;
    }

    public function resolve(string $name): ?AssignmentHandlerInterface
    {
        return $this->handlers[$name] ?? null;
    }

    /** @return string[] 已注册的 handler 名称 */
    public function listHandlers(): array
    {
        return array_keys($this->handlers);
    }
}
