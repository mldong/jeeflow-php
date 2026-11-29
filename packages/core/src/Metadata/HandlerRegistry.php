<?php

declare(strict_types=1);

namespace Jeeflow\Core\Metadata;

use Jeeflow\Core\Handler\Builtin\FormPostAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\TaskPostAssigneeHandler;
use Jeeflow\Core\Handler\CandidateHandlerRegistry;
use Jeeflow\Core\Spi\DefaultActionPermissionProvider;

/**
 * 处理器元数据注册中心（设计器字典）——对齐 Java HandlerRegistry
 */
final class HandlerRegistry
{
    /** @var HandlerMeta[] */
    private array $items = [];

    public function __construct()
    {
        $this->registerBuiltIn();
    }

    /**
     * 内置 AssignmentHandler 元数据（issues/16 那 7 条 ＋ 表单指定用户两条 ＋ 表单指定部门两条
     * ＋ 任务节点／表单指定岗位两条；对齐 Python BUILTIN_ASSIGNMENT_METAS / Java HandlerRegistry）
     * ＋ 六枚内置 CandidateHandler（issues/260）
     * ＋ 1 条 ActionPermissionProvider 内置默认件元数据（issues/29／hub issues/248）；
     * 注册名使用 Java 类全限定名（四语言通用约定）
     */
    private function registerBuiltIn(): void
    {
        $this->register(new HandlerMeta('AssignmentHandler', 'com.mldong.jeeflow.interceptor.impl.OperatorAssignmentHandler', '流程发起人', -9999));
        $this->register(new HandlerMeta('AssignmentHandler', 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$ApplicantDeptLeaderAssignmentHandler', '发起人所属部门经理', 10));
        $this->register(new HandlerMeta('AssignmentHandler', 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$ApplicantDeptMainLeaderAssignmentHandler', '发起人所属部门分管领导', 20));
        $this->register(new HandlerMeta('AssignmentHandler', 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$DeptLeaderAssignmentHandler', '当前用户所属部门经理', 30));
        $this->register(new HandlerMeta('AssignmentHandler', 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$DeptMainLeaderAssignmentHandler', '当前用户所属部门分管领导', 40));
        $this->register(new HandlerMeta('AssignmentHandler', 'com.mldong.jeeflow.interceptor.impl.FormFieldAssigneeHandler', '根据表单字段值分配参与者', 50));
        $this->register(new HandlerMeta('AssignmentHandler', 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$TaskRoleAssigneeHandler', '根据任务节点唯一编码关联角色分配参与者', 60));
        $this->register(new HandlerMeta('AssignmentHandler', TaskPostAssigneeHandler::REGISTRATION_NAME, '根据任务节点唯一编码关联岗位分配参与者', 65));
        $this->register(new HandlerMeta('AssignmentHandler', 'com.mldong.jeeflow.interceptor.impl.FormUserDeptLeaderAssignmentHandler', '表单指定用户所属部门经理', 70));
        $this->register(new HandlerMeta('AssignmentHandler', 'com.mldong.jeeflow.interceptor.impl.FormUserDeptMainLeaderAssignmentHandler', '表单指定用户所属部门分管领导', 80));
        $this->register(new HandlerMeta('AssignmentHandler', 'com.mldong.jeeflow.interceptor.impl.FormDeptLeaderAssignmentHandler', '表单指定部门负责人', 90));
        $this->register(new HandlerMeta('AssignmentHandler', 'com.mldong.jeeflow.interceptor.impl.FormDeptMainLeaderAssignmentHandler', '表单指定部门分管领导', 100));
        $this->register(new HandlerMeta('AssignmentHandler', FormPostAssignmentHandler::REGISTRATION_NAME, '表单指定岗位分配参与者', 110));
        // issues/260：六枚内置 CandidateHandler。注册名／显示名／order 与运行时共用同一份 BUILTINS。
        foreach (CandidateHandlerRegistry::BUILTINS as $name => [$class, $displayName, $order]) {
            $this->register(new HandlerMeta(CandidateHandlerRegistry::TYPE, $name, $displayName, $order));
        }
        // issues/29（hub issues/248 跨语言续腿）：action 权限码映射 SPI 进内置清单，
        // 类型名/类名串与 java HandlerRegistry／go／python 的登记逐字一致（集成方可覆盖注册）
        $this->register(new HandlerMeta(DefaultActionPermissionProvider::META_TYPE,
            DefaultActionPermissionProvider::META_CLASS,
            'action 权限码默认映射（boot3 注解语义归纳）', 0));
    }

    public function register(HandlerMeta $meta): void
    {
        $this->items[] = $meta;
    }

    /**
     * 按类型/分组列出（order 升序；spec 08 场景 22；issues/188 R21）
     *
     * @return HandlerMeta[]
     */
    public function listHandlers(?string $type = null, ?string $group = null): array
    {
        $out = [];
        foreach ($this->items as $item) {
            if ($type !== null && $item->type !== $type) {
                continue;
            }
            if ($group !== null && $item->group !== $group) {
                continue;
            }
            $out[] = $item;
        }
        usort($out, fn(HandlerMeta $a, HandlerMeta $b) => $a->order <=> $b->order);
        return $out;
    }

    /**
     * 已注册的处理器类型清单（去重，首次注册序；issues/186 R20 第四能力补齐，
     * 对齐 Java listHandlerTypes() 的注册表 keySet 口径）
     *
     * @return string[]
     */
    public function listHandlerTypes(): array
    {
        $types = [];
        foreach ($this->items as $item) {
            $types[$item->type] = true;
        }
        return array_keys($types);
    }
}
